<?php

namespace App\Http\Controllers;

use App\Models\PriorityCategory;
use App\Services\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PriorityCategoryController extends Controller
{
    private const FALLBACK_CATEGORIES = [
        'facility' => 'personal-other',
        'vehicle' => 'personal-other-vehicle-use',
    ];

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'resource_type' => ['required', 'in:facility,vehicle'],
        ]);

        $fallbackSlug = self::FALLBACK_CATEGORIES[$validated['resource_type']];

        return response()->json(
            PriorityCategory::query()
                ->where('is_active', true)
                ->where('applies_to', $validated['resource_type'])
                ->orderByRaw('CASE WHEN slug = ? THEN 1 ELSE 0 END', [$fallbackSlug])
                ->orderBy('name')
                ->get([
                    'id',
                    'slug',
                    'name',
                    'description',
                    'applies_to',
                ])
        );
    }

    public function adminIndex(): JsonResponse
    {
        return response()->json(
            PriorityCategory::query()
                ->orderBy('tier')
                ->orderBy('sort_order')
                ->get([
                    'id',
                    'slug',
                    'name',
                    'description',
                    'tier',
                    'applies_to',
                    'is_active',
                    'sort_order',
                ])
        );
    }

    public function bulkUpdate(
        Request $request,
        ActivityLogger $activityLogger,
    ): JsonResponse {
        if (! $request->user()?->isAdmin()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $validated = $request->validate([
            'categories' => ['required', 'array', 'min:1'],
            'categories.*.id' => [
                'required',
                'integer',
                'distinct',
                'exists:priority_categories,id',
            ],
            'categories.*.tier' => ['required', 'integer', 'min:1', 'max:4'],
        ]);

        return response()->json(
            $this->applyTierUpdates($validated['categories'], $request, $activityLogger)
        );
    }

    public function update(
        Request $request,
        PriorityCategory $category,
        ActivityLogger $activityLogger,
    ): JsonResponse {
        if (! $request->user()?->isAdmin()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $validated = $request->validate([
            'tier' => ['required', 'integer', 'min:1', 'max:4'],
        ]);

        $updated = $this->applyTierUpdates([
            ['id' => $category->id, 'tier' => $validated['tier']],
        ], $request, $activityLogger);

        return response()->json($updated[0]);
    }

    /**
     * @param  array<int, array{id: int, tier: int}>  $updates
     * @return array<int, array<string, mixed>>
     */
    private function applyTierUpdates(
        array $updates,
        Request $request,
        ActivityLogger $activityLogger,
    ): array {
        return DB::transaction(function () use ($updates, $request, $activityLogger): array {
            $categoryIds = array_column($updates, 'id');
            $categories = PriorityCategory::query()
                ->whereIn('id', $categoryIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $tierById = collect($updates)->mapWithKeys(
                fn (array $update): array => [$update['id'] => $update['tier']]
            );
            $fallbacks = PriorityCategory::query()
                ->whereIn('slug', array_values(self::FALLBACK_CATEGORIES))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('slug');

            foreach (self::FALLBACK_CATEGORIES as $resourceType => $slug) {
                $fallback = $fallbacks->get($slug);
                $tier = $fallback
                    ? $tierById->get($fallback->id, (int) $fallback->tier)
                    : null;

                if (
                    ! $fallback ||
                    $fallback->applies_to !== $resourceType ||
                    (int) $tier !== 4
                ) {
                    throw ValidationException::withMessages([
                        'categories' => ["The {$resourceType} fallback category must remain Tier 4."],
                    ]);
                }
            }

            $changes = [];
            foreach ($updates as $update) {
                $category = $categories->get($update['id']);
                if (! $category) {
                    abort(404);
                }

                $oldTier = (int) $category->tier;
                $newTier = (int) $update['tier'];
                if ($oldTier === $newTier) {
                    continue;
                }

                $category->update(['tier' => $newTier]);
                $changes[] = [
                    'category_id' => $category->id,
                    'name' => $category->name,
                    'old' => ['tier' => $oldTier],
                    'new' => ['tier' => $newTier],
                ];
            }

            if ($changes !== []) {
                $activityLogger->record(
                    $request->user(),
                    'priority_category.bulk_updated',
                    'Updated tiers for '.count($changes).' priority categories.',
                    'priority_category',
                    null,
                    ['categories' => $changes],
                );
            }

            $adminFields = [
                'id',
                'slug',
                'name',
                'description',
                'tier',
                'applies_to',
                'is_active',
                'sort_order',
            ];

            return collect($updates)
                ->map(fn (array $update): array => $categories->get($update['id'])
                    ->refresh()
                    ->only($adminFields))
                ->values()
                ->all();
        });
    }
}
