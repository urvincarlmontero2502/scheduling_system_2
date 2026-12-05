<?php

namespace App\Services;

use App\Models\BookingRequest;
use App\Models\Resource;
use App\Models\ResourceBlockedPeriod;
use App\Models\SpecialEventTemplate;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SpecialEventMoveService
{
    private const TIMEZONE = 'Asia/Manila';

    private const BOOKING_OVERRIDE_GROUPS = [
        'same_month' => 'Same month, other dates',
        'same_date_next_month' => 'Same date next month',
        'other_resources' => 'Other resources',
    ];

    public function __construct(
        private readonly BookingAvailabilityService $availability,
        private readonly ActivityLogger $activityLogger,
        private readonly SpecialEventReservationSeeder $reservationSeeder,
    ) {}

    /**
     * Suggest same-time destinations for a whole special event displaced by a booking.
     *
     * @param  array{resource_ids: array<int>, start_date: string, end_date: string, start_time: ?string, end_time: ?string}  $eventSlot
     * @param  array{resource_ids: array<int>, start_date: string, end_date: string, start_time: ?string, end_time: ?string}  $newBookingSlot
     * @param  array<int>  $movingBookingIds
     * @return array<int, array<string, mixed>>
     */
    public function bookingOverrideCandidates(
        BookingRequest $booking,
        array $eventSlot,
        array $newBookingSlot,
        array $movingBookingIds,
        ?string $relocationMonth = null,
    ): array {
        $sourceMonth = Carbon::parse($eventSlot['start_date'], self::TIMEZONE)->format('Y-m');
        $targetMonth = $relocationMonth ?? $sourceMonth;
        $targetStart = $this->bookingOverrideTargetStart($targetMonth, $sourceMonth, $relocationMonth !== null);
        $targetEnd = $targetStart->copy()->endOfMonth();
        $eventStart = Carbon::parse($eventSlot['start_date'], self::TIMEZONE);
        $eventEnd = Carbon::parse($eventSlot['end_date'], self::TIMEZONE);
        $spanDays = (int) $eventStart->diffInDays($eventEnd);
        $targetDay = min((int) $eventStart->format('j'), $targetEnd->day);
        $targetDate = $targetStart->copy()->day($targetDay);
        $originalResourceIds = array_values(array_unique(array_map('intval', $eventSlot['resource_ids'])));
        sort($originalResourceIds);

        if ($originalResourceIds === []) {
            return [];
        }

        $originalResources = Resource::withTrashed()
            ->whereIn('resource_id', $originalResourceIds)
            ->orderBy('resource_id')
            ->get()
            ->keyBy('resource_id');
        if ($originalResources->count() !== count($originalResourceIds)) {
            return [];
        }

        $availableResources = Resource::query()
            ->where('status', 'available')
            ->orderBy('resource_id')
            ->get(['resource_id', 'name', 'type', 'resource_type', 'status', 'buffer_minutes']);
        $resourceSets = [$originalResourceIds];
        foreach ($originalResourceIds as $index => $resourceId) {
            $originalResource = $originalResources->get($resourceId);
            foreach ($availableResources as $availableResource) {
                if (
                    $availableResource->type !== $originalResource->type
                    || $availableResource->resource_type !== $originalResource->resource_type
                    || (int) $availableResource->resource_id === $resourceId
                ) {
                    continue;
                }

                $resourceSet = $originalResourceIds;
                $resourceSet[$index] = (int) $availableResource->resource_id;
                sort($resourceSet);
                if (! in_array($resourceSet, $resourceSets, true)) {
                    $resourceSets[] = $resourceSet;
                }
            }
        }

        $candidateResourceIds = array_values(array_unique(array_merge(...$resourceSets)));
        $resourcesById = Resource::withTrashed()
            ->whereIn('resource_id', $candidateResourceIds)
            ->orderBy('resource_id')
            ->get()
            ->keyBy('resource_id');
        $newBookingResourceIds = array_values(array_unique(array_map('intval', $newBookingSlot['resource_ids'])));
        $newBookingResources = Resource::withTrashed()
            ->whereIn('resource_id', $newBookingResourceIds)
            ->get()
            ->keyBy('resource_id');
        $movingIds = array_values(array_unique(array_map('intval', $movingBookingIds)));
        $candidateData = fn (
            array $resourceIds,
            Carbon $start,
            string $group,
            bool $dateAdjusted = false,
        ): array => $this->bookingOverrideCandidateData(
            $resourceIds,
            $resourcesById,
            $start->toDateString(),
            $start->copy()->addDays($spanDays)->toDateString(),
            $eventSlot['start_time'],
            $eventSlot['end_time'],
            $group,
            self::BOOKING_OVERRIDE_GROUPS[$group],
            $dateAdjusted,
            $this->daysMoved($eventStart, $start),
            $targetMonth,
        );

        $groups = [
            'same_month' => [],
            'same_date_next_month' => [],
            'other_resources' => [],
        ];
        foreach ($this->nearestDates($targetDate->toDateString(), $targetStart, $targetEnd) as $date) {
            $candidateStart = Carbon::parse($date, self::TIMEZONE);
            if ($candidateStart->toDateString() === $eventStart->toDateString()) {
                continue;
            }

            $candidateEnd = $candidateStart->copy()->addDays($spanDays);
            if ($candidateEnd->gt($targetEnd)) {
                continue;
            }

            $candidate = $candidateData($originalResourceIds, $candidateStart, 'same_month');
            if ($this->bookingOverrideCandidateIsFree(
                $candidate,
                $newBookingSlot,
                $movingIds,
                $resourcesById,
                $newBookingResources,
            )) {
                $groups['same_month'][] = $candidate;
                if (count($groups['same_month']) >= 5) {
                    break;
                }
            }
        }

        $nextMonthStart = $targetStart->copy()->addMonth()->startOfMonth();
        $nextMonthEnd = $nextMonthStart->copy()->endOfMonth();
        $nextMonthDay = min((int) $eventStart->format('j'), $nextMonthEnd->day);
        $nextMonthDate = $nextMonthStart->copy()->day($nextMonthDay);
        $nextMonthCandidateEnd = $nextMonthDate->copy()->addDays($spanDays);
        if ($nextMonthCandidateEnd->lte($nextMonthEnd)) {
            $nextMonthCandidate = $candidateData(
                $originalResourceIds,
                $nextMonthDate,
                'same_date_next_month',
                $nextMonthDay !== (int) $eventStart->format('j'),
            );
            if ($this->bookingOverrideCandidateIsFree(
                $nextMonthCandidate,
                $newBookingSlot,
                $movingIds,
                $resourcesById,
                $newBookingResources,
            )) {
                $groups['same_date_next_month'][] = $nextMonthCandidate;
            }
        }

        foreach (array_slice($resourceSets, 1) as $resourceIds) {
            $candidate = $candidateData($resourceIds, $eventStart, 'other_resources');
            if ($this->bookingOverrideCandidateIsFree(
                $candidate,
                $newBookingSlot,
                $movingIds,
                $resourcesById,
                $newBookingResources,
            )) {
                $groups['other_resources'][] = $candidate;
                if (count($groups['other_resources']) >= 5) {
                    break;
                }
            }
        }

        return array_merge(...array_values($groups));
    }

    /**
     * List upcoming special-event occurrences grouped by month and template.
     *
     * @return array{months: array<int, array<string, mixed>>}
     */
    public function sources(): array
    {
        $bookings = $this->upcomingSpecialEventBookings();
        $templateNames = $this->templateNamesFor($bookings);
        $months = [];

        foreach ($bookings as $booking) {
            $date = Carbon::parse($booking->start_date)->toDateString();
            $monthKey = substr($date, 0, 7);
            $templateId = $booking->special_event_template_id
                ? (int) $booking->special_event_template_id
                : null;
            $eventKey = $templateId === null
                ? 'booking:'.($booking->full_name ?: 'special-event')
                : 'template:'.$templateId;

            if (! isset($months[$monthKey])) {
                $monthDate = Carbon::createFromFormat('!Y-m', $monthKey, self::TIMEZONE);
                $months[$monthKey] = [
                    'year' => (int) $monthDate->format('Y'),
                    'month' => (int) $monthDate->format('n'),
                    'value' => $monthKey,
                    'label' => $monthDate->format('F Y'),
                    'events' => [],
                ];
            }

            if (! isset($months[$monthKey]['events'][$eventKey])) {
                $months[$monthKey]['events'][$eventKey] = [
                    'template_id' => $templateId,
                    'event_name' => $templateId === null
                        ? ($booking->full_name ?: 'Special event')
                        : (($templateNames[$templateId] ?? null) ?: ($booking->full_name ?: 'Special event')),
                    'reservation_count' => 0,
                    'dates' => [],
                ];
            }

            $event = &$months[$monthKey]['events'][$eventKey];
            $event['reservation_count']++;
            $event['dates'][$date] = ($event['dates'][$date] ?? 0) + 1;
            unset($event);
        }

        foreach ($months as &$month) {
            $events = array_values($month['events']);
            foreach ($events as &$event) {
                ksort($event['dates']);
                $event['dates'] = array_map(
                    fn (string $date, int $count): array => [
                        'date' => $date,
                        'reservation_count' => $count,
                    ],
                    array_keys($event['dates']),
                    array_values($event['dates']),
                );
            }
            unset($event);

            usort($events, fn (array $left, array $right): int => strcasecmp(
                $left['event_name'],
                $right['event_name'],
            ));
            $month['events'] = $events;
            $month['reservation_count'] = array_sum(array_column($events, 'reservation_count'));
        }
        unset($month);

        return ['months' => array_values($months)];
    }

    /**
     * Build a read-only plan for moving selected occurrences into another month.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function preview(array $input): array
    {
        $selection = $this->validatePreviewInput($input);
        $sourceStart = $selection['source_start'];
        $sourceEnd = $selection['source_end'];
        $targetStart = $selection['target_start'];
        $targetEnd = $selection['target_end'];

        $bookings = $this->sourceBookings(
            $sourceStart,
            $sourceEnd,
            $selection['template_ids'],
            $selection['dates'],
        );
        $templateNames = $this->templateNamesFor($bookings);
        $movingIds = $bookings->pluck('booking_id')->map(fn ($id): int => (int) $id)->all();

        $sourceResourceIds = $bookings->pluck('resource_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        $resourcesById = Resource::withTrashed()
            ->whereIn('resource_id', $sourceResourceIds)
            ->get(['resource_id', 'name', 'type', 'resource_type', 'status', 'buffer_minutes', 'deleted_at'])
            ->keyBy('resource_id');
        $availableResources = Resource::query()
            ->where('status', 'available')
            ->orderBy('resource_id')
            ->get(['resource_id', 'name', 'type', 'resource_type', 'status', 'buffer_minutes']);

        $candidateResourceIds = $resourcesById->keys()
            ->merge($availableResources->pluck('resource_id'))
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        $blockedPeriods = $this->blockedPeriodsForPreview(
            $candidateResourceIds,
            $targetStart,
            $targetEnd,
        );

        $placements = [];
        foreach ($bookings as $booking) {
            $originalDate = Carbon::parse($booking->start_date)->toDateString();
            $originalDay = (int) Carbon::parse($originalDate)->format('j');
            $newDay = min($originalDay, $targetEnd->day);
            $newDate = $targetStart->copy()->day($newDay)->toDateString();
            $resourceId = (int) $booking->resource_id;

            $placements[] = [
                'booking' => $booking,
                'resource_id' => $resourceId,
                'new_date' => $newDate,
                'date_adjusted' => $newDay !== $originalDay,
                'collision' => false,
            ];
        }

        $placementGroups = collect($placements)->groupBy(
            fn (array $placement): string => $placement['resource_id'].'|'.$placement['new_date'],
            preserveKeys: true,
        );
        foreach ($placementGroups as $group) {
            if ($group->count() < 2) {
                continue;
            }

            foreach ($group->keys() as $placementIndex) {
                $placements[$placementIndex]['collision'] = true;
            }
        }

        $occupiedDefaultSlots = [];
        foreach ($placements as $placement) {
            $occupiedDefaultSlots[$this->slotKey($placement['resource_id'], $placement['new_date'])] = true;
        }

        $today = Carbon::now(self::TIMEZONE)->toDateString();
        $conflictCache = [];
        $items = [];

        foreach ($placements as $placement) {
            /** @var BookingRequest $booking */
            $booking = $placement['booking'];
            $resourceId = $placement['resource_id'];
            $resource = $resourcesById->get($resourceId);
            $date = $placement['new_date'];
            $conflicts = $this->externalConflicts(
                $resourceId,
                $date,
                $booking->start_time,
                $booking->end_time,
                $movingIds,
                $conflictCache,
            );
            $reason = $this->defaultReason(
                $resource,
                $resourceId,
                $date,
                $today,
                $blockedPeriods,
                $conflicts,
                $placement['collision'],
            );
            $item = [
                'booking_id' => (int) $booking->booking_id,
                'event_name' => $this->eventName($booking, $templateNames),
                'resource' => $this->resourceData($resource, $resourceId),
                'original' => [
                    'dates' => [
                        'start_date' => Carbon::parse($booking->start_date)->toDateString(),
                        'end_date' => Carbon::parse($booking->end_date)->toDateString(),
                    ],
                    'times' => [
                        'start_time' => $booking->start_time,
                        'end_time' => $booking->end_time,
                    ],
                ],
                'proposed' => [
                    'resource' => $this->resourceData($resource, $resourceId),
                    'dates' => [
                        'start_date' => $date,
                        'end_date' => $date,
                    ],
                    'times' => [
                        'start_time' => $booking->start_time,
                        'end_time' => $booking->end_time,
                    ],
                    'date_adjusted' => $placement['date_adjusted'],
                ],
                'status' => $reason === null ? 'ready' : 'needs_review',
                'reason' => $reason,
                'message' => $this->reasonMessage($reason),
                'conflicts' => $this->conflictDetails($conflicts),
                'suggestions' => [],
            ];
            $items[] = $item;
        }

        foreach ($items as $index => $item) {
            if ($item['status'] !== 'needs_review') {
                continue;
            }

            $placement = $placements[$index];
            $booking = $placement['booking'];
            $resource = $resourcesById->get($placement['resource_id']);
            $items[$index]['suggestions'] = $this->suggestionsFor(
                $resource,
                $placement['resource_id'],
                $placement['new_date'],
                $booking->start_time,
                $booking->end_time,
                $targetStart,
                $targetEnd,
                $today,
                $availableResources,
                $blockedPeriods,
                $occupiedDefaultSlots,
                $movingIds,
                $conflictCache,
            );
        }

        $readyCount = collect($items)->where('status', 'ready')->count();

        return [
            'source_label' => $sourceStart->format('F Y'),
            'target_label' => $targetStart->format('F Y'),
            'summary' => [
                'total' => count($items),
                'ready' => $readyCount,
                'needs_review' => count($items) - $readyCount,
            ],
            'items' => $items,
        ];
    }

    /**
     * Apply a reviewed move plan atomically.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function apply(array $input, User $actor): array
    {
        $selection = $this->validatePreviewInput($input);
        $resolutions = $this->normalizeResolutions($input['resolutions'] ?? []);
        $initialPlan = $this->preview($input);
        $initialIds = array_column($initialPlan['items'], 'booking_id');

        if ($initialIds === []) {
            return $this->withApplyStatus($initialPlan, false, 'No upcoming reservations match the selection.');
        }

        foreach (array_keys($resolutions) as $bookingId) {
            if (! in_array($bookingId, $initialIds, true)) {
                throw ValidationException::withMessages([
                    'resolutions' => 'Every resolution must refer to a reservation in the selected source month.',
                ]);
            }
        }

        $resourceIds = [];
        foreach ($initialPlan['items'] as $item) {
            $resourceIds[] = (int) $item['resource']['resource_id'];
        }
        foreach ($resolutions as $resolution) {
            $resourceIds[] = $resolution['resource_id'];
        }
        $resourceIds = array_values(array_unique($resourceIds));

        return DB::transaction(function () use (
            $actor,
            $initialIds,
            $initialPlan,
            $input,
            $resolutions,
            $resourceIds,
            $selection,
        ): array {
            $lockedResources = Resource::withTrashed()
                ->whereIn('resource_id', $resourceIds)
                ->orderBy('resource_id')
                ->lockForUpdate()
                ->get(['resource_id', 'name', 'type', 'resource_type', 'status', 'buffer_minutes', 'deleted_at'])
                ->keyBy('resource_id');

            $lockedBookings = BookingRequest::query()
                ->whereIn('booking_id', $initialIds)
                ->orderBy('booking_id')
                ->lockForUpdate()
                ->get(['booking_id', 'special_event_template_id'])
                ->keyBy('booking_id');
            $templateIds = $lockedBookings
                ->pluck('special_event_template_id')
                ->filter()
                ->map(fn ($templateId): int => (int) $templateId)
                ->unique()
                ->values()
                ->all();
            $lockedTemplates = SpecialEventTemplate::query()
                ->whereIn('id', $templateIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $freshPlan = $this->preview($input);
            if (
                $lockedBookings->count() !== count($initialIds) ||
                $this->planFingerprint($initialPlan) !== $this->planFingerprint($freshPlan)
            ) {
                return $this->withApplyStatus(
                    $freshPlan,
                    false,
                    'The reservations or availability changed. Review the refreshed plan before applying.',
                );
            }

            $blockedPeriods = $this->blockedPeriodsFor(
                $resourceIds,
                $selection['target_start'],
                $selection['target_end'],
            );
            [$resolvedPlan, $destinations] = $this->resolvePlan(
                $freshPlan,
                $resolutions,
                $lockedResources,
                $blockedPeriods,
                $selection['target_start'],
                $selection['target_end'],
                $initialIds,
            );

            if (collect($resolvedPlan['items'])->contains(
                fn (array $item): bool => $item['status'] === 'needs_review',
            )) {
                return $this->withApplyStatus(
                    $resolvedPlan,
                    false,
                    'Every reservation must have a free destination before the move can be applied.',
                );
            }
            $recurringScheduleChanges = $this->recurringScheduleChanges(
                $resolvedPlan['items'],
                $destinations,
                $lockedBookings,
                $lockedTemplates,
                $selection['source_start'],
            );

            $batchId = (string) Str::uuid();
            $moves = [];
            foreach ($resolvedPlan['items'] as $item) {
                $bookingId = (int) $item['booking_id'];
                $destination = $destinations[$bookingId];
                $originalResourceId = (int) $item['resource']['resource_id'];
                $originalDate = $item['original']['dates']['start_date'];
                $templateId = $lockedBookings->get($bookingId)?->special_event_template_id;

                if ($templateId !== null) {
                    DB::table('special_event_moves')
                        ->where('booking_id', $bookingId)
                        ->where('template_id', $templateId)
                        ->where('original_resource_id', $destination['resource_id'])
                        ->where('original_date', $destination['date'])
                        ->delete();
                }

                BookingRequest::query()
                    ->where('booking_id', $bookingId)
                    ->update([
                        'resource_id' => $destination['resource_id'],
                        'start_date' => $destination['date'],
                        'end_date' => $destination['date'],
                    ]);

                $moves[] = [
                    'batch_id' => $batchId,
                    'booking_id' => $bookingId,
                    'template_id' => $templateId,
                    'original_resource_id' => $originalResourceId,
                    'original_date' => $originalDate,
                    'new_resource_id' => $destination['resource_id'],
                    'new_date' => $destination['date'],
                    'moved_by' => $actor->user_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            DB::table('special_event_moves')->insert($moves);
            $this->applyRecurringScheduleChanges($recurringScheduleChanges);
            $this->activityLogger->record(
                $actor,
                'special_event.moved',
                'Moved '.count($moves).' special-event reservations from '
                    .$resolvedPlan['source_label'].' to '.$resolvedPlan['target_label'].'.',
                'special_event_move_batch',
                $batchId,
                [
                    'batch_id' => $batchId,
                    'moves' => array_map(fn (array $move): array => [
                        'booking_id' => $move['booking_id'],
                        'from' => [
                            'resource_id' => $move['original_resource_id'],
                            'date' => $move['original_date'],
                        ],
                        'to' => [
                            'resource_id' => $move['new_resource_id'],
                            'date' => $move['new_date'],
                        ],
                    ], $moves),
                ],
            );

            $result = $this->withApplyStatus($resolvedPlan, true, null, $batchId);
            if ($lockedBookings->contains(
                fn (BookingRequest $booking): bool => $booking->special_event_template_id !== null,
            )) {
                $result['recurring_schedule_updated'] = $recurringScheduleChanges !== [];
            }

            return $result;
        });
    }

    /**
     * Permanently shift a recurring template only when its complete occurrence moves together.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, array{resource_id: int, date: string}>  $destinations
     * @param  Collection<int, BookingRequest>  $lockedBookings
     * @param  Collection<int, SpecialEventTemplate>  $lockedTemplates
     * @return array<int, array<string, mixed>>
     */
    private function recurringScheduleChanges(
        array $items,
        array $destinations,
        Collection $lockedBookings,
        Collection $lockedTemplates,
        Carbon $sourceStart,
    ): array {
        $itemsByTemplate = [];
        foreach ($items as $item) {
            $booking = $lockedBookings->get((int) $item['booking_id']);
            $templateId = (int) ($booking?->special_event_template_id ?? 0);
            if ($templateId > 0) {
                $itemsByTemplate[$templateId][] = $item;
            }
        }

        $changes = [];
        foreach ($itemsByTemplate as $templateId => $templateItems) {
            /** @var SpecialEventTemplate|null $template */
            $template = $lockedTemplates->get($templateId);
            if ($template === null || $sourceStart->year < (int) $template->start_year) {
                continue;
            }

            $oldStart = $this->annualTemplateDate(
                $sourceStart->year,
                (int) $template->start_month,
                (int) $template->start_day,
            );
            $oldEnd = $this->annualTemplateDate(
                $sourceStart->year,
                (int) $template->end_month,
                (int) $template->end_day,
            );
            if (
                $oldStart->format('Y-m') !== $sourceStart->format('Y-m')
                || $oldEnd->format('Y-m') !== $sourceStart->format('Y-m')
            ) {
                continue;
            }

            $expectedDates = [];
            for ($date = $oldStart->copy(); $date->lte($oldEnd); $date->addDay()) {
                $expectedDates[] = $date->toDateString();
            }

            $resourceIds = array_values(array_unique(array_map(
                'intval',
                $template->resource_ids ?? [],
            )));
            sort($resourceIds, SORT_NUMERIC);
            if ($expectedDates === [] || $resourceIds === []) {
                continue;
            }

            $occurrenceBookings = BookingRequest::query()
                ->where('special_event_template_id', $templateId)
                ->where('is_special_event', true)
                ->where('status', 'confirmed')
                ->whereNull('deleted_at')
                ->whereIn('start_date', $expectedDates)
                ->get(['booking_id', 'resource_id', 'start_date']);

            $expectedSlots = [];
            foreach ($expectedDates as $date) {
                foreach ($resourceIds as $resourceId) {
                    $expectedSlots[] = $resourceId.'|'.$date;
                }
            }
            $actualSlots = $occurrenceBookings
                ->map(fn (BookingRequest $booking): string => (int) $booking->resource_id
                    .'|'.Carbon::parse($booking->start_date)->toDateString())
                ->all();
            sort($expectedSlots);
            sort($actualSlots);
            if ($actualSlots !== $expectedSlots) {
                continue;
            }

            $occurrenceBookingIds = $occurrenceBookings
                ->pluck('booking_id')
                ->map(fn ($bookingId): int => (int) $bookingId)
                ->sort()
                ->values()
                ->all();
            $selectedBookingIds = array_map(
                fn (array $item): int => (int) $item['booking_id'],
                $templateItems,
            );
            sort($selectedBookingIds, SORT_NUMERIC);
            if ($selectedBookingIds !== $occurrenceBookingIds) {
                continue;
            }

            $destinationDateBySourceDate = [];
            $destinationResourcesBySourceDate = [];
            $isConsistent = true;
            foreach ($templateItems as $item) {
                $bookingId = (int) $item['booking_id'];
                $sourceDate = Carbon::parse($item['original']['dates']['start_date'])->toDateString();
                $destination = $destinations[$bookingId] ?? null;
                if ($destination === null) {
                    $isConsistent = false;
                    break;
                }

                $destinationDate = Carbon::parse($destination['date'])->toDateString();
                if (
                    isset($destinationDateBySourceDate[$sourceDate])
                    && $destinationDateBySourceDate[$sourceDate] !== $destinationDate
                ) {
                    $isConsistent = false;
                    break;
                }

                $destinationDateBySourceDate[$sourceDate] = $destinationDate;
                $destinationResourcesBySourceDate[$sourceDate][] = (int) $destination['resource_id'];
            }

            if (! $isConsistent) {
                continue;
            }

            $newDates = [];
            $newResourceIds = null;
            foreach ($expectedDates as $sourceDate) {
                if (! isset($destinationDateBySourceDate[$sourceDate])) {
                    $isConsistent = false;
                    break;
                }

                $dateResourceIds = array_values(array_unique(
                    $destinationResourcesBySourceDate[$sourceDate],
                ));
                sort($dateResourceIds, SORT_NUMERIC);
                if (
                    count($dateResourceIds) !== count($resourceIds)
                    || ($newResourceIds !== null && $newResourceIds !== $dateResourceIds)
                ) {
                    $isConsistent = false;
                    break;
                }

                $newResourceIds ??= $dateResourceIds;
                $newDates[] = $destinationDateBySourceDate[$sourceDate];
            }

            if (! $isConsistent || $newDates === []) {
                continue;
            }

            $newStart = Carbon::parse($newDates[0], self::TIMEZONE);
            foreach ($newDates as $offset => $newDate) {
                if ($newDate !== $newStart->copy()->addDays($offset)->toDateString()) {
                    $isConsistent = false;
                    break;
                }
            }
            $newEnd = Carbon::parse($newDates[count($newDates) - 1], self::TIMEZONE);
            if (! $isConsistent || $newStart->year !== $newEnd->year) {
                continue;
            }

            $newAttributes = [
                'start_year' => $newStart->year,
                'start_month' => $newStart->month,
                'start_day' => $newStart->day,
                'end_month' => $newEnd->month,
                'end_day' => $newEnd->day,
                'resource_ids' => $newResourceIds,
            ];
            $currentResourceIds = array_values(array_unique(array_map(
                'intval',
                $template->resource_ids ?? [],
            )));
            sort($currentResourceIds, SORT_NUMERIC);
            if (
                (int) $template->start_year === $newAttributes['start_year']
                && (int) $template->start_month === $newAttributes['start_month']
                && (int) $template->start_day === $newAttributes['start_day']
                && (int) $template->end_month === $newAttributes['end_month']
                && (int) $template->end_day === $newAttributes['end_day']
                && $currentResourceIds === $newResourceIds
            ) {
                continue;
            }

            $changes[$templateId] = [
                'template' => $template,
                'attributes' => $newAttributes,
                'booking_ids' => $occurrenceBookingIds,
                'old_schedule' => [
                    'start_year' => (int) $template->start_year,
                    'start_month' => (int) $template->start_month,
                    'start_day' => (int) $template->start_day,
                    'end_month' => (int) $template->end_month,
                    'end_day' => (int) $template->end_day,
                ],
            ];
        }

        return $changes;
    }

    /**
     * @param  array<int, array<string, mixed>>  $changes
     */
    private function applyRecurringScheduleChanges(array $changes): void
    {
        $today = Carbon::now(self::TIMEZONE)->toDateString();

        foreach ($changes as $change) {
            /** @var SpecialEventTemplate $template */
            $template = $change['template'];
            $template->forceFill($change['attributes'])->save();

            $obsoleteBookingIds = DB::table('booking_request')
                ->where('special_event_template_id', $template->id)
                ->where('status', 'confirmed')
                ->whereNull('deleted_at')
                ->whereDate('start_date', '>=', $today)
                ->get(['booking_id', 'start_date'])
                ->filter(function (object $booking) use ($change): bool {
                    if (in_array((int) $booking->booking_id, $change['booking_ids'], true)) {
                        return false;
                    }

                    $date = Carbon::parse($booking->start_date);
                    $monthDay = $date->month * 100 + $date->day;
                    $oldStart = (int) $change['old_schedule']['start_month'] * 100
                        + (int) $change['old_schedule']['start_day'];
                    $oldEnd = (int) $change['old_schedule']['end_month'] * 100
                        + (int) $change['old_schedule']['end_day'];

                    return $date->year >= $change['old_schedule']['start_year']
                        && $monthDay >= $oldStart
                        && $monthDay <= $oldEnd;
                })
                ->pluck('booking_id')
                ->map(fn ($bookingId): int => (int) $bookingId)
                ->all();

            if ($obsoleteBookingIds !== []) {
                DB::table('booking_request')
                    ->whereIn('booking_id', $obsoleteBookingIds)
                    ->delete();
            }

            $this->reservationSeeder->syncTemplate($template, rejectConflicts: true);
        }
    }

    private function annualTemplateDate(int $year, int $month, int $day): Carbon
    {
        $lastDay = Carbon::create($year, $month, 1, 0, 0, 0, self::TIMEZONE)->daysInMonth;

        return Carbon::create(
            $year,
            $month,
            min($day, $lastDay),
            0,
            0,
            0,
            self::TIMEZONE,
        );
    }

    /**
     * @return EloquentCollection<int, BookingRequest>
     */
    private function upcomingSpecialEventBookings(): EloquentCollection
    {
        $now = Carbon::now(self::TIMEZONE);

        return BookingRequest::query()
            ->select([
                'booking_id',
                'resource_id',
                'full_name',
                'start_date',
                'end_date',
                'end_time',
                'is_special_event',
                'special_event_template_id',
            ])
            ->where('is_special_event', true)
            ->where('status', 'confirmed')
            ->whereDate('end_date', '>=', $now->toDateString())
            ->orderBy('start_date')
            ->orderBy('booking_id')
            ->get()
            ->filter(fn (BookingRequest $booking): bool => $this->hasNotOccurred($booking, $now))
            ->values();
    }

    /**
     * @param  array<int>  $templateIds
     * @param  array<string>  $dates
     * @return EloquentCollection<int, BookingRequest>
     */
    private function sourceBookings(
        Carbon $sourceStart,
        Carbon $sourceEnd,
        array $templateIds,
        array $dates,
    ): EloquentCollection {
        $now = Carbon::now(self::TIMEZONE);

        return BookingRequest::query()
            ->select([
                'booking_id',
                'resource_id',
                'full_name',
                'purpose',
                'priority_tier',
                'start_date',
                'end_date',
                'start_time',
                'end_time',
                'status',
                'is_special_event',
                'special_event_template_id',
            ])
            ->where('is_special_event', true)
            ->where('status', 'confirmed')
            ->whereBetween('start_date', [$sourceStart->toDateString(), $sourceEnd->toDateString()])
            ->when($templateIds !== [], fn ($query) => $query->whereIn('special_event_template_id', $templateIds))
            ->when($dates !== [], fn ($query) => $query->whereIn('start_date', $dates))
            ->orderBy('start_date')
            ->orderBy('booking_id')
            ->get()
            ->filter(fn (BookingRequest $booking): bool => $this->hasNotOccurred($booking, $now))
            ->values();
    }

    /**
     * @param  array<int>  $resourceIds
     * @return Collection<int, Collection<int, ResourceBlockedPeriod>>
     */
    private function blockedPeriodsFor(array $resourceIds, Carbon $targetStart, Carbon $targetEnd): Collection
    {
        if (! Schema::hasTable('resource_blocked_periods')) {
            return collect();
        }

        return ResourceBlockedPeriod::query()
            ->whereIn('resource_id', $resourceIds)
            ->whereDate('start_date', '<=', $targetEnd->toDateString())
            ->whereDate('end_date', '>=', $targetStart->toDateString())
            ->get(['resource_id', 'start_date', 'end_date'])
            ->groupBy('resource_id');
    }

    /**
     * @param  array<int>  $resourceIds
     * @return Collection<int, Collection<int, ResourceBlockedPeriod>>
     */
    private function blockedPeriodsForPreview(
        array $resourceIds,
        Carbon $targetStart,
        Carbon $targetEnd,
    ): Collection {
        return $this->blockedPeriodsFor($resourceIds, $targetStart, $targetEnd);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<int, array{resource_id: int, date: string}>  $resolutions
     * @param  Collection<int, resource>  $lockedResources
     * @param  Collection<int, Collection<int, ResourceBlockedPeriod>>  $blockedPeriods
     * @param  array<int>  $movingIds
     * @return array{0: array<string, mixed>, 1: array<int, array{resource_id: int, date: string}>}
     */
    private function resolvePlan(
        array $plan,
        array $resolutions,
        Collection $lockedResources,
        Collection $blockedPeriods,
        Carbon $targetStart,
        Carbon $targetEnd,
        array $movingIds,
    ): array {
        $destinations = [];
        $conflictCache = [];
        $today = Carbon::now(self::TIMEZONE)->toDateString();

        foreach ($plan['items'] as &$item) {
            $bookingId = (int) $item['booking_id'];
            $resolution = $resolutions[$bookingId] ?? null;

            if ($item['status'] === 'ready') {
                if ($resolution !== null) {
                    $this->markNeedsReview($item, 'invalid_choice');

                    continue;
                }

                $destinations[$bookingId] = [
                    'resource_id' => (int) $item['proposed']['resource']['resource_id'],
                    'date' => $item['proposed']['dates']['start_date'],
                ];

                continue;
            }

            if ($resolution === null) {
                continue;
            }

            $resource = $lockedResources->get($resolution['resource_id']);
            $item['proposed']['resource'] = $this->resourceData($resource, $resolution['resource_id']);
            $item['proposed']['dates']['start_date'] = $resolution['date'];
            $item['proposed']['dates']['end_date'] = $resolution['date'];
            $item['conflicts'] = [];
            $reason = $this->resolutionReason(
                $item,
                $lockedResources->get($item['resource']['resource_id']),
                $resource,
                $resolution,
                $targetStart,
                $targetEnd,
                $today,
                $blockedPeriods,
                $movingIds,
                $conflictCache,
            );
            if ($reason !== null) {
                $this->markNeedsReview($item, $reason);
                if ($reason === 'conflict') {
                    $item['conflicts'] = $this->conflictDetails($this->externalConflicts(
                        $resolution['resource_id'],
                        $resolution['date'],
                        $item['proposed']['times']['start_time'],
                        $item['proposed']['times']['end_time'],
                        $movingIds,
                        $conflictCache,
                    ));
                }

                continue;
            }

            $item['status'] = 'resolved';
            $item['reason'] = null;
            $item['message'] = null;
            $item['conflicts'] = [];
            $destinations[$bookingId] = $resolution;
        }
        unset($item);

        $destinationGroups = collect($destinations)->groupBy(
            fn (array $destination): string => $destination['resource_id'].'|'.$destination['date'],
            preserveKeys: true,
        );
        foreach ($destinationGroups as $group) {
            if ($group->count() < 2) {
                continue;
            }

            foreach ($group->keys() as $bookingId) {
                $index = collect($plan['items'])->search(
                    fn (array $item): bool => (int) $item['booking_id'] === (int) $bookingId,
                );
                $this->markNeedsReview($plan['items'][$index], 'collision');
                unset($destinations[$bookingId]);
            }
        }

        $this->refreshSummary($plan);

        return [$plan, $destinations];
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array{resource_id: int, date: string}  $resolution
     * @param  Collection<int, Collection<int, ResourceBlockedPeriod>>  $blockedPeriods
     * @param  array<int>  $movingIds
     * @param  array<string, array<int, BookingRequest>>  $conflictCache
     */
    private function resolutionReason(
        array $item,
        ?Resource $originalResource,
        ?Resource $resource,
        array $resolution,
        Carbon $targetStart,
        Carbon $targetEnd,
        string $today,
        Collection $blockedPeriods,
        array $movingIds,
        array &$conflictCache,
    ): ?string {
        $date = $resolution['date'];
        if ($date < $targetStart->toDateString() || $date > $targetEnd->toDateString()) {
            return 'invalid_choice';
        }

        if (! $resource || ! $originalResource) {
            return 'invalid_choice';
        }

        $sameResource = (int) $resource->resource_id === (int) $originalResource->resource_id;
        $sameType = $resource->type === $originalResource->type
            && $resource->resource_type === $originalResource->resource_type;
        if (! $sameResource && ! $sameType) {
            return 'invalid_choice';
        }

        if ($resource->status !== 'available' || $resource->trashed()) {
            return 'resource_unavailable';
        }

        if ($date < $today) {
            return 'past_date';
        }

        if ($this->isBlocked($blockedPeriods, (int) $resource->resource_id, $date)) {
            return 'blocked_date';
        }

        return $this->externalConflicts(
            (int) $resource->resource_id,
            $date,
            $item['proposed']['times']['start_time'],
            $item['proposed']['times']['end_time'],
            $movingIds,
            $conflictCache,
        ) === [] ? null : 'conflict';
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function markNeedsReview(array &$item, string $reason): void
    {
        $item['status'] = 'needs_review';
        $item['reason'] = $reason;
        $item['message'] = $this->reasonMessage($reason);
    }

    private function planFingerprint(array $plan): array
    {
        $fingerprint = array_map(fn (array $item): array => [
            'booking_id' => (int) $item['booking_id'],
            'resource_id' => (int) $item['resource']['resource_id'],
            'original_dates' => $item['original']['dates'],
            'original_times' => $item['original']['times'],
            'status' => $item['status'],
            'reason' => $item['reason'],
            'conflicts' => $item['conflicts'],
        ], $plan['items']);
        usort($fingerprint, fn (array $left, array $right): int => $left['booking_id'] <=> $right['booking_id']);

        return $fingerprint;
    }

    private function refreshSummary(array &$plan): void
    {
        $ready = collect($plan['items'])
            ->whereIn('status', ['ready', 'resolved'])
            ->count();
        $plan['summary'] = [
            'total' => count($plan['items']),
            'ready' => $ready,
            'needs_review' => count($plan['items']) - $ready,
        ];
    }

    private function withApplyStatus(
        array $plan,
        bool $applied,
        ?string $message,
        ?string $batchId = null,
    ): array {
        $this->refreshSummary($plan);
        $plan['applied'] = $applied;
        if ($message !== null) {
            $plan['message'] = $message;
        }
        if ($batchId !== null) {
            $plan['batch_id'] = $batchId;
        }

        return $plan;
    }

    /**
     * @return array<int, array{resource_id: int, date: string}>
     */
    private function normalizeResolutions(mixed $resolutions): array
    {
        if (! is_array($resolutions)) {
            throw ValidationException::withMessages([
                'resolutions' => 'Resolutions must be an array.',
            ]);
        }

        $normalized = [];
        foreach ($resolutions as $index => $resolution) {
            if (! is_array($resolution)) {
                throw ValidationException::withMessages([
                    "resolutions.{$index}" => 'Each resolution must be an object.',
                ]);
            }

            $bookingId = $this->positiveInteger($resolution['booking_id'] ?? null, "resolutions.{$index}.booking_id");
            $resourceId = $this->positiveInteger($resolution['resource_id'] ?? null, "resolutions.{$index}.resource_id");
            $date = $resolution['date'] ?? null;
            if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                throw ValidationException::withMessages([
                    "resolutions.{$index}.date" => 'The date must use YYYY-MM-DD format.',
                ]);
            }

            [$year, $month, $day] = array_map('intval', explode('-', $date));
            if (! checkdate($month, $day, $year)) {
                throw ValidationException::withMessages([
                    "resolutions.{$index}.date" => 'The date must be a valid calendar date.',
                ]);
            }

            if (isset($normalized[$bookingId])) {
                throw ValidationException::withMessages([
                    "resolutions.{$index}.booking_id" => 'A reservation can only have one resolution.',
                ]);
            }

            $normalized[$bookingId] = [
                'resource_id' => $resourceId,
                'date' => $date,
            ];
        }

        return $normalized;
    }

    private function positiveInteger(mixed $value, string $field): int
    {
        if (
            (! is_int($value) && (! is_string($value) || ! ctype_digit($value))) ||
            (int) $value < 1
        ) {
            throw ValidationException::withMessages([
                $field => 'The field must be a positive integer.',
            ]);
        }

        return (int) $value;
    }

    /**
     * @param  EloquentCollection<int, BookingRequest>  $bookings
     * @return array<int, string>
     */
    private function templateNamesFor(EloquentCollection $bookings): array
    {
        $templateIds = $bookings->pluck('special_event_template_id')->filter()->unique()->values();

        if ($templateIds->isEmpty()) {
            return [];
        }

        return SpecialEventTemplate::withTrashed()
            ->whereIn('id', $templateIds)
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{
     *     source_start: Carbon,
     *     source_end: Carbon,
     *     target_start: Carbon,
     *     target_end: Carbon,
     *     template_ids: array<int>,
     *     dates: array<string>
     * }
     */
    private function validatePreviewInput(array $input): array
    {
        $sourceYear = $this->monthInteger($input['source_year'] ?? null, 'source_year');
        $sourceMonthNumber = $this->monthInteger($input['source_month'] ?? null, 'source_month');
        $targetYear = $this->monthInteger($input['target_year'] ?? null, 'target_year');
        $targetMonthNumber = $this->monthInteger($input['target_month'] ?? null, 'target_month');

        if (
            ! checkdate($sourceMonthNumber, 1, $sourceYear) ||
            ! checkdate($targetMonthNumber, 1, $targetYear)
        ) {
            throw ValidationException::withMessages([
                'month' => 'The source and target must be valid calendar months.',
            ]);
        }

        $sourceStart = Carbon::createFromDate($sourceYear, $sourceMonthNumber, 1, self::TIMEZONE)->startOfMonth();
        $targetStart = Carbon::createFromDate($targetYear, $targetMonthNumber, 1, self::TIMEZONE)->startOfMonth();

        if ($sourceStart->equalTo($targetStart)) {
            throw ValidationException::withMessages([
                'target_month' => 'The target month must differ from the source month.',
            ]);
        }

        $now = Carbon::now(self::TIMEZONE);
        if ($targetStart->lt($now->copy()->startOfMonth())) {
            throw ValidationException::withMessages([
                'target_month' => 'The target month cannot be in the past.',
            ]);
        }

        $templateIds = $this->integerArray($input['template_ids'] ?? [], 'template_ids');
        $dates = $this->dateArray($input['dates'] ?? [], $sourceStart, 'dates');
        $sourceEnd = $sourceStart->copy()->endOfMonth();
        $targetEnd = $targetStart->copy()->endOfMonth();

        return [
            'source_start' => $sourceStart,
            'source_end' => $sourceEnd,
            'target_start' => $targetStart,
            'target_end' => $targetEnd,
            'template_ids' => $templateIds,
            'dates' => $dates,
        ];
    }

    private function monthInteger(mixed $value, string $field): int
    {
        if (! is_int($value) && (! is_string($value) || ! ctype_digit($value))) {
            throw ValidationException::withMessages([
                $field => 'The field must be an integer.',
            ]);
        }

        $integer = (int) $value;
        if ($integer < 1 || $integer > 9999) {
            throw ValidationException::withMessages([
                $field => 'The field must be a valid calendar value.',
            ]);
        }

        return $integer;
    }

    /**
     * @return array<int>
     */
    private function integerArray(mixed $values, string $field): array
    {
        if (! is_array($values)) {
            throw ValidationException::withMessages([
                $field => 'The field must be an array.',
            ]);
        }

        foreach ($values as $value) {
            if ((! is_int($value) && (! is_string($value) || ! ctype_digit($value))) || (int) $value < 1) {
                throw ValidationException::withMessages([
                    $field => 'Every selected template must be a positive integer.',
                ]);
            }
        }

        return array_values(array_unique(array_map('intval', $values)));
    }

    /**
     * @param  array<string>  $dates
     * @return array<string>
     */
    private function dateArray(mixed $dates, Carbon $sourceStart, string $field): array
    {
        if (! is_array($dates)) {
            throw ValidationException::withMessages([
                $field => 'The field must be an array.',
            ]);
        }

        $sourceEnd = $sourceStart->copy()->endOfMonth();
        $validated = [];
        foreach ($dates as $date) {
            if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                throw ValidationException::withMessages([
                    $field => 'Every selected date must use YYYY-MM-DD format.',
                ]);
            }

            [$year, $month, $day] = array_map('intval', explode('-', $date));

            if (
                ! checkdate($month, $day, $year) ||
                $date < $sourceStart->toDateString() ||
                $date > $sourceEnd->toDateString()
            ) {
                throw ValidationException::withMessages([
                    $field => 'Every selected date must be inside the source month.',
                ]);
            }

            $validated[] = $date;
        }

        return array_values(array_unique($validated));
    }

    private function hasNotOccurred(BookingRequest $booking, Carbon $now): bool
    {
        $endDate = Carbon::parse($booking->end_date)->toDateString();
        $endTime = $booking->end_time ?: '23:59:59';

        return Carbon::parse($endDate.' '.$endTime, self::TIMEZONE)->gt($now);
    }

    /**
     * @param  Collection<int, \App\Models\Resource>  $resourceRows
     * @param  array<int, bool>  $occupiedDefaultSlots
     * @param  array<int>  $movingIds
     * @param  array<string, array<int, BookingRequest>>  $conflictCache
     * @return array<int, array<string, mixed>>
     */
    private function bookingOverrideTargetStart(
        string $targetMonth,
        string $sourceMonth,
        bool $wasRequested,
    ): Carbon {
        if (! preg_match('/^\d{4}-\d{2}$/', $targetMonth)) {
            throw ValidationException::withMessages([
                'special_event_relocation_month' => ['Choose a valid relocation month.'],
            ]);
        }

        [$year, $month] = array_map('intval', explode('-', $targetMonth));
        if (! checkdate($month, 1, $year)) {
            throw ValidationException::withMessages([
                'special_event_relocation_month' => ['Choose a valid relocation month.'],
            ]);
        }

        $targetStart = Carbon::createFromFormat('!Y-m', $targetMonth, self::TIMEZONE);
        if (! $wasRequested) {
            return $targetStart;
        }

        if ($targetStart->lt(Carbon::now(self::TIMEZONE)->startOfMonth())) {
            throw ValidationException::withMessages([
                'special_event_relocation_month' => ['The relocation month cannot be in the past.'],
            ]);
        }

        return $targetStart;
    }

    /**
     * @param  array<int>  $resourceIds
     * @param  Collection<int, \App\Models\Resource>  $resourcesById
     * @return array<string, mixed>
     */
    private function bookingOverrideCandidateData(
        array $resourceIds,
        Collection $resourcesById,
        string $startDate,
        string $endDate,
        ?string $startTime,
        ?string $endTime,
        string $group,
        string $groupLabel,
        bool $dateAdjusted,
        int $daysMoved,
        string $relocationMonth,
    ): array {
        $resources = collect($resourceIds)
            ->map(fn (int $resourceId): ?Resource => $resourcesById->get($resourceId))
            ->filter()
            ->map(fn (Resource $resource): array => [
                'resource_id' => (int) $resource->resource_id,
                'name' => $resource->name,
                'type' => $resource->type,
                'resource_type' => $resource->resource_type,
            ])
            ->values()
            ->all();

        return [
            'resource_ids' => $resourceIds,
            'resources' => $resources,
            'resource_name' => implode(', ', array_column($resources, 'name')),
            'date' => $startDate,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'group' => $group,
            'group_label' => $groupLabel,
            'date_adjusted' => $dateAdjusted,
            'days_moved' => $daysMoved,
            'relocation_month' => $relocationMonth,
        ];
    }

    private function daysMoved(Carbon $originalStart, Carbon $candidateStart): int
    {
        $days = abs((int) $originalStart->diffInDays($candidateStart));

        return $candidateStart->lt($originalStart) ? -$days : $days;
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array{resource_ids: array<int>, start_date: string, end_date: string, start_time: ?string, end_time: ?string}  $newBookingSlot
     * @param  array<int>  $movingBookingIds
     * @param  Collection<int, \App\Models\Resource>  $resourcesById
     * @param  Collection<int, \App\Models\Resource>  $newBookingResources
     */
    private function bookingOverrideCandidateIsFree(
        array $candidate,
        array $newBookingSlot,
        array $movingBookingIds,
        Collection $resourcesById,
        Collection $newBookingResources,
    ): bool {
        if ($candidate['start_date'] < Carbon::now(self::TIMEZONE)->toDateString()) {
            return false;
        }

        if (
            $candidate['start_time'] !== null
            && $candidate['end_time'] !== null
            && Carbon::parse('2000-01-01 '.$candidate['start_time'])
                ->greaterThanOrEqualTo(Carbon::parse('2000-01-01 '.$candidate['end_time']))
        ) {
            return false;
        }

        [$candidateStart, $candidateEnd] = $this->bookingOverrideRange($candidate);
        [$newBookingStart, $newBookingEnd] = $this->bookingOverrideRange($newBookingSlot);
        if ($candidateStart->lte(Carbon::now(self::TIMEZONE))) {
            return false;
        }

        $sharesResource = array_intersect(
            array_map('intval', $candidate['resource_ids']),
            array_map('intval', $newBookingSlot['resource_ids']),
        ) !== [];
        if (
            $sharesResource
            && $candidate['start_date'] <= $newBookingSlot['end_date']
            && $candidate['end_date'] >= $newBookingSlot['start_date']
        ) {
            return false;
        }

        foreach ($candidate['resource_ids'] as $resourceId) {
            $resource = $resourcesById->get((int) $resourceId);
            if (! $resource || $resource->trashed() || $resource->status !== 'available') {
                return false;
            }

            if ($this->availability->blockedPeriodRestriction(
                $resource,
                $candidate['start_date'],
                $candidate['end_date'],
            ) !== null) {
                return false;
            }

            $conflicts = $this->availability->findConfirmedConflicts(
                (int) $resourceId,
                $candidate['start_date'],
                $candidate['end_date'],
                $candidate['start_time'],
                $candidate['end_time'],
                bufferMinutes: (int) ($resource->buffer_minutes ?? 30),
            )->reject(fn (BookingRequest $conflict): bool => in_array(
                (int) $conflict->booking_id,
                $movingBookingIds,
                true,
            ));

            if ($conflicts->isNotEmpty()) {
                return false;
            }

            if (! in_array((int) $resourceId, array_map('intval', $newBookingSlot['resource_ids']), true)) {
                continue;
            }

            $newBookingResource = $newBookingResources->get((int) $resourceId);
            $bufferMinutes = max(
                (int) ($resource->buffer_minutes ?? 30),
                (int) ($newBookingResource?->buffer_minutes ?? 30),
            );
            if (
                $candidateStart->copy()->subMinutes($bufferMinutes)->lt($newBookingEnd)
                && $candidateEnd->copy()->addMinutes($bufferMinutes)->gt($newBookingStart)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array{start_date: string, end_date: string, start_time: ?string, end_time: ?string}  $slot
     * @return array{0: Carbon, 1: Carbon}
     */
    private function bookingOverrideRange(array $slot): array
    {
        if ($slot['start_time'] === null || $slot['end_time'] === null) {
            return [
                Carbon::parse($slot['start_date'], self::TIMEZONE)->startOfDay(),
                Carbon::parse($slot['end_date'], self::TIMEZONE)->endOfDay(),
            ];
        }

        return [
            Carbon::parse($slot['start_date'].' '.$slot['start_time'], self::TIMEZONE),
            Carbon::parse($slot['end_date'].' '.$slot['end_time'], self::TIMEZONE),
        ];
    }

    private function suggestionsFor(
        ?Resource $originalResource,
        int $originalResourceId,
        string $proposedDate,
        ?string $startTime,
        ?string $endTime,
        Carbon $targetStart,
        Carbon $targetEnd,
        string $today,
        Collection $resourceRows,
        Collection $blockedPeriods,
        array $occupiedDefaultSlots,
        array $movingIds,
        array &$conflictCache,
    ): array {
        $suggestions = [];
        if (! $originalResource) {
            return $suggestions;
        }

        $sameTypeResources = $resourceRows
            ->filter(fn (Resource $resource): bool => (int) $resource->resource_id !== $originalResourceId
                && $resource->type === $originalResource->type
                && $resource->resource_type === $originalResource->resource_type
                && $resource->status === 'available')
            ->sortBy('resource_id');

        foreach ($sameTypeResources as $resource) {
            if ($this->suggestionLimitReached($suggestions)) {
                break;
            }

            if (! $this->suggestionSlotIsFree(
                $resource,
                $proposedDate,
                $startTime,
                $endTime,
                $today,
                $blockedPeriods,
                $occupiedDefaultSlots,
                $movingIds,
                $conflictCache,
            )) {
                continue;
            }

            $suggestions[] = $this->suggestionData($resource, $proposedDate, $startTime, $endTime);
        }

        foreach ($this->nearestDates($proposedDate, $targetStart, $targetEnd) as $date) {
            if ($this->suggestionLimitReached($suggestions)) {
                break;
            }

            if (! $this->suggestionSlotIsFree(
                $originalResource,
                $date,
                $startTime,
                $endTime,
                $today,
                $blockedPeriods,
                $occupiedDefaultSlots,
                $movingIds,
                $conflictCache,
            )) {
                continue;
            }

            $suggestions[] = $this->suggestionData($originalResource, $date, $startTime, $endTime);
        }

        return $suggestions;
    }

    /**
     * @param  Collection<int, Collection<int, ResourceBlockedPeriod>>  $blockedPeriods
     * @param  array<int, bool>  $occupiedDefaultSlots
     * @param  array<int>  $movingIds
     * @param  array<string, array<int, BookingRequest>>  $conflictCache
     */
    private function suggestionSlotIsFree(
        Resource $resource,
        string $date,
        ?string $startTime,
        ?string $endTime,
        string $today,
        Collection $blockedPeriods,
        array $occupiedDefaultSlots,
        array $movingIds,
        array &$conflictCache,
    ): bool {
        if (
            $date < $today ||
            $resource->status !== 'available' ||
            $resource->trashed() ||
            isset($occupiedDefaultSlots[$this->slotKey((int) $resource->resource_id, $date)]) ||
            $this->isBlocked($blockedPeriods, (int) $resource->resource_id, $date)
        ) {
            return false;
        }

        return $this->externalConflicts(
            (int) $resource->resource_id,
            $date,
            $startTime,
            $endTime,
            $movingIds,
            $conflictCache,
        ) === [];
    }

    /**
     * @param  array<int>  $movingIds
     * @param  array<string, array<int, BookingRequest>>  $cache
     * @return array<int, BookingRequest>
     */
    private function externalConflicts(
        int $resourceId,
        string $date,
        ?string $startTime,
        ?string $endTime,
        array $movingIds,
        array &$cache,
    ): array {
        $key = implode('|', [$resourceId, $date, $startTime ?? '', $endTime ?? '']);
        if (! array_key_exists($key, $cache)) {
            $movingIdSet = array_fill_keys($movingIds, true);
            $cache[$key] = $this->availability->findConfirmedConflicts(
                $resourceId,
                $date,
                $date,
                $startTime,
                $endTime,
            )->reject(fn (BookingRequest $booking): bool => isset($movingIdSet[(int) $booking->booking_id]))
                ->values()
                ->all();
        }

        return $cache[$key];
    }

    /**
     * @param  Collection<int, Collection<int, ResourceBlockedPeriod>>  $blockedPeriods
     * @param  array<int, BookingRequest>  $conflicts
     */
    private function defaultReason(
        ?Resource $resource,
        int $resourceId,
        string $date,
        string $today,
        Collection $blockedPeriods,
        array $conflicts,
        bool $collision,
    ): ?string {
        if ($date < $today) {
            return 'past_date';
        }

        if (! $resource || $resource->status !== 'available' || $resource->trashed()) {
            return 'resource_unavailable';
        }

        if ($this->isBlocked($blockedPeriods, $resourceId, $date)) {
            return 'blocked_date';
        }

        if ($conflicts !== []) {
            return 'conflict';
        }

        return $collision ? 'collision' : null;
    }

    /**
     * @param  Collection<int, Collection<int, ResourceBlockedPeriod>>  $blockedPeriods
     */
    private function isBlocked(Collection $blockedPeriods, int $resourceId, string $date): bool
    {
        return $blockedPeriods->get($resourceId, collect())->contains(
            fn (ResourceBlockedPeriod $period): bool => Carbon::parse($period->start_date)->toDateString() <= $date
                && Carbon::parse($period->end_date)->toDateString() >= $date,
        );
    }

    /**
     * @param  array<int, BookingRequest>  $conflicts
     * @return array<int, array<string, mixed>>
     */
    private function conflictDetails(array $conflicts): array
    {
        return array_map(fn (BookingRequest $booking): array => [
            'booking_id' => (int) $booking->booking_id,
            'name' => $booking->full_name,
            'purpose' => $booking->purpose,
            'priority_tier' => (int) ($booking->priority_tier ?? 4),
        ], $conflicts);
    }

    private function resourceData(?Resource $resource, int $resourceId): array
    {
        return [
            'resource_id' => $resourceId,
            'name' => $resource?->name ?? 'Unknown resource',
            'type' => $resource?->type,
            'resource_type' => $resource?->resource_type,
        ];
    }

    private function eventName(BookingRequest $booking, array $templateNames): string
    {
        $templateId = (int) $booking->special_event_template_id;

        return ($templateId !== 0 ? ($templateNames[$templateId] ?? null) : null)
            ?: $booking->full_name
            ?: 'Special event';
    }

    private function suggestionData(
        Resource $resource,
        string $date,
        ?string $startTime,
        ?string $endTime,
    ): array {
        return [
            'resource_id' => (int) $resource->resource_id,
            'resource' => $this->resourceData($resource, (int) $resource->resource_id),
            'date' => $date,
            'start_time' => $startTime,
            'end_time' => $endTime,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function nearestDates(string $date, Carbon $targetStart, Carbon $targetEnd): array
    {
        $center = Carbon::parse($date, self::TIMEZONE);
        $candidates = [];

        $maxDistance = (int) $targetStart->diffInDays($targetEnd);
        for ($distance = 1; $distance <= $maxDistance; $distance++) {
            foreach ([-$distance, $distance] as $offset) {
                $candidate = $center->copy()->addDays($offset);
                if ($candidate->gte($targetStart) && $candidate->lte($targetEnd)) {
                    $candidates[] = $candidate->toDateString();
                }
            }
        }

        return $candidates;
    }

    private function suggestionLimitReached(array $suggestions): bool
    {
        return count($suggestions) >= 5;
    }

    private function slotKey(int $resourceId, string $date): string
    {
        return $resourceId.'|'.$date;
    }

    private function reasonMessage(?string $reason): ?string
    {
        return match ($reason) {
            'conflict' => 'The proposed time overlaps a confirmed booking.',
            'blocked_date' => 'The resource is blocked on the proposed date.',
            'resource_unavailable' => 'The resource is not available.',
            'past_date' => 'The proposed date has already passed.',
            'collision' => 'Another reservation in this move uses the proposed slot.',
            default => null,
        };
    }
}
