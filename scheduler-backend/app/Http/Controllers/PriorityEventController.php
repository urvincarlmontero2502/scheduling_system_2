<?php

namespace App\Http\Controllers;

use App\Services\PriorityEventApplier;
use App\Services\PriorityEventPlanner;
use App\Services\PriorityEventUndoService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PriorityEventController extends Controller
{
    public function preview(Request $request, PriorityEventPlanner $planner): JsonResponse
    {
        $validated = $request->validate($this->inputRules());
        $this->ensureEventTimesAreOrdered($validated);

        return response()->json($planner->preview($validated));
    }

    public function apply(Request $request, PriorityEventApplier $applier): JsonResponse
    {
        $validated = $request->validate($this->inputRules() + [
            'special_event_decisions' => ['sometimes', 'array'],
            'special_event_decisions.*.booking_id' => ['required', 'integer', 'min:1', 'distinct'],
            'special_event_decisions.*.action' => ['required', 'in:relocate,keep,cancel'],
            'resolutions' => ['sometimes', 'array'],
            'resolutions.*.booking_id' => ['required', 'integer', 'min:1', 'distinct'],
            'resolutions.*.resource_ids' => ['required', 'array', 'min:1'],
            'resolutions.*.resource_ids.*' => ['required', 'integer', 'min:1', 'exists:resources,resource_id'],
            'resolutions.*.start_date' => ['required', 'date_format:Y-m-d'],
            'resolutions.*.end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:resolutions.*.start_date'],
            'resolutions.*.start_time' => ['nullable', 'date_format:H:i,H:i:s'],
            'resolutions.*.end_time' => ['nullable', 'date_format:H:i,H:i:s'],
        ]);
        $this->ensureEventTimesAreOrdered($validated);

        $result = $applier->apply($validated, $request->user());

        return response()->json($result, $result['applied'] ? 200 : 409);
    }

    public function history(): JsonResponse
    {
        $batches = DB::table('priority_event_batches')
            ->orderByDesc('created_at')
            ->orderByDesc('batch_id')
            ->limit(50)
            ->get()
            ->map(function (object $batch): array {
                $moves = json_decode($batch->moves, true, flags: JSON_THROW_ON_ERROR);
                $remainingBookings = collect($moves)
                    ->filter(fn (array $move): bool => in_array(
                        $move['status'] ?? null,
                        ['moved', 'unplaced', 'special_event_cancelled'],
                        true,
                    ) && ! in_array($move['undo_status'] ?? null, ['restored', 'cancelled'], true))
                    ->map(fn (array $move): array => [
                        'booking_id' => (int) $move['booking_id'],
                        'status' => $move['status'],
                        'undo_status' => $move['undo_status'] ?? null,
                        'original' => $move['before'] ?? null,
                        'current' => $move['after'] ?? null,
                    ])
                    ->values()
                    ->all();

                return [
                    ...((array) $batch),
                    'resource_ids' => json_decode($batch->resource_ids, true, flags: JSON_THROW_ON_ERROR),
                    'moves' => $moves,
                    'remaining_bookings' => $remainingBookings,
                ];
            })
            ->values();

        return response()->json(['batches' => $batches]);
    }

    public function undo(
        Request $request,
        string $batchId,
        PriorityEventUndoService $undoService,
    ): JsonResponse {
        $validated = $request->validate([
            'restore_available_only' => ['sometimes', 'boolean'],
        ]);
        $result = $undoService->undo(
            $batchId,
            $request->user(),
            (bool) ($validated['restore_available_only'] ?? false),
        );

        return response()->json($result, $result['undone'] ? 200 : 409);
    }

    private function inputRules(): array
    {
        return [
            'resource_ids' => ['required', 'array', 'min:1'],
            'resource_ids.*' => ['required', 'integer', 'min:1', 'distinct', 'exists:resources,resource_id'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'reason' => ['required', 'string', 'max:500'],
            'mode' => ['required', 'in:auto,review'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function ensureEventTimesAreOrdered(array $validated): void
    {
        if (
            Carbon::parse($validated['end_date'].' '.$validated['end_time'])
                ->lte(Carbon::parse($validated['start_date'].' '.$validated['start_time']))
        ) {
            throw ValidationException::withMessages([
                'end_time' => ['The priority event must end after it starts.'],
            ]);
        }
    }
}
