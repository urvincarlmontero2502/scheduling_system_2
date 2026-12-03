<?php

namespace App\Http\Controllers;

use App\Services\SpecialEventMoveService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SpecialEventMoveController extends Controller
{
    public function sources(SpecialEventMoveService $service): JsonResponse
    {
        return response()->json($service->sources());
    }

    public function preview(Request $request, SpecialEventMoveService $service): JsonResponse
    {
        return response()->json($service->preview($request->validate($this->moveRules())));
    }

    public function apply(Request $request, SpecialEventMoveService $service): JsonResponse
    {
        $validated = $request->validate($this->moveRules() + [
            'resolutions' => ['sometimes', 'array'],
            'resolutions.*.booking_id' => ['required', 'integer', 'min:1', 'distinct'],
            'resolutions.*.resource_id' => ['required', 'integer', 'min:1'],
            'resolutions.*.date' => ['required', 'date_format:Y-m-d'],
        ]);
        $result = $service->apply($validated, $request->user());

        return response()->json($result, $result['applied'] ? 200 : 422);
    }

    private function moveRules(): array
    {
        return [
            'source_year' => ['required', 'integer', 'between:1,9999'],
            'source_month' => ['required', 'integer', 'between:1,12'],
            'target_year' => ['required', 'integer', 'between:1,9999'],
            'target_month' => ['required', 'integer', 'between:1,12'],
            'template_ids' => ['sometimes', 'array'],
            'template_ids.*' => ['integer', 'min:1', 'distinct'],
            'dates' => ['sometimes', 'array'],
            'dates.*' => ['date_format:Y-m-d', 'distinct'],
        ];
    }
}
