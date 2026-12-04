<?php

namespace App\Http\Controllers;

use App\Models\PriorityCategory;
use App\Services\ActivityLogger;
use App\Services\BookingPriorityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PriorityCategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'resource_type' => ['required', 'in:facility,vehicle'],
        ]);

        $query = PriorityCategory::query()
            ->where('is_active', true)
            ->where('applies_to', $validated['resource_type']);
        $fallbackSlug = $validated['resource_type'] === 'vehicle'
            ? 'personal-other-vehicle-use'
            : 'personal-other';

        return response()->json(
            $query
                ->orderByRaw('CASE WHEN slug = ? THEN 1 ELSE 0 END', [$fallbackSlug])
                ->orderBy('name')
                ->get([
                    'id',
                    'slug',
                    'name',
                    'description',
                    'applies_to',
                ])
                ->makeHidden('weight')
        );
    }

    public function adminIndex(): JsonResponse
    {
        return response()->json(
            PriorityCategory::query()
                ->orderBy('tier')
                ->orderBy('sort_order')
                ->get()
        );
    }

    public function bulkUpdate(
        Request $request,
        BookingPriorityService $priorityService,
        ActivityLogger $activityLogger,
    ): JsonResponse {
        $validated = $request->validate([
            'categories' => ['required', 'array', 'min:1'],
            'categories.*.id' => [
                'required',
                'integer',
                'distinct',
                'exists:priority_categories,id',
            ],
            'categories.*.safety_score' => ['required', 'integer', 'min:0', 'max:5'],
            'categories.*.mandated_score' => ['required', 'integer', 'min:0', 'max:5'],
            'categories.*.time_sensitivity_score' => ['required', 'integer', 'min:0', 'max:5'],
            'categories.*.people_affected_score' => ['required', 'integer', 'min:0', 'max:5'],
        ]);

        $scoreFields = [
            'safety_score',
            'mandated_score',
            'time_sensitivity_score',
            'people_affected_score',
        ];

        $updatedCategories = DB::transaction(function () use (
            $validated,
            $scoreFields,
            $request,
            $priorityService,
            $activityLogger,
        ) {
            $categoryIds = array_column($validated['categories'], 'id');
            $categories = PriorityCategory::query()
                ->whereIn('id', $categoryIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $changes = [];

            foreach ($validated['categories'] as $categoryData) {
                $category = $categories->get($categoryData['id']);
                if (! $category) {
                    abort(404);
                }

                $newValues = array_intersect_key($categoryData, array_flip($scoreFields));
                $oldValues = $category->only($scoreFields);

                if ($oldValues === $newValues) {
                    continue;
                }

                $category->update($newValues);
                $changes[] = [
                    'category_id' => $category->id,
                    'name' => $category->name,
                    'old' => $oldValues,
                    'new' => $newValues,
                ];
            }

            if ($changes !== []) {
                $priorityService->recalculateAll();
                $activityLogger->record(
                    $request->user(),
                    'priority_category.bulk_updated',
                    'Updated scoring for '.count($changes).' priority categories.',
                    'priority_category',
                    null,
                    ['categories' => $changes],
                );
            }

            return collect($validated['categories'])
                ->map(fn (array $categoryData) => $categories->get($categoryData['id'])->refresh())
                ->values();
        });

        return response()->json($updatedCategories);
    }

    public function update(
        Request $request,
        PriorityCategory $category,
        BookingPriorityService $priorityService,
    ): JsonResponse {
        $validated = $request->validate([
            'safety_score' => ['required', 'integer', 'min:0', 'max:5'],
            'mandated_score' => ['required', 'integer', 'min:0', 'max:5'],
            'time_sensitivity_score' => ['required', 'integer', 'min:0', 'max:5'],
            'people_affected_score' => ['required', 'integer', 'min:0', 'max:5'],
        ]);

        $category->update($validated);
        $priorityService->recalculateAll();

        return response()->json($category->refresh());
    }
}
