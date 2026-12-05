<?php

namespace App\Services;

use App\Mail\BookingPriorityEventUpdate;
use App\Models\BookingRequest;
use App\Models\Notification;
use App\Models\PriorityCategory;
use App\Models\Resource;
use App\Models\SpecialEventTemplate;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PDOException;
use Throwable;

class PriorityEventApplier
{
    public function __construct(
        private readonly PriorityEventPlanner $planner,
        private readonly ActivityLogger $activityLogger,
        private readonly BrevoSmsSender $smsSender,
        private readonly BookingAvailabilityService $availability,
        private readonly BookingPriorityService $bookingPriorityService,
        private readonly SpecialEventReservationSeeder $reservationSeeder,
    ) {}

    /**
     * Apply the current priority-event plan atomically.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function apply(array $input, User $actor): array
    {
        $decisionPlan = $this->planner->preview($input);
        $specialEventDecisions = $this->specialEventDecisions($decisionPlan, $input);
        $keptResourceIds = $this->keptResourceIds($decisionPlan, $specialEventDecisions);
        $relocatableSpecialEventIds = $this->decisionBookingIds($specialEventDecisions, 'relocate');
        $cancelledSpecialEventIds = $this->decisionBookingIds($specialEventDecisions, 'cancel');
        $effectiveInput = $input;
        $effectiveInput['resource_ids'] = array_values(array_diff(
            array_map('intval', $input['resource_ids']),
            $keptResourceIds,
        ));
        $initialPlan = $this->planner->preview(
            $effectiveInput,
            $relocatableSpecialEventIds,
            $cancelledSpecialEventIds,
        );
        $initialPlan['priority_event']['rejected_resource_ids'] = $keptResourceIds;

        if ($effectiveInput['resource_ids'] === []) {
            return $this->notApplied(
                $initialPlan,
                'The priority event was rejected for all selected resources because a one-time special event was kept.',
            );
        }

        if (! $initialPlan['can_apply']) {
            return $this->notApplied($initialPlan, 'The priority event has a resource conflict that cannot be relocated.');
        }

        $resourceIds = $this->resourceIdsToLock($decisionPlan, $initialPlan);
        $bookingIds = array_values(array_unique([
            ...array_column($decisionPlan['items'], 'booking_id'),
            ...array_column($initialPlan['items'], 'booking_id'),
        ]));
        sort($bookingIds);

        $result = DB::transaction(function () use (
            $actor,
            $bookingIds,
            $decisionPlan,
            $specialEventDecisions,
            $keptResourceIds,
            $relocatableSpecialEventIds,
            $cancelledSpecialEventIds,
            $initialPlan,
            $effectiveInput,
            $input,
            $resourceIds,
        ): array {
            Resource::withTrashed()
                ->whereIn('resource_id', $resourceIds)
                ->orderBy('resource_id')
                ->lockForUpdate()
                ->get(['resource_id']);

            $lockedBookings = BookingRequest::query()
                ->whereIn('booking_id', $bookingIds)
                ->with('vehicles')
                ->orderBy('booking_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('booking_id');

            $freshDecisionPlan = $this->planner->preview($input);
            $freshPlan = $this->planner->preview(
                $effectiveInput,
                $relocatableSpecialEventIds,
                $cancelledSpecialEventIds,
            );
            $freshPlan['priority_event']['rejected_resource_ids'] = $keptResourceIds;
            if (
                $lockedBookings->count() !== count($bookingIds)
                || $this->planFingerprint($decisionPlan) !== $this->planFingerprint($freshDecisionPlan)
                || $this->planFingerprint($initialPlan) !== $this->planFingerprint($freshPlan)
            ) {
                return $this->notApplied(
                    $freshDecisionPlan,
                    'Availability changed while the plan was being prepared. Review the refreshed plan before applying.',
                );
            }

            if (! $freshPlan['can_apply']) {
                return $this->notApplied($freshPlan, 'The priority event has a resource conflict that cannot be relocated.');
            }

            $unavailableSpecialEventIds = collect($freshPlan['items'])
                ->whereIn('booking_id', $relocatableSpecialEventIds)
                ->where('status', 'unplaced')
                ->pluck('booking_id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all();
            if ($unavailableSpecialEventIds !== []) {
                return $this->notApplied(
                    $freshPlan,
                    'A one-time special event selected for relocation no longer has an available placement. Review the refreshed plan and choose keep or cancel instead.',
                );
            }

            $placements = $this->resolvePlacements($freshPlan, $input);
            if ($placements === null) {
                return $this->notApplied(
                    $freshPlan,
                    'One or more selected suggestions are no longer available. Review the refreshed plan before applying.',
                );
            }

            if ($this->placementsConflict($placements)) {
                return $this->notApplied($freshPlan, 'The selected relocations overlap. Choose a different set of suggestions.');
            }

            $batchId = (string) Str::uuid();
            DB::table('priority_event_batches')->insert([
                'batch_id' => $batchId,
                'created_by' => $actor->user_id,
                'reason' => $input['reason'],
                'mode' => $input['mode'],
                'resource_ids' => json_encode($freshPlan['priority_event']['resource_ids'], JSON_THROW_ON_ERROR),
                'start_date' => $input['start_date'],
                'end_date' => $input['end_date'],
                'start_time' => $input['start_time'],
                'end_time' => $input['end_time'],
                'status' => 'applied',
                'moves' => json_encode([], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $moveRecords = [];
            $reservationRecords = [];
            $emailNotifications = [];
            $smsNotifications = [];
            foreach ($specialEventDecisions as $bookingId => $decision) {
                /** @var BookingRequest|null $booking */
                $booking = $lockedBookings->get($bookingId);
                if ($booking === null) {
                    continue;
                }

                if ($decision['action'] === 'cancel') {
                    $before = $this->bookingSnapshot($booking);
                    $message = sprintf(
                        'Your one-time special event booking #%d was cancelled to accommodate the priority event: %s.',
                        $booking->booking_id,
                        $input['reason'],
                    );
                    $booking->update([
                        'status' => 'cancelled',
                        'cancellation_reason' => $message,
                        'priority_decision' => 'priority_event_cancelled',
                    ]);
                    $this->notifyRequester($booking, 'SPECIAL_EVENT_CANCELLED', 'Special event cancelled', $message);
                    $emailNotifications[] = [
                        'booking_id' => (int) $booking->booking_id,
                        'message' => $message,
                        'unplaced' => false,
                    ];
                    $moveRecords[] = [
                        'booking_id' => (int) $booking->booking_id,
                        'status' => 'special_event_cancelled',
                        'before' => $before,
                        'after' => $this->bookingSnapshot($booking->fresh('vehicles')),
                    ];

                    continue;
                }

