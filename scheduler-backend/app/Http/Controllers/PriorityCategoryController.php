<?php

namespace App\Http\Controllers;

use App\Models\PriorityCategory;
use App\Services\BookingPriorityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

        return response()->json(
            $query
                ->orderBy('name')
                ->get([
                    'id',
                    'slug',
                    'name',
                    'description',
                    'allows_document',
                    'requires_document',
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
