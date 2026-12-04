<?php

namespace App\Services;

use App\Models\BookingRequest;
use App\Models\Resource;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class PriorityEventPlanner
{
    public function __construct(private readonly BookingAvailabilityService $availability) {}

    /**
     * Check whether two proposed relocations overlap on any shared resource.
     *
     * @param  array{resource_ids: array<int>, start_date: string, end_date: string, start_time: ?string, end_time: ?string}  $left
     * @param  array{resource_ids: array<int>, start_date: string, end_date: string, start_time: ?string, end_time: ?string}  $right
     */
    public function placementsConflict(array $left, array $right): bool
    {
        $sharedResourceIds = array_intersect($left['resource_ids'], $right['resource_ids']);
        if ($sharedResourceIds === []) {
            return false;
        }

        [$leftStart, $leftEnd] = $this->range($left);
        [$rightStart, $rightEnd] = $this->range($right);

        foreach ($sharedResourceIds as $resourceId) {
            $resource = Resource::withTrashed()->find($resourceId);
            $bufferMinutes = (int) ($resource?->buffer_minutes ?? 30);

            if (
                $leftStart->copy()->subMinutes($bufferMinutes)->lt($rightEnd)
                && $leftEnd->copy()->addMinutes($bufferMinutes)->gt($rightStart)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build a read-only relocation plan for a priority event.
     *
     * @param  array{resource_ids: array<int>, start_date: string, end_date: string, start_time: string, end_time: string, reason: string, mode: string}  $input
     * @return array<string, mixed>
     */
    public function preview(
        array $input,
        array $relocatableSpecialEventIds = [],
        array $excludedBookingIds = [],
    ): array {
        $requestedResourceIds = array_values(array_unique(array_map('intval', $input['resource_ids'])));
        sort($requestedResourceIds);
        $relocatableSpecialEventIds = array_map('intval', $relocatableSpecialEventIds);
        $excludedBookingIds = array_map('intval', $excludedBookingIds);
        $eventResources = Resource::query()
            ->whereIn('resource_id', $requestedResourceIds)
            ->orderBy('resource_id')
            ->get()
            ->keyBy('resource_id');
        $eventResourceIds = $eventResources->keys()->map(fn ($id) => (int) $id)->all();
        $blockers = [];

        foreach ($requestedResourceIds as $resourceId) {
            $resource = $eventResources->get($resourceId);
            if (! $resource || $resource->status !== 'available') {
                $blockers[] = [
                    'resource_id' => $resourceId,
                    'reason' => 'priority_resource_unavailable',
                    'message' => 'A selected resource is unavailable for the priority event.',
                ];
            }
        }

        $affected = collect();
        foreach ($eventResourceIds as $resourceId) {
            $affected = $affected->merge($this->availability->findConfirmedConflicts(
                $resourceId,
                $input['start_date'],
                $input['end_date'],
                $input['start_time'],
                $input['end_time'],
            ));
        }
        $affected = $affected->unique('booking_id')->values();
        $affected = $affected
            ->reject(fn (BookingRequest $booking): bool => in_array((int) $booking->booking_id, $excludedBookingIds, true))
            ->values();
        $affectedCount = $affected->count();
        $fixedPriorityEvents = $affected
            ->filter(fn (BookingRequest $booking): bool => $booking->priority_event_batch_id !== null
                || $booking->priority_decision === 'priority_event_reserved')
            ->values();
        foreach ($fixedPriorityEvents as $booking) {
            $blockers[] = [
                'booking_id' => (int) $booking->booking_id,
                'reason' => 'existing_priority_event_reservation',
                'message' => 'An existing priority event reservation is fixed and cannot be displaced.',
            ];
        }
        $affected = $affected
            ->reject(fn (BookingRequest $booking): bool => $booking->priority_event_batch_id !== null
                || $booking->priority_decision === 'priority_event_reserved')
            ->values();
        $movingIds = array_values(array_unique([
            ...$affected->pluck('booking_id')->map(fn ($id) => (int) $id)->all(),
            ...$excludedBookingIds,
        ]));

        $itemsToPlan = $affected
            ->sort(function (BookingRequest $a, BookingRequest $b): int {
                return [
                    (int) ($a->priority_tier ?? 4),
                    $a->created_at ? Carbon::parse($a->created_at)->toDateTimeString() : '9999-12-31 23:59:59',
                    (int) $a->booking_id,
                ] <=> [
                    (int) ($b->priority_tier ?? 4),
                    $b->created_at ? Carbon::parse($b->created_at)->toDateTimeString() : '9999-12-31 23:59:59',
                    (int) $b->booking_id,
                ];
            })
            ->values();

        $reserved = [];
        $items = [];

        foreach ($itemsToPlan as $booking) {
            $needsDecision = $booking->is_special_event
                && ! $booking->special_event_template_id
                && ! in_array((int) $booking->booking_id, $relocatableSpecialEventIds, true);
            $candidates = $this->candidatesFor(
                $booking,
                $eventResourceIds,
                $eventResources,
                [
                    'start_date' => $input['start_date'],
                    'end_date' => $input['end_date'],
                    'start_time' => $input['start_time'],
                    'end_time' => $input['end_time'],
                ],
                $movingIds,
                $reserved,
                $input['mode'] === 'auto' ? 1 : 5,
            );
            $best = $candidates[0] ?? null;

            if ($best !== null && ! $needsDecision) {
                $reserved[] = $best;
            }

            $items[] = [
                'booking_id' => (int) $booking->booking_id,
                'purpose' => $booking->purpose,
                'is_special_event' => (bool) $booking->is_special_event,
                'priority_tier' => (int) ($booking->priority_tier ?? 4),
                'original' => $this->bookingSlot($booking),
                'status' => $needsDecision
                    ? 'needs_decision'
                    : ($best === null ? 'unplaced' : ($input['mode'] === 'auto' ? 'planned' : 'needs_review')),
                'proposed' => $input['mode'] === 'auto' ? $best : null,
                'candidates' => $input['mode'] === 'review' ? array_slice($candidates, 0, 5) : [],
                'available_actions' => $needsDecision ? ['relocate', 'keep', 'cancel'] : [],
            ];
        }

        return [
            'mode' => $input['mode'],
            'reason' => $input['reason'],
            'priority_event' => [
                'resource_ids' => $requestedResourceIds,
                'start_date' => $input['start_date'],
                'end_date' => $input['end_date'],
                'start_time' => $input['start_time'],
                'end_time' => $input['end_time'],
            ],
            'can_apply' => $blockers === []
                && ! in_array('needs_decision', array_column($items, 'status'), true),
            'summary' => [
                'affected' => $affectedCount,
                'planned' => count(array_filter($items, fn (array $item): bool => $item['status'] === 'planned')),
                'needs_review' => count(array_filter($items, fn (array $item): bool => $item['status'] === 'needs_review')),
                'needs_decision' => count(array_filter($items, fn (array $item): bool => $item['status'] === 'needs_decision')),
                'unplaced' => count(array_filter($items, fn (array $item): bool => $item['status'] === 'unplaced')),
                'blockers' => count($blockers),
            ],
            'blockers' => $blockers,
            'items' => $items,
        ];
    }

    /**
     * Return ranked destinations for a special event displaced by a booking request.
     *
     * @param  array{resource_ids: array<int>, start_date: string, end_date: string, start_time: ?string, end_time: ?string}  $newBookingSlot
     * @param  array<int>  $movingBookingIds
     * @return array<int, array<string, mixed>>
     */
    public function specialEventCandidates(
        BookingRequest $booking,
        array $newBookingSlot,
        array $movingBookingIds,
    ): array {
        $affectedSegment = $this->affectedSpecialEventSegment($booking, $newBookingSlot);
        $newBookingResourceIds = array_values(array_unique(array_map('intval', $newBookingSlot['resource_ids'])));
        sort($newBookingResourceIds);
        $newBookingResources = Resource::query()
            ->whereIn('resource_id', $newBookingResourceIds)
            ->orderBy('resource_id')
            ->get()
            ->keyBy('resource_id');

        $candidates = $this->candidatesFor(
            $booking,
            $newBookingResourceIds,
            $newBookingResources,
            $newBookingSlot,
            array_values(array_unique(array_map('intval', $movingBookingIds))),
            [],
            5,
            true,
            $affectedSegment,
        );

        return array_map(function (array $candidate): array {
            $candidateResources = Resource::query()
                ->whereIn('resource_id', $candidate['resource_ids'])
                ->orderBy('resource_id')
                ->get()
                ->map(fn (Resource $resource): array => [
                    'resource_id' => (int) $resource->resource_id,
                    'name' => $resource->name,
                    'type' => $resource->type,
                    'resource_type' => $resource->resource_type,
                ])
                ->all();

            return [
                ...$candidate,
                'resources' => $candidateResources,
            ];
        }, $candidates);
    }

    /**
     * Return the portion of a special event that overlaps a requested booking.
     *
     * @param  array{resource_ids: array<int>, start_date: string, end_date: string, start_time: ?string, end_time: ?string}  $newBookingSlot
     * @return array{resource_ids: array<int>, start_date: string, end_date: string, start_time: ?string, end_time: ?string}
     */
    public function affectedSpecialEventSegment(
        BookingRequest $booking,
        array $newBookingSlot,
    ): array {
        $original = $this->bookingSlot($booking);
        $affectedStart = Carbon::parse($original['start_date'])
            ->max(Carbon::parse($newBookingSlot['start_date']));
        $affectedEnd = Carbon::parse($original['end_date'])
            ->min(Carbon::parse($newBookingSlot['end_date']));

        if ($affectedStart->gt($affectedEnd)) {
            throw new \LogicException('The special event does not overlap the requested booking window.');
        }

        return [
            ...$original,
            'start_date' => $affectedStart->toDateString(),
            'end_date' => $affectedEnd->toDateString(),
        ];
    }

    /**
     * @param  array<int>  $eventResourceIds
     * @param  array<string, mixed>  $eventSlot
     * @param  array<int>  $movingIds
     * @param  array<int, array<string, mixed>>  $reserved
     * @param  array{resource_ids: array<int>, start_date: string, end_date: string, start_time: ?string, end_time: ?string}|null  $originalSlot
     * @return array<int, array<string, mixed>>
     */
    private function candidatesFor(
        BookingRequest $booking,
        array $eventResourceIds,
        Collection $eventResources,
        array $eventSlot,
        array $movingIds,
        array $reserved,
        int $limit,
        bool $ignoreOperatingHours = false,
        ?array $originalSlot = null,
    ): array {
        $original = $originalSlot ?? $this->bookingSlot($booking);
        $originalResourceIds = $original['resource_ids'];
        $resourceSets = $this->resourceSets($originalResourceIds);
        $timeSlots = $this->timeSlots($original);
        $candidateOptions = [];

        foreach ($timeSlots as $slot) {
            foreach ($resourceSets as $resourceIds) {
                $candidateOptions[] = [
                    ...$slot,
                    'resource_ids' => $resourceIds,
                    'days_moved' => abs(Carbon::parse($slot['start_date'])->diffInDays(Carbon::parse($original['start_date']), false)),
                    'resource_changed' => $resourceIds !== $originalResourceIds,
                    'minutes_moved' => $this->minutesMoved($original, $slot),
                ];
            }
        }

        usort($candidateOptions, fn (array $a, array $b): int => [
            $a['days_moved'],
            $a['resource_changed'] ? 1 : 0,
            $a['minutes_moved'],
            implode(',', $a['resource_ids']),
            $a['start_date'],
            $a['start_time'] ?? '',
        ] <=> [
            $b['days_moved'],
            $b['resource_changed'] ? 1 : 0,
            $b['minutes_moved'],
            implode(',', $b['resource_ids']),
            $b['start_date'],
            $b['start_time'] ?? '',
        ]);

        $candidates = [];
        foreach ($candidateOptions as $candidate) {
            if ($this->candidateIsAvailable(
                $candidate,
                $eventResourceIds,
                $eventResources,
                $eventSlot,
                $movingIds,
                $reserved,
                $ignoreOperatingHours,
            )) {
                $candidates[] = $candidate;
                if (count($candidates) >= $limit) {
                    break;
                }
            }
        }

        return $candidates;
    }

    /**
     * @param  array<int>  $originalIds
     * @return array<int, array<int>>
     */
    private function resourceSets(array $originalIds): array
    {
        $options = [];
        foreach ($originalIds as $originalId) {
            $source = Resource::withTrashed()->find($originalId);
            if (! $source) {
                return [];
            }

            $options[] = Resource::query()
                ->where('type', $source->type)
                ->where('resource_type', $source->resource_type)
                ->where('status', 'available')
                ->orderBy('resource_id')
                ->pluck('resource_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        $sets = [];
        $build = function (int $index, array $current) use (&$build, &$sets, $options): void {
            if ($index === count($options)) {
                sort($current);
                $sets[] = $current;

                return;
            }

            foreach ($options[$index] as $resourceId) {
                if (in_array($resourceId, $current, true)) {
                    continue;
                }
                $build($index + 1, [...$current, $resourceId]);
            }
        };
        $build(0, []);

        return $sets;
    }

    /**
     * @param  array<string, mixed>  $slot
     * @return array<int, array<string, mixed>>
     */
    private function timeSlots(array $slot): array
    {
        $allDay = $slot['start_time'] === null || $slot['end_time'] === null;
        if ($allDay) {
            $start = Carbon::parse($slot['start_date'])->startOfDay();
            $end = Carbon::parse($slot['end_date'])->endOfDay();
        } else {
            $start = Carbon::parse($slot['start_date'].' '.$slot['start_time']);
            $end = Carbon::parse($slot['end_date'].' '.$slot['end_time']);
        }

        $slots = [];
        for ($dayOffset = -7; $dayOffset <= 7; $dayOffset++) {
            if ($dayOffset === 0) {
                if ($allDay) {
                    $slots[] = $this->slotFromRange($start, $end, true);
                } else {
                    for ($minuteOffset = -1440; $minuteOffset <= 1440; $minuteOffset += 30) {
                        $candidateStart = $start->copy()->addMinutes($minuteOffset);
                        if (! $candidateStart->isSameDay($start)) {
                            continue;
                        }
                        $slots[] = $this->slotFromRange($candidateStart, $end->copy()->addMinutes($minuteOffset), false);
                    }
                }

                continue;
            }

            $candidateStart = $start->copy()->addDays($dayOffset);
            $candidateEnd = $end->copy()->addDays($dayOffset);
            $slots[] = $this->slotFromRange($candidateStart, $candidateEnd, $allDay);
        }

        return array_values(array_filter($slots, fn (array $candidate): bool => Carbon::parse($candidate['start_date'])->gte(Carbon::today())
        ));
    }

    /**
     * @return array{start_date: string, end_date: string, start_time: ?string, end_time: ?string}
     */
    private function slotFromRange(Carbon $start, Carbon $end, bool $allDay): array
    {
        return [
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'start_time' => $allDay ? null : $start->format('H:i:s'),
            'end_time' => $allDay ? null : $end->format('H:i:s'),
        ];
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<int>  $eventResourceIds
     * @param  array<string, mixed>  $eventSlot
     * @param  array<int>  $movingIds
     * @param  array<int, array<string, mixed>>  $reserved
     */
    private function candidateIsAvailable(
        array $candidate,
        array $eventResourceIds,
        Collection $eventResources,
        array $eventSlot,
        array $movingIds,
        array $reserved,
        bool $ignoreOperatingHours,
    ): bool {
        $candidateStart = $this->range($candidate)[0];
        $candidateEnd = $this->range($candidate)[1];

        foreach ($candidate['resource_ids'] as $resourceId) {
            $resource = Resource::query()->find($resourceId);
            if (! $resource || $resource->status !== 'available') {
                return false;
            }

            $restriction = $ignoreOperatingHours
                ? $this->availability->blockedPeriodRestriction(
                    $resource,
                    $candidate['start_date'],
                    $candidate['end_date'],
                )
                : $this->availability->scheduleRestriction(
                    $resource,
                    $candidate['start_date'],
                    $candidate['end_date'],
                    $candidate['start_time'],
                    $candidate['end_time'],
                );
            if ($restriction !== null) {
                return false;
            }

            $conflicts = $this->availability->findConfirmedConflicts(
                $resourceId,
                $candidate['start_date'],
                $candidate['end_date'],
                $candidate['start_time'],
                $candidate['end_time'],
                bufferMinutes: (int) ($resource->buffer_minutes ?? 30),
            );
            if ($conflicts->contains(fn (BookingRequest $conflict) => ! in_array((int) $conflict->booking_id, $movingIds, true))) {
                return false;
            }

            $bufferMinutes = (int) ($resource->buffer_minutes ?? 30);
            foreach ($eventResourceIds as $eventResourceId) {
                if ($eventResourceId !== $resourceId) {
                    continue;
                }
                $eventResource = $eventResources->get($eventResourceId);
                $eventBuffer = (int) ($eventResource?->buffer_minutes ?? 30);
                [$eventStart, $eventEnd] = $this->range($eventSlot);
                $buffer = max($bufferMinutes, $eventBuffer);
                if ($candidateStart->copy()->subMinutes($buffer)->lt($eventEnd) &&
                    $candidateEnd->copy()->addMinutes($buffer)->gt($eventStart)) {
                    return false;
                }
            }

            foreach ($reserved as $reservation) {
                if (! in_array($resourceId, $reservation['resource_ids'], true)) {
                    continue;
                }
                [$reservedStart, $reservedEnd] = $this->range($reservation);
                if ($candidateStart->copy()->subMinutes($bufferMinutes)->lt($reservedEnd) &&
                    $candidateEnd->copy()->addMinutes($bufferMinutes)->gt($reservedStart)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $slot
     * @return array{0: Carbon, 1: Carbon}
     */
    private function range(array $slot): array
    {
        if (! $slot['start_time'] || ! $slot['end_time']) {
            return [
                Carbon::parse($slot['start_date'])->startOfDay(),
                Carbon::parse($slot['end_date'])->endOfDay(),
            ];
        }

        return [
            Carbon::parse($slot['start_date'].' '.$slot['start_time']),
            Carbon::parse($slot['end_date'].' '.$slot['end_time']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function bookingSlot(BookingRequest $booking): array
    {
        $resourceIds = $booking->vehicles
            ->pluck('resource_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if ($resourceIds === []) {
            $resourceIds = [(int) $booking->resource_id];
        } elseif (! in_array((int) $booking->resource_id, $resourceIds, true)) {
            $resourceIds[] = (int) $booking->resource_id;
        }
        sort($resourceIds);

        return [
            'resource_ids' => $resourceIds,
            'start_date' => Carbon::parse($booking->start_date)->toDateString(),
            'end_date' => Carbon::parse($booking->end_date)->toDateString(),
            'start_time' => $booking->start_time,
            'end_time' => $booking->end_time,
        ];
    }

    /**
     * @param  array<string, mixed>  $original
     * @param  array<string, mixed>  $candidate
     */
    private function minutesMoved(array $original, array $candidate): int
    {
        if (! $original['start_time'] || ! $candidate['start_time']) {
            return 0;
        }

        $originalStart = Carbon::parse($original['start_date'].' '.$original['start_time']);
        $candidateStart = Carbon::parse($candidate['start_date'].' '.$candidate['start_time']);
        $originalMinutes = ($originalStart->hour * 60) + $originalStart->minute;
        $candidateMinutes = ($candidateStart->hour * 60) + $candidateStart->minute;

        return abs($candidateMinutes - $originalMinutes);
    }
}