                if ($decision['action'] === 'keep') {
                    $snapshot = $this->bookingSnapshot($booking);
                    $moveRecords[] = [
                        'type' => 'special_event_decision',
                        'decision' => 'keep',
                        'booking_id' => (int) $booking->booking_id,
                        'resource_ids' => $this->bookingResourceIds($booking),
                        'status' => 'kept',
                        'before' => $snapshot,
                        'after' => $snapshot,
                    ];
                }
            }

            foreach ($freshPlan['items'] as $item) {
                /** @var BookingRequest $booking */
                $booking = $lockedBookings->get($item['booking_id']);
                $before = $this->bookingSnapshot($booking);
                $placement = $placements[$booking->booking_id] ?? null;

                if ($placement === null) {
                    $booking->update([
                        'status' => 'unplaced',
                        'priority_decision' => 'priority_event_unplaced',
                    ]);
                    $message = sprintf(
                        'Your booking #%d could not be relocated and is now unplaced because of the priority event: %s.',
                        $booking->booking_id,
                        $input['reason'],
                    );
                    $this->notifyRequester($booking, 'BOOKING_UNPLACED', 'Booking could not be relocated', $message);
                    $this->notifyAdminsOfUnplacedBooking($booking, $input['reason']);
                    $emailNotifications[] = [
                        'booking_id' => (int) $booking->booking_id,
                        'message' => $message,
                        'unplaced' => true,
                    ];
                    $moveRecords[] = [
                        'booking_id' => (int) $booking->booking_id,
                        'status' => 'unplaced',
                        'before' => $before,
                        'after' => $this->bookingSnapshot($booking->fresh('vehicles')),
                    ];

                    continue;
                }

                $this->applyPlacement($booking, $placement);
                $booking->refresh()->load(['resource', 'vehicles', 'user']);
                $resourceNames = $booking->vehicles->pluck('name')->all();
                if ($resourceNames === []) {
                    $resourceNames = [$booking->resource?->name ?? 'Unknown Resource'];
                }
                $message = sprintf(
                    'Your booking for %s was moved to %s because of the priority event: %s.',
                    implode(', ', $resourceNames),
                    $this->scheduleLabel($booking),
                    $input['reason'],
                );
                $this->notifyRequester($booking, 'BOOKING_RELOCATED', 'Booking schedule updated', $message);
                $emailNotifications[] = [
                    'booking_id' => (int) $booking->booking_id,
                    'message' => $message,
                    'unplaced' => false,
                ];
                $smsNotifications[] = [
                    'booking_id' => (int) $booking->booking_id,
                    'message' => $message,
                ];
                $moveRecords[] = [
                    'booking_id' => (int) $booking->booking_id,
                    'status' => 'moved',
                    'before' => $before,
                    'after' => $this->bookingSnapshot($booking),
                ];
            }

            foreach ($freshPlan['priority_event']['resource_ids'] as $resourceId) {
                $reservation = BookingRequest::create([
                    'user_id' => $actor->user_id,
                    'resource_id' => $resourceId,
                    'full_name' => 'Priority Event',
                    'purpose' => $input['reason'],
                    'activity_title' => $input['reason'],
                    'start_date' => $input['start_date'],
                    'end_date' => $input['end_date'],
                    'start_time' => $input['start_time'],
                    'end_time' => $input['end_time'],
                    'status' => 'confirmed',
                    'is_special_event' => true,
                    'priority_decision' => 'priority_event_reserved',
                    'priority_event_batch_id' => $batchId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $reservationRecords[] = [
                    'booking_id' => (int) $reservation->booking_id,
                    'resource_id' => (int) $resourceId,
                ];
            }

            foreach ($reservationRecords as $reservation) {
                $moveRecords[] = [
                    'type' => 'priority_event_reservation',
                    ...$reservation,
                ];
            }

            DB::table('priority_event_batches')
                ->where('batch_id', $batchId)
                ->update([
                    'moves' => json_encode($moveRecords, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);

            $this->activityLogger->record(
                $actor,
                'priority_event.applied',
                sprintf(
                    'Applied priority event batch %s for "%s" (%d bookings relocated, %d unplaced).',
                    $batchId,
                    $input['reason'],
                    count(array_filter($moveRecords, fn (array $move): bool => ($move['status'] ?? null) === 'moved')),
                    count(array_filter($moveRecords, fn (array $move): bool => ($move['status'] ?? null) === 'unplaced')),
                ),
                'priority_event_batch',
                $batchId,
                [
                    'batch_id' => $batchId,
                    'reason' => $input['reason'],
                    'mode' => $input['mode'],
                    'resource_ids' => $freshPlan['priority_event']['resource_ids'],
                    'moves' => $moveRecords,
                ],
            );

            return [
                'applied' => true,
                'batch_id' => $batchId,
                'mode' => $input['mode'],
                'reason' => $input['reason'],
                'priority_event' => $freshPlan['priority_event'],
                'summary' => [
                    'affected' => $decisionPlan['summary']['affected'],
                    'relocated' => count(array_filter($moveRecords, fn (array $move): bool => ($move['status'] ?? null) === 'moved')),
                    'unplaced' => count(array_filter($moveRecords, fn (array $move): bool => ($move['status'] ?? null) === 'unplaced')),
                    'cancelled_special_events' => count(array_filter($moveRecords, fn (array $move): bool => ($move['status'] ?? null) === 'special_event_cancelled')),
                    'kept_special_events' => count(array_filter($moveRecords, fn (array $move): bool => ($move['status'] ?? null) === 'kept')),
                    'reservations' => count($reservationRecords),
                ],
                'moves' => $moveRecords,
                '_email_notifications' => $emailNotifications,
                '_sms_notifications' => $smsNotifications,
            ];
        });

        $emailNotifications = $result['_email_notifications'] ?? [];
        $smsNotifications = $result['_sms_notifications'] ?? [];
        unset($result['_email_notifications']);
        unset($result['_sms_notifications']);
        $this->sendEmails($emailNotifications);
        $this->sendSms($smsNotifications);

        return $result;
    }

    /**
     * Move conflicting special events and create the super-admin's booking atomically.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function applyBookingOverride(User $actor, array $input, array $resourceIds, string $requestId): array
    {
        $diagnostics = [
            'step' => 'validate_override_reason',
            'booking_id' => null,
            'booking_ids' => [],
            'batch_id' => null,
        ];

        try {
            return $this->applyBookingOverrideWithDiagnostics(
                $actor,
                $input,
                $resourceIds,
                $diagnostics,
            );
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $rootException = $this->rootException($exception);

            Log::error('Special-event booking override failed.', [
                'request_id' => $requestId,
                'exception_class' => $exception::class,
                'root_exception_class' => $rootException::class,
                'exception_message' => $rootException->getMessage(),
                'sqlstate' => $this->sqlState($exception),
                'booking_id' => $diagnostics['booking_id'],
                'booking_ids' => $diagnostics['booking_ids'],
                'batch_id' => $diagnostics['batch_id'],
                'step' => $diagnostics['step'],
            ]);

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<int>  $resourceIds
     * @param  array{step: string, booking_id: int|null, booking_ids: array<int, int>, batch_id: string|null}  $diagnostics
     * @return array<string, mixed>
     */
    private function applyBookingOverrideWithDiagnostics(
        User $actor,
        array $input,
        array $resourceIds,
        array &$diagnostics,
    ): array {
        $diagnostics['step'] = 'validate_override_reason';
        $reason = trim((string) ($input['special_event_override_reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessages([
                'special_event_override_reason' => ['A short reason is required when booking over a special event.'],
            ]);
        }

        $resourceIds = array_values(array_map('intval', $resourceIds));
        $newBookingSlot = [
            'resource_ids' => $resourceIds,
            'start_date' => $input['start_date'],
            'end_date' => $input['end_date'],
            'start_time' => $input['start_time'] ?? null,
            'end_time' => $input['end_time'] ?? null,
        ];
        $requestedChoices = $input['special_event_relocations'] ?? [];
        $diagnostics['step'] = 'load_conflicting_bookings';
        $initialBookings = $this->confirmedBookingConflicts($newBookingSlot);
        $initialBookingIds = $this->bookingIds($initialBookings);
        $diagnostics['booking_ids'] = $initialBookingIds;
        $diagnostics['booking_id'] = $initialBookingIds[0] ?? null;
        $choiceIds = collect($requestedChoices)
            ->pluck('booking_id')
            ->map(fn ($id): int => (int) $id)
            ->sort()
            ->values()
            ->all();

        if (
            ! $this->areMovableSpecialEvents($initialBookings)
            || $initialBookingIds !== $choiceIds
        ) {
            return $this->bookingOverrideNotApplied(
                'The affected reservations changed. Review the refreshed special-event suggestions before confirming.',
            );
        }

        $originalResourceIdsByBooking = [];
        $resourceIdsToLock = $resourceIds;
        foreach ($initialBookings as $booking) {
            $originalResourceIdsByBooking[(int) $booking->booking_id] = $this->bookingResourceIds($booking);
            $resourceIdsToLock = [
                ...$resourceIdsToLock,
                ...$originalResourceIdsByBooking[(int) $booking->booking_id],
            ];
        }
        foreach ($requestedChoices as $choice) {
            $resourceIdsToLock = [
                ...$resourceIdsToLock,
                ...array_map('intval', $choice['resource_ids']),
            ];
        }
        $templateIds = collect($initialBookings)
            ->pluck('special_event_template_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        $initialTemplates = SpecialEventTemplate::query()->whereIn('id', $templateIds)->get();
        foreach ($initialTemplates as $template) {
            $resourceIdsToLock = [
                ...$resourceIdsToLock,
                ...array_map('intval', $template->resource_ids ?? []),
            ];
        }
        $resourceIdsToLock = array_values(array_unique(array_map('intval', $resourceIdsToLock)));
        sort($resourceIdsToLock);
        $batchId = (string) Str::uuid();
        $diagnostics['batch_id'] = $batchId;
        $diagnostics['step'] = 'begin_relocation_transaction';

        $result = DB::transaction(function () use (
            $actor,
            $input,
            $reason,
            $resourceIds,
            $resourceIdsToLock,
            $newBookingSlot,
            $initialBookingIds,
            $originalResourceIdsByBooking,
            $requestedChoices,
            $templateIds,
            $initialTemplates,
            $batchId,
            &$diagnostics,
        ): array {
            $diagnostics['step'] = 'lock_resources';
            $lockedResources = Resource::withTrashed()
                ->whereIn('resource_id', $resourceIdsToLock)
                ->orderBy('resource_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('resource_id');

            if ($lockedResources->count() !== count($resourceIdsToLock)) {
                return $this->bookingOverrideNotApplied(
                    'A resource is no longer available. Review the refreshed special-event suggestions before confirming.',
                );
            }

            $diagnostics['step'] = 'lock_confirmed_bookings';
            $lockedBookings = BookingRequest::query()
                ->whereIn('booking_id', $initialBookingIds)
                ->with('vehicles')
                ->orderBy('booking_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('booking_id');
            $freshConflicts = $this->confirmedBookingConflicts($newBookingSlot);
            $freshBookingIds = $this->bookingIds($freshConflicts);
            $diagnostics['booking_ids'] = $freshBookingIds;
            $diagnostics['booking_id'] = $freshBookingIds[0] ?? null;

            if (
                $lockedBookings->count() !== count($initialBookingIds)
                || $freshBookingIds !== $initialBookingIds
                || ! $this->areMovableSpecialEvents($freshConflicts)
            ) {
                return $this->bookingOverrideNotApplied(
                    'The affected reservations changed. Review the refreshed special-event suggestions before confirming.',
                );
            }

            $diagnostics['step'] = 'lock_special_event_templates';
            $lockedTemplates = SpecialEventTemplate::query()
                ->whereIn('id', $templateIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            if ($lockedTemplates->count() !== count($templateIds)) {
                return $this->bookingOverrideNotApplied(
                    'A recurring special-event schedule changed. Review the refreshed suggestions before confirming.',
                );
            }
            foreach ($initialTemplates as $initialTemplate) {
                $lockedTemplate = $lockedTemplates->get($initialTemplate->id);
                $initialResourceIds = array_values(array_unique(array_map(
                    'intval',
                    $initialTemplate->resource_ids ?? [],
                )));
                $lockedResourceIds = array_values(array_unique(array_map(
                    'intval',
                    $lockedTemplate->resource_ids ?? [],
                )));
                sort($initialResourceIds);
                sort($lockedResourceIds);
                if (
                    (int) $initialTemplate->start_year !== (int) $lockedTemplate->start_year
                    || (int) $initialTemplate->start_month !== (int) $lockedTemplate->start_month
                    || (int) $initialTemplate->start_day !== (int) $lockedTemplate->start_day
                    || (int) $initialTemplate->end_month !== (int) $lockedTemplate->end_month
                    || (int) $initialTemplate->end_day !== (int) $lockedTemplate->end_day
                    || $initialResourceIds !== $lockedResourceIds
                ) {
                    return $this->bookingOverrideNotApplied(
                        'A recurring special-event schedule changed. Review the refreshed suggestions before confirming.',
                    );
                }
            }

            $specialEvents = $lockedBookings->sortKeys()->values();
            foreach ($specialEvents as $booking) {
                $diagnostics['booking_id'] = (int) $booking->booking_id;
                if (
                    $this->bookingResourceIds($booking)
                    !== ($originalResourceIdsByBooking[(int) $booking->booking_id] ?? [])
                ) {
                    return $this->bookingOverrideNotApplied(
                        'A special event moved while this request was being prepared. Review the refreshed suggestions before confirming.',
                    );
                }
            }

            $diagnostics['step'] = 'validate_priority_category';
            $category = PriorityCategory::query()
                ->whereKey($input['priority_category_id'])
                ->lockForUpdate()
                ->first();
            if (! $category || ! $category->is_active) {
                throw ValidationException::withMessages([
                    'priority_category_id' => ['Select an active purpose category.'],
                ]);
            }

            $diagnostics['step'] = 'validate_booking_resource_availability';
            $selectedResources = collect($resourceIds)->map(
                fn (int $resourceId): ?Resource => $lockedResources->get($resourceId)
            );
            if (
                $selectedResources->contains(fn (?Resource $resource): bool => $resource === null)
                || $selectedResources->contains(fn (Resource $resource): bool => $resource->status !== 'available')
            ) {
                return $this->bookingOverrideNotApplied(
                    'A selected resource is no longer available. Review the refreshed suggestions before confirming.',
                );
            }
            if ($selectedResources->contains(
                fn (Resource $resource): bool => strtolower($resource->type) !== $category->applies_to
            )) {
                throw ValidationException::withMessages([
                    'priority_category_id' => ['The selected purpose category does not apply to every selected resource.'],
                ]);
            }

            foreach ($selectedResources as $resource) {
                if ($this->availability->scheduleRestriction(
                    $resource,
                    $newBookingSlot['start_date'],
                    $newBookingSlot['end_date'],
                    $newBookingSlot['start_time'],
                    $newBookingSlot['end_time'],
                ) !== null) {
                    return $this->bookingOverrideNotApplied(
                        'The new booking is no longer available at the selected time. Review the refreshed suggestions before confirming.',
                    );
                }
            }

            $diagnostics['step'] = 'validate_relocation_candidates';
            $choicesByBookingId = collect($requestedChoices)
                ->keyBy(fn (array $choice): int => (int) $choice['booking_id']);
            $placements = [];
            foreach ($specialEvents as $booking) {
                $bookingId = (int) $booking->booking_id;
                $choice = $choicesByBookingId->get($bookingId);
                if (! is_array($choice)) {
                    return $this->bookingOverrideNotApplied(
                        'A selection is missing. Review the refreshed special-event suggestions before confirming.',
                    );
                }
                $normalizedChoice = $this->normalizeResolution($choice);
                $candidates = $this->planner->specialEventCandidates(
                    $booking,
                    $newBookingSlot,
                    $initialBookingIds,
                    $choice['relocation_month']
                        ?? $input['special_event_relocation_month']
                        ?? null,
                );
                $placement = collect($candidates)->first(
                    fn (array $candidate): bool => $this->normalizeResolution($candidate) === $normalizedChoice,
                );

                if ($placement === null) {
                    return $this->bookingOverrideNotApplied(
                        'That place is no longer available. Please choose again.',
                    );
                }

                $placements[$bookingId] = $placement;
            }

            if ($this->placementsConflict($placements)) {
                return $this->bookingOverrideNotApplied(
                    'The selected special-event placements overlap. Choose a different set of suggestions.',
                );
            }
            $recurringScheduleChanges = $this->recurringScheduleChanges(
                $specialEvents->all(),
                $placements,
                $newBookingSlot,
                $lockedTemplates,
            );

            $primaryResource = $selectedResources->first();
            $diagnostics['step'] = 'insert_priority_event_batch';
            DB::table('priority_event_batches')->insert([
                'batch_id' => $batchId,
                'created_by' => $actor->user_id,
                'reason' => $reason,
                'mode' => 'booking_override',
                'resource_ids' => json_encode($resourceIds, JSON_THROW_ON_ERROR),
                'start_date' => $newBookingSlot['start_date'],
                'end_date' => $newBookingSlot['end_date'],
                'start_time' => $newBookingSlot['start_time'] ?? '00:00:00',
                'end_time' => $newBookingSlot['end_time'] ?? '23:59:59',
                'status' => 'applied',
                'moves' => json_encode([], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $moveRecords = [];
            $emailNotifications = [];
            $smsNotifications = [];
            $diagnostics['step'] = 'apply_special_event_relocations';
            foreach ($specialEvents as $booking) {
                $bookingId = (int) $booking->booking_id;
                $diagnostics['booking_id'] = $bookingId;
                $before = $this->bookingSnapshot($booking);
                $placement = $placements[$bookingId];
                $affectedSegment = $this->planner->affectedSpecialEventSegment($booking, $newBookingSlot);
                $diagnostics['step'] = 'preserve_unaffected_special_event_days';
                $fragmentBookingIds = $this->preserveUnaffectedSpecialEventDates(
                    $booking,
                    $affectedSegment,
                );
                $diagnostics['step'] = 'update_special_event_placement';
                $this->applyPlacement($booking, $placement);
                $booking->refresh()->load(['resource', 'vehicles', 'user']);
                $resourceNames = $booking->vehicles->pluck('name')->all();
                if ($resourceNames === []) {
                    $resourceNames = [$booking->resource?->name ?? 'Unknown Resource'];
                }

                $message = sprintf(
                    'Your special event "%s" was relocated to %s for the super-admin booking: %s.',
                    $booking->activity_title ?: $booking->full_name,
                    implode(', ', $resourceNames).' on '.$this->scheduleLabel($booking),
                    $reason,
                );
                $diagnostics['step'] = 'create_relocation_notifications';
                $this->notifyRequester($booking, 'SPECIAL_EVENT_RELOCATED', 'Special event relocated', $message);
                $this->notifyAdminsOfSpecialEventRelocation($booking, $message);
                $emailNotifications[] = [
                    'booking_id' => $bookingId,
                    'message' => $message,
                    'unplaced' => false,
                ];
                $smsNotifications[] = [
                    'booking_id' => $bookingId,
                    'message' => $message,
                ];

                $moveRecords[] = [
                    'type' => 'booking_override_special_event',
                    'booking_id' => $bookingId,
                    'status' => 'moved',
                    'before' => $before,
                    'after' => $this->bookingSnapshot($booking),
                    'fragment_booking_ids' => $fragmentBookingIds,
                ];
                foreach ($fragmentBookingIds as $fragmentBookingId) {
                    $fragment = BookingRequest::query()
                        ->with(['resource', 'vehicles'])
                        ->findOrFail($fragmentBookingId);
                    $moveRecords[] = [
                        'type' => 'booking_override_event_fragment',
                        'booking_id' => $fragmentBookingId,
                        'status' => 'created',
                        'parent_booking_id' => $bookingId,
                        'after' => $this->bookingSnapshot($fragment),
                    ];
                }

                $diagnostics['step'] = 'insert_special_event_move';
                $this->recordAnnualSpecialEventMove(
                    $booking,
                    $before,
                    $affectedSegment,
                    $placement,
                    $batchId,
                    $actor,
                );
            }

            foreach ($recurringScheduleChanges as $change) {
                $this->applyRecurringScheduleChanges([$change], (int) $actor->user_id);
                $moveRecords[] = [
                    'type' => 'booking_override_template_schedule',
                    'status' => 'updated',
                    'template_id' => (int) $change['template']->id,
                    'before' => $change['old_schedule'],
                    'after' => $change['attributes'],
                ];
            }

            $diagnostics['step'] = 'create_confirmed_booking';
            $newBooking = BookingRequest::create([
                'user_id' => $actor->user_id,
                'resource_id' => $primaryResource->resource_id,
                'full_name' => $input['full_name'] ?? $actor->full_name,
                'purpose' => $category->name,
                'destination' => $input['destination'] ?? null,
                'price_per_day' => $primaryResource->type === 'facility' ? $primaryResource->price_per_day : null,
                'price_per_hour' => $primaryResource->type === 'vehicle' ? $primaryResource->price_per_hour : null,
                'start_date' => $newBookingSlot['start_date'],
                'end_date' => $newBookingSlot['end_date'],
                'start_time' => $newBookingSlot['start_time'],
                'end_time' => $newBookingSlot['end_time'],
                'cell_number' => $input['cell_number'] ?? null,
                'address' => $input['address'] ?? null,
                'email' => ($input['email'] ?? null) ?: ($actor->email ?? 'N/A'),
                'status' => 'confirmed',
                'attendees' => $input['attendees'] ?? null,
                'priority' => 'normal',
                'priority_category_id' => $category->id,
                'activity_title' => $input['activity_title'] ?? null,
                'priority_tier' => (int) $category->tier,
                'priority_decision' => 'special_event_override_confirmed',
                'priority_event_batch_id' => $batchId,
            ]);
            $diagnostics['booking_id'] = (int) $newBooking->booking_id;

            if (strtolower($primaryResource->type) === 'vehicle') {
                $diagnostics['step'] = 'attach_vehicle_resources';
                $vehicleRates = $selectedResources->mapWithKeys(fn (Resource $vehicle): array => [
                    $vehicle->resource_id => ['price_per_hour' => $vehicle->price_per_hour],
                ])->all();
                $newBooking->vehicles()->sync($vehicleRates);
            }

            $diagnostics['step'] = 'assign_booking_reference';
            $referenceId = 'JBG-'.date('Y').'-'.str_pad((string) $newBooking->booking_id, 4, '0', STR_PAD_LEFT);
            $newBooking->update(['reference_id' => $referenceId]);
            $diagnostics['step'] = 'record_booking_priority_decision';
            $this->bookingPriorityService->recordDecision(
                $newBooking,
                'special_event_override_confirmed',
                $actor,
                [
                    'priority_tier' => (int) $category->tier,
                    'reason' => $reason,
                    'batch_id' => $batchId,
                ],
            );
            $diagnostics['step'] = 'load_booking_response';
            $newBooking->load(['resource', 'user', 'vehicles']);
            $moveRecords[] = [
                'type' => 'booking_override_booking',
                'booking_id' => (int) $newBooking->booking_id,
                'status' => 'created',
                'after' => $this->bookingSnapshot($newBooking),
            ];

            $diagnostics['step'] = 'update_priority_event_batch';
            DB::table('priority_event_batches')
                ->where('batch_id', $batchId)
                ->update([
                    'moves' => json_encode($moveRecords, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
            $diagnostics['step'] = 'write_activity_log';
            $this->activityLogger->record(
                $actor,
                'booking.special_event_override.applied',
                sprintf(
                    'Confirmed booking #%d by relocating %d special event(s): %s.',
                    $newBooking->booking_id,
                    count($specialEvents),
                    $reason,
                ),
                'priority_event_batch',
                $batchId,
                [
                    'batch_id' => $batchId,
                    'booking_id' => (int) $newBooking->booking_id,
                    'reason' => $reason,
                    'relocated_booking_ids' => $initialBookingIds,
                    'resource_ids' => $resourceIds,
                ],
            );

            return [
                'applied' => true,
                'batch_id' => $batchId,
                'booking' => $newBooking,
                'resources' => $selectedResources,
                'moves' => $moveRecords,
                '_email_notifications' => $emailNotifications,
                '_sms_notifications' => $smsNotifications,
            ];
        });

        if (! ($result['applied'] ?? false)) {
            return $result;
        }

        $diagnostics['booking_id'] = (int) $result['booking']->booking_id;
        $emailNotifications = $result['_email_notifications'] ?? [];
        $smsNotifications = $result['_sms_notifications'] ?? [];
        unset($result['_email_notifications'], $result['_sms_notifications']);
        $diagnostics['step'] = 'send_email_notifications';
        $this->sendEmails($emailNotifications);
        $diagnostics['step'] = 'send_sms_notifications';
        $this->sendSms($smsNotifications);

        return $result;
    }

    private function rootException(Throwable $exception): Throwable
    {
        while ($exception->getPrevious() !== null) {
            $exception = $exception->getPrevious();
        }

        return $exception;
    }

    private function sqlState(Throwable $exception): ?string
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if (! $cause instanceof PDOException) {
                continue;
            }

            $sqlState = $cause->errorInfo[0] ?? null;
            if (is_string($sqlState) && strlen($sqlState) === 5) {
                return $sqlState;
            }
        }

        return null;
    }

    /**
     * @param  array{resource_ids: array<int>, start_date: string, end_date: string, start_time: ?string, end_time: ?string}  $slot
     * @return array<int, BookingRequest>
     */
    private function confirmedBookingConflicts(array $slot): array
    {
        $conflicts = collect();
        foreach ($slot['resource_ids'] as $resourceId) {
            $conflicts = $conflicts->merge($this->availability->findConfirmedConflicts(
                (int) $resourceId,
                $slot['start_date'],
                $slot['end_date'],
                $slot['start_time'],
                $slot['end_time'],
            ));
        }

        return $conflicts
            ->unique('booking_id')
            ->sortBy(fn (BookingRequest $booking): int => (int) $booking->booking_id)
            ->values()
            ->all();
    }

    /**
     * @param  array<int, BookingRequest>  $bookings
     * @return array<int>
     */
    private function bookingIds(array $bookings): array
    {
        $bookingIds = array_map(fn (BookingRequest $booking): int => (int) $booking->booking_id, $bookings);
        sort($bookingIds);

        return $bookingIds;
    }

    /**
     * @param  array<int, BookingRequest>  $bookings
     */
    private function areMovableSpecialEvents(array $bookings): bool
    {
        return $bookings !== [] && collect($bookings)->every(
            fn (BookingRequest $booking): bool => $booking->is_special_event
                && $booking->priority_event_batch_id === null
                && $booking->priority_decision !== 'priority_event_reserved',
        );
    }

    /**
     * @return array{applied: false, stale: true, message: string}
     */
    private function bookingOverrideNotApplied(string $message): array
    {
        return [
            'applied' => false,
            'stale' => true,
            'message' => $message,
        ];
    }

    /**
     * Shift a template only when every date and resource in the occurrence moves together.
     *
     * @param  array<int, BookingRequest>  $bookings
     * @param  array<int, array<string, mixed>>  $placements
     * @param  array<string, mixed>  $newBookingSlot
     * @param  EloquentCollection<int, SpecialEventTemplate>  $templates
     * @return array<int, array<string, mixed>>
     */
    private function recurringScheduleChanges(
        array $bookings,
        array $placements,
        array $newBookingSlot,
        EloquentCollection $templates,
    ): array {
        $bookingsByTemplate = [];
        foreach ($bookings as $booking) {
            if ($booking->special_event_template_id !== null) {
                $bookingsByTemplate[(int) $booking->special_event_template_id][] = $booking;
            }
        }

        $changes = [];
        foreach ($bookingsByTemplate as $templateId => $templateBookings) {
            /** @var SpecialEventTemplate|null $template */
            $template = $templates->get($templateId);
            if ($template === null) {
                continue;
            }

            $occurrenceYear = Carbon::parse($templateBookings[0]->start_date)->year;
            if ($occurrenceYear < (int) $template->start_year) {
                continue;
            }

            $oldStart = $this->annualTemplateDate(
                $occurrenceYear,
                (int) $template->start_month,
                (int) $template->start_day,
            );
            $oldEnd = $this->annualTemplateDate(
                $occurrenceYear,
                (int) $template->end_month,
                (int) $template->end_day,
            );
            if ($oldStart->gt($oldEnd)) {
                continue;
            }

            $expectedDates = [];
            foreach (CarbonPeriod::create($oldStart, $oldEnd) as $date) {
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
                ->whereDate('start_date', '<=', $oldEnd->toDateString())
                ->whereDate('end_date', '>=', $oldStart->toDateString())
                ->with('vehicles')
                ->orderBy('booking_id')
                ->lockForUpdate()
                ->get();

            $expectedSlots = [];
            foreach ($expectedDates as $date) {
                foreach ($resourceIds as $resourceId) {
                    $expectedSlots[] = $resourceId.'|'.$date;
                }
            }

            $actualSlots = [];
            foreach ($occurrenceBookings as $occurrenceBooking) {
                foreach (CarbonPeriod::create(
                    Carbon::parse($occurrenceBooking->start_date),
                    Carbon::parse($occurrenceBooking->end_date),
                ) as $date) {
                    foreach ($this->bookingResourceIds($occurrenceBooking) as $resourceId) {
                        $actualSlots[] = $resourceId.'|'.$date->toDateString();
                    }
                }
            }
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
                fn (BookingRequest $booking): int => (int) $booking->booking_id,
                $templateBookings,
            );
            sort($selectedBookingIds, SORT_NUMERIC);
            if ($selectedBookingIds !== $occurrenceBookingIds) {
                continue;
            }

            $destinationDateBySourceDate = [];
            $destinationResourcesBySourceDate = [];
            $isConsistent = true;
            foreach ($templateBookings as $booking) {
                $bookingId = (int) $booking->booking_id;
                $placement = $placements[$bookingId] ?? null;
                if ($placement === null) {
                    $isConsistent = false;
                    break;
                }

                $sourceStart = Carbon::parse($booking->start_date);
                $sourceEnd = Carbon::parse($booking->end_date);
                $affectedSegment = $this->planner->affectedSpecialEventSegment($booking, $newBookingSlot);
                if (
                    $affectedSegment['start_date'] !== $sourceStart->toDateString()
                    || $affectedSegment['end_date'] !== $sourceEnd->toDateString()
                ) {
                    $isConsistent = false;
                    break;
                }

                $sourceResourceIds = $this->bookingResourceIds($booking);
                $destinationResourceIds = array_values(array_unique(array_map(
                    'intval',
                    $placement['resource_ids'],
                )));
                sort($destinationResourceIds, SORT_NUMERIC);
                if (count($sourceResourceIds) !== count($destinationResourceIds)) {
                    $isConsistent = false;
                    break;
                }

                $destinationStart = Carbon::parse($placement['start_date']);
                $expectedEnd = $destinationStart->copy()->addDays($sourceStart->diffInDays($sourceEnd));
                if ($expectedEnd->toDateString() !== Carbon::parse($placement['end_date'])->toDateString()) {
                    $isConsistent = false;
                    break;
                }

                foreach (CarbonPeriod::create($sourceStart, $sourceEnd) as $date) {
                    $sourceDate = $date->toDateString();
                    $destinationDate = $destinationStart
                        ->copy()
                        ->addDays($sourceStart->diffInDays($date))
                        ->toDateString();
                    if (
                        isset($destinationDateBySourceDate[$sourceDate])
                        && $destinationDateBySourceDate[$sourceDate] !== $destinationDate
                    ) {
                        $isConsistent = false;
                        break 2;
                    }

                    $destinationDateBySourceDate[$sourceDate] = $destinationDate;
                    $destinationResourcesBySourceDate[$sourceDate] = [
                        ...($destinationResourcesBySourceDate[$sourceDate] ?? []),
                        ...$destinationResourceIds,
                    ];
                }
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

            $newStart = Carbon::parse($newDates[0]);
            foreach ($newDates as $offset => $newDate) {
                if ($newDate !== $newStart->copy()->addDays($offset)->toDateString()) {
                    $isConsistent = false;
                    break;
                }
            }
            $newEnd = Carbon::parse($newDates[count($newDates) - 1]);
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
            if ($this->templateScheduleMatches($template, $newAttributes)) {
                continue;
            }

            $changes[] = [
                'template' => $template,
                'attributes' => $newAttributes,
                'booking_ids' => $occurrenceBookingIds,
                'old_schedule' => [
                    'start_year' => (int) $template->start_year,
                    'start_month' => (int) $template->start_month,
                    'start_day' => (int) $template->start_day,
                    'end_month' => (int) $template->end_month,
                    'end_day' => (int) $template->end_day,
                    'resource_ids' => $resourceIds,
                ],
            ];
        }

        return $changes;
    }

    /**
     * @param  array<int, array<string, mixed>>  $changes
     */
    private function applyRecurringScheduleChanges(array $changes, int $userId): void
    {
        foreach ($changes as $change) {
            /** @var SpecialEventTemplate $template */
            $template = $change['template'];
            $template->forceFill($change['attributes'])->save();
            $this->removeUpcomingAnnualReservations(
                $template,
                $change['old_schedule'],
                $change['booking_ids'],
            );
            $this->reservationSeeder->syncTemplate(
                $template,
                userId: $userId,
                rejectConflicts: true,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $schedule
     * @param  array<int>  $preservedBookingIds
     */
    private function removeUpcomingAnnualReservations(
        SpecialEventTemplate $template,
        array $schedule,
        array $preservedBookingIds,
    ): void {
        $today = Carbon::now('Asia/Manila')->toDateString();
        $oldStart = (int) $schedule['start_month'] * 100 + (int) $schedule['start_day'];
        $oldEnd = (int) $schedule['end_month'] * 100 + (int) $schedule['end_day'];
        $obsoleteBookingIds = DB::table('booking_request')
            ->where('special_event_template_id', $template->id)
            ->where('is_special_event', true)
            ->where('status', 'confirmed')
            ->whereNull('deleted_at')
            ->whereDate('start_date', '>=', $today)
            ->get(['booking_id', 'start_date'])
            ->filter(function (object $booking) use (
                $preservedBookingIds,
                $schedule,
                $oldStart,
                $oldEnd,
            ): bool {
                if (in_array((int) $booking->booking_id, $preservedBookingIds, true)) {
                    return false;
                }

                $date = Carbon::parse($booking->start_date);
                $monthDay = $date->month * 100 + $date->day;

                return $date->year >= (int) $schedule['start_year']
                    && $monthDay >= $oldStart
                    && $monthDay <= $oldEnd;
            })
            ->pluck('booking_id')
            ->map(fn ($bookingId): int => (int) $bookingId)
            ->all();

        if ($obsoleteBookingIds !== []) {
            DB::table('booking_request')->whereIn('booking_id', $obsoleteBookingIds)->delete();
        }
    }

    private function annualTemplateDate(int $year, int $month, int $day): Carbon
    {
        $lastDay = Carbon::create($year, $month, 1)->daysInMonth;

        return Carbon::create($year, $month, min($day, $lastDay))->startOfDay();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function templateScheduleMatches(SpecialEventTemplate $template, array $attributes): bool
    {
        $resourceIds = array_values(array_unique(array_map('intval', $template->resource_ids ?? [])));
        $expectedResourceIds = array_values(array_unique(array_map('intval', $attributes['resource_ids'])));
        sort($resourceIds, SORT_NUMERIC);
        sort($expectedResourceIds, SORT_NUMERIC);

        return (int) $template->start_year === (int) $attributes['start_year']
            && (int) $template->start_month === (int) $attributes['start_month']
            && (int) $template->start_day === (int) $attributes['start_day']
            && (int) $template->end_month === (int) $attributes['end_month']
            && (int) $template->end_day === (int) $attributes['end_day']
            && $resourceIds === $expectedResourceIds;
    }

    /**
     * Record every template day so annual seeding preserves the moved reservation.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $placement
     */
    private function recordAnnualSpecialEventMove(
        BookingRequest $booking,
        array $before,
        array $affectedSegment,
        array $placement,
        string $batchId,
        User $actor,
    ): void {
        $templateId = $booking->special_event_template_id;
        if ($templateId === null) {
            return;
        }

        $originalResourceIds = $before['resource_ids'];
        $newResourceIds = $placement['resource_ids'];
        if (count($originalResourceIds) !== count($newResourceIds)) {
            throw new \RuntimeException('A special-event relocation must preserve its resource count.');
        }

        $originalStart = Carbon::parse($affectedSegment['start_date']);
        $originalEnd = Carbon::parse($affectedSegment['end_date']);
        $destinationStart = Carbon::parse($placement['start_date']);
        $moves = [];
        foreach ($originalResourceIds as $index => $originalResourceId) {
            foreach (CarbonPeriod::create($originalStart, $originalEnd) as $date) {
                $dayOffset = (int) $originalStart->diffInDays($date);
                $moves[] = [
                    'batch_id' => $batchId,
                    'booking_id' => $booking->booking_id,
                    'template_id' => $templateId,
                    'original_resource_id' => $originalResourceId,
                    'original_date' => $date->toDateString(),
                    'new_resource_id' => $newResourceIds[$index],
                    'new_date' => $destinationStart->copy()->addDays($dayOffset)->toDateString(),
                    'moved_by' => $actor->user_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }

        DB::table('special_event_moves')->insert($moves);
    }

    /**
     * Keep each unaffected date of a multi-day special event as its own booking.
     *
     * @param  array{resource_ids: array<int>, start_date: string, end_date: string, start_time: ?string, end_time: ?string}  $affectedSegment
     * @return array<int>
     */
    private function preserveUnaffectedSpecialEventDates(
        BookingRequest $booking,
        array $affectedSegment,
    ): array {
        $booking->loadMissing('vehicles');
        $vehicleRates = $booking->vehicles
            ->mapWithKeys(fn (Resource $vehicle): array => [
                (int) $vehicle->resource_id => ['price_per_hour' => $vehicle->pivot->price_per_hour],
            ])
            ->all();
        $fragmentBookingIds = [];

        foreach (CarbonPeriod::create(
            Carbon::parse($booking->start_date),
            Carbon::parse($booking->end_date),
        ) as $date) {
            $dateString = $date->toDateString();
            if (
                $dateString >= $affectedSegment['start_date']
                && $dateString <= $affectedSegment['end_date']
            ) {
                continue;
            }

            $fragment = $booking->replicate(['reference_id']);
            $fragment->forceFill([
                'start_date' => $dateString,
                'end_date' => $dateString,
                'reference_id' => null,
                'priority_event_batch_id' => null,
            ])->save();
            if ($vehicleRates !== []) {
                $fragment->vehicles()->sync($vehicleRates);
            }

            $fragmentBookingIds[] = (int) $fragment->booking_id;
        }

        return $fragmentBookingIds;
    }

    private function notifyAdminsOfSpecialEventRelocation(BookingRequest $booking, string $message): void
    {
        foreach (User::query()->where('role', 'admin')->get(['user_id']) as $admin) {
            Notification::create([
                'booking_id' => $booking->booking_id,
                'user_id' => $admin->user_id,
                'type' => 'SPECIAL_EVENT_RELOCATED',
                'title' => 'Special event relocated',
                'message' => $message,
                'is_read' => false,
                'created_at' => now(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<int>
     */
    private function resourceIdsToLock(array ...$plans): array
    {
        $resourceIds = [];
        foreach ($plans as $plan) {
            $resourceIds = [...$resourceIds, ...$plan['priority_event']['resource_ids']];
            foreach ($plan['items'] as $item) {
                $resourceIds = [...$resourceIds, ...$item['original']['resource_ids']];
                if ($item['proposed'] !== null) {
                    $resourceIds = [...$resourceIds, ...$item['proposed']['resource_ids']];
                }
                foreach ($item['candidates'] as $candidate) {
                    $resourceIds = [...$resourceIds, ...$candidate['resource_ids']];
                }
            }
        }

        $resourceIds = array_values(array_unique(array_map('intval', $resourceIds)));
        sort($resourceIds);

        return $resourceIds;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $input
     * @return array<int, array{action: string}>
     */
    private function specialEventDecisions(array $plan, array $input): array
    {
        $expectedIds = collect($plan['items'])
            ->where('status', 'needs_decision')
            ->pluck('booking_id')
            ->map(fn ($id): int => (int) $id)
            ->sort()
            ->values()
            ->all();
        $decisions = $input['special_event_decisions'] ?? [];
        $providedIds = collect($decisions)
            ->pluck('booking_id')
            ->map(fn ($id): int => (int) $id)
            ->sort()
            ->values()
            ->all();

        if ($providedIds !== $expectedIds) {
            throw ValidationException::withMessages([
                'special_event_decisions' => ['Choose relocate, keep, or cancel for every one-time special event in the plan.'],
            ]);
        }

        $decisionById = collect($decisions)
            ->keyBy(fn (array $decision): int => (int) $decision['booking_id'])
            ->map(fn (array $decision): array => ['action' => $decision['action']])
            ->all();
        $itemsById = collect($plan['items'])->keyBy('booking_id');
        foreach ($decisionById as $bookingId => $decision) {
            if ($decision['action'] !== 'relocate') {
                continue;
            }

            $item = $itemsById->get($bookingId);
            $hasCandidate = $item['proposed'] !== null || $item['candidates'] !== [];
            if (! $hasCandidate) {
                throw ValidationException::withMessages([
                    'special_event_decisions' => ["One-time special event {$bookingId} has no available relocation candidate; choose keep or cancel."],
                ]);
            }
        }

        $keptResourceIds = $this->keptResourceIds($plan, $decisionById);
        $relocatedResourceIds = collect($decisionById)
            ->filter(fn (array $decision): bool => $decision['action'] === 'relocate')
            ->keys()
            ->map(fn ($id): array => $itemsById->get($id)['original']['resource_ids'])
            ->flatten()
            ->unique()
            ->map(fn ($id): int => (int) $id)
            ->all();
        if (array_intersect($keptResourceIds, $relocatedResourceIds) !== []) {
            throw ValidationException::withMessages([
                'special_event_decisions' => ['A resource cannot be kept for one special event while another special event on that resource is selected for relocation.'],
            ]);
        }

        return $decisionById;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<int, array{action: string}>  $decisions
     * @return array<int>
     */
    private function keptResourceIds(array $plan, array $decisions): array
    {
        $itemsById = collect($plan['items'])->keyBy('booking_id');
        $resourceIds = [];
        foreach ($decisions as $bookingId => $decision) {
            if ($decision['action'] === 'keep') {
                $resourceIds = [
                    ...$resourceIds,
                    ...$itemsById->get($bookingId)['original']['resource_ids'],
                ];
            }
        }

        $resourceIds = array_values(array_unique(array_map('intval', $resourceIds)));
        sort($resourceIds);

        return $resourceIds;
    }

    /**
     * @param  array<int, array{action: string}>  $decisions
     * @return array<int>
     */
    private function decisionBookingIds(array $decisions, string $action): array
    {
        return collect($decisions)
            ->filter(fn (array $decision): bool => $decision['action'] === $action)
            ->keys()
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $input
     * @return array<int, array<string, mixed>>|null
     */
    private function resolvePlacements(array $plan, array $input): ?array
    {
        if ($input['mode'] === 'auto') {
            if (($input['resolutions'] ?? []) !== []) {
                throw ValidationException::withMessages([
                    'resolutions' => ['Resolutions can only be supplied in review mode.'],
                ]);
            }

            $placements = [];
            foreach ($plan['items'] as $item) {
                if ($item['proposed'] !== null) {
                    $placements[$item['booking_id']] = $item['proposed'];
                }
            }

            return $placements;
        }

        $expectedIds = collect($plan['items'])
            ->where('status', 'needs_review')
            ->pluck('booking_id')
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values()
            ->all();
        $resolutions = $input['resolutions'] ?? [];
        $providedIds = collect($resolutions)
            ->pluck('booking_id')
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values()
            ->all();

        if ($providedIds !== $expectedIds) {
            throw ValidationException::withMessages([
                'resolutions' => ['Choose one suggestion for every booking that has available relocation candidates.'],
            ]);
        }

        $resolutionById = collect($resolutions)->keyBy(fn (array $resolution): int => (int) $resolution['booking_id']);
        $placements = [];
        foreach ($plan['items'] as $item) {
            if ($item['status'] !== 'needs_review') {
                continue;
            }

            $resolution = $this->normalizeResolution($resolutionById->get($item['booking_id']));
            $selected = collect($item['candidates'])->first(
                fn (array $candidate): bool => $this->normalizeResolution($candidate) === $resolution,
            );

            if ($selected === null) {
                return null;
            }

            $placements[$item['booking_id']] = $selected;
        }

        return $placements;
    }

    /**
     * @param  array<int, array<string, mixed>>  $placements
     */
    private function placementsConflict(array $placements): bool
    {
        $selected = array_values($placements);
        for ($left = 0; $left < count($selected); $left++) {
            for ($right = $left + 1; $right < count($selected); $right++) {
                if ($this->planner->placementsConflict($selected[$left], $selected[$right])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $resolution
     * @return array<string, mixed>
     */
    private function normalizeResolution(array $resolution): array
    {
        $resourceIds = array_values(array_unique(array_map('intval', $resolution['resource_ids'])));
        sort($resourceIds);

        return [
            'resource_ids' => $resourceIds,
            'start_date' => $resolution['start_date'],
            'end_date' => $resolution['end_date'],
            'start_time' => $this->normalizeTime($resolution['start_time'] ?? null),
            'end_time' => $this->normalizeTime($resolution['end_time'] ?? null),
        ];
    }

    private function normalizeTime(?string $time): ?string
    {
        return $time === null ? null : Carbon::parse($time)->format('H:i:s');
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function applyPlacement(BookingRequest $booking, array $candidate): void
    {
        $booking->loadMissing(['resource', 'vehicles']);
        $originalVehicles = $booking->vehicles->sortBy('resource_id')->values();
        $isVehicleBooking = $originalVehicles->isNotEmpty() || $booking->resource?->type === 'vehicle';
        if ($isVehicleBooking) {
            $vehicleRates = [];
            foreach ($candidate['resource_ids'] as $index => $resourceId) {
                $vehicleRates[$resourceId] = [
                    'price_per_hour' => $originalVehicles->get($index)?->pivot?->price_per_hour,
                ];
            }
            $booking->vehicles()->sync($vehicleRates);
        }

        $updates = [
            'resource_id' => $candidate['resource_ids'][0],
            'start_date' => $candidate['start_date'],
            'end_date' => $candidate['end_date'],
            'start_time' => $candidate['start_time'],
            'end_time' => $candidate['end_time'],
            'priority_decision' => 'priority_event_relocated',
        ];
        $newStart = $candidate['start_time']
            ? Carbon::parse($candidate['start_date'].' '.$candidate['start_time'], config('app.timezone'))
            : Carbon::parse($candidate['start_date'], config('app.timezone'))->startOfDay();
        if ($newStart->isFuture()) {
            $updates['reminder_sent_at'] = null;
            $updates['reminder_sms_sent_at'] = null;
        }

        $booking->forceFill($updates)->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function bookingSnapshot(BookingRequest $booking): array
    {
        $vehicles = $booking->vehicles;
        $vehicleIds = $vehicles->pluck('resource_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $vehicleRates = $vehicles
            ->mapWithKeys(fn ($vehicle): array => [
                (int) $vehicle->resource_id => $vehicle->pivot->price_per_hour,
            ])
            ->all();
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
            'resource_id' => (int) $booking->resource_id,
            'resource_ids' => $resourceIds,
            'vehicle_ids' => $vehicleIds,
            'vehicle_rates' => $vehicleRates,
            'start_date' => $booking->start_date instanceof CarbonInterface
                ? $booking->start_date->toDateString()
                : (string) $booking->start_date,
            'end_date' => $booking->end_date instanceof CarbonInterface
                ? $booking->end_date->toDateString()
                : (string) $booking->end_date,
            'start_time' => $booking->start_time,
            'end_time' => $booking->end_time,
            'status' => $booking->status,
            'priority_decision' => $booking->priority_decision,
            'priority_tier' => (int) ($booking->priority_tier ?? 4),
            'cancellation_reason' => $booking->cancellation_reason,
            'reminder_sent_at' => $booking->getRawOriginal('reminder_sent_at'),
            'reminder_sms_sent_at' => $booking->getRawOriginal('reminder_sms_sent_at'),
        ];
    }

    /**
     * @return array<int>
     */
    private function bookingResourceIds(BookingRequest $booking): array
    {
        $resourceIds = $booking->vehicles
            ->pluck('resource_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        if ($resourceIds === []) {
            $resourceIds = [(int) $booking->resource_id];
        } elseif (! in_array((int) $booking->resource_id, $resourceIds, true)) {
            $resourceIds[] = (int) $booking->resource_id;
        }
        sort($resourceIds);

        return $resourceIds;
    }

    private function scheduleLabel(BookingRequest $booking): string
    {
        $startDate = Carbon::parse($booking->start_date)->format('M d, Y');
        $endDate = Carbon::parse($booking->end_date)->format('M d, Y');
        $dateLabel = $startDate === $endDate ? $startDate : "{$startDate} to {$endDate}";
        if (! $booking->start_time || ! $booking->end_time) {
            return $dateLabel;
        }

        return $dateLabel.' from '
            .Carbon::parse($booking->start_time)->format('g:i A')
            .' to '.Carbon::parse($booking->end_time)->format('g:i A');
    }

    private function notifyRequester(
        BookingRequest $booking,
        string $type,
        string $title,
        string $message,
    ): void {
        Notification::create([
            'booking_id' => $booking->booking_id,
            'user_id' => $booking->user_id,
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'is_read' => false,
            'created_at' => now(),
        ]);
    }

    private function notifyAdminsOfUnplacedBooking(BookingRequest $booking, string $reason): void
    {
        $message = sprintf(
            'Booking #%d could not be relocated and is unplaced because of a priority event: %s.',
            $booking->booking_id,
            $reason,
        );

        foreach (User::query()->where('role', 'admin')->get(['user_id']) as $admin) {
            Notification::create([
                'booking_id' => $booking->booking_id,
                'user_id' => $admin->user_id,
                'type' => 'BOOKING_UNPLACED',
                'title' => 'Priority event booking unplaced',
                'message' => $message,
                'is_read' => false,
                'created_at' => now(),
            ]);
        }
    }

    /**
     * @param  array<int, array{booking_id: int, message: string, unplaced: bool}>  $emailNotifications
     */
    private function sendEmails(array $emailNotifications): void
    {
        foreach ($emailNotifications as $notification) {
            $booking = BookingRequest::query()
                ->with(['user', 'resource', 'vehicles'])
                ->find($notification['booking_id']);
            if (! $booking) {
                continue;
            }

            $email = $booking->email ?: $booking->user?->email;
            if (! is_string($email) || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            try {
                Mail::mailer('brevo')
                    ->to($email)
                    ->send(new BookingPriorityEventUpdate(
                        $booking,
                        $notification['message'],
                        $notification['unplaced'],
                    ));
            } catch (Throwable $exception) {
                Log::error('Failed to send priority-event booking update email.', [
                    'booking_id' => $booking->booking_id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * @param  array<int, array{booking_id: int, message: string}>  $smsNotifications
     */
    private function sendSms(array $smsNotifications): void
    {
        $smsEnabled = DB::table('system_settings')
            ->where('key', 'booking_reminder_sms_enabled')
            ->value('value') === '1';
        if (! $smsEnabled) {
            return;
        }

        foreach ($smsNotifications as $notification) {
            $booking = BookingRequest::query()->find($notification['booking_id']);
            if ($booking === null) {
                Log::warning('Priority-event SMS update skipped because the booking no longer exists.', [
                    'booking_id' => $notification['booking_id'],
                ]);

                continue;
            }

            try {
                $this->smsSender->sendBookingUpdate($booking, $notification['message']);
            } catch (Throwable $exception) {
                Log::warning('Priority-event booking update SMS failed.', [
                    'booking_id' => $booking->booking_id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function planFingerprint(array $plan): string
    {
        return hash('sha256', serialize($plan));
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function notApplied(array $plan, string $message): array
    {
        return [
            'applied' => false,
            'message' => $message,
            'plan' => $plan,
        ];
    }
}
