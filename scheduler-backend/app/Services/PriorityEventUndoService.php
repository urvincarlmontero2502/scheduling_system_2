<?php

namespace App\Services;

use App\Mail\BookingPriorityEventUpdate;
use App\Models\BookingRequest;
use App\Models\Notification;
use App\Models\Resource;
use App\Models\SpecialEventTemplate;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class PriorityEventUndoService
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly BookingAvailabilityService $availability,
        private readonly PriorityEventPlanner $planner,
        private readonly SpecialEventReservationSeeder $reservationSeeder,
    ) {}

    /**
     * Undo an applied priority-event batch, optionally restoring only safe bookings.
     *
     * @return array<string, mixed>
     */
    public function undo(string $batchId, User $actor, bool $restoreAvailableOnly = false): array
    {
        $result = DB::transaction(function () use ($actor, $batchId, $restoreAvailableOnly): array {
            $batch = DB::table('priority_event_batches')
                ->where('batch_id', $batchId)
                ->lockForUpdate()
                ->first();

            if ($batch === null) {
                throw new NotFoundHttpException('Priority event batch not found.');
            }

            if ($batch->status !== 'applied') {
                return [
                    'undone' => false,
                    'batch_id' => $batchId,
                    'status' => $batch->status,
                    'message' => 'This priority-event batch has already been undone and cannot be undone again.',
                ];
            }

            if ($batch->mode === 'booking_override' && $restoreAvailableOnly) {
                return [
                    'undone' => false,
                    'batch_id' => $batchId,
                    'status' => 'blocked',
                    'message' => 'A booking override must be undone as a whole; partial restoration is not supported.',
                    'blockers' => [],
                    'restorable_booking_ids' => [],
                    'can_restore_available_only' => false,
                ];
            }

            $moves = json_decode($batch->moves, true, flags: JSON_THROW_ON_ERROR);
            $scheduleMoves = array_values(array_filter(
                $moves,
                fn (array $move): bool => ($move['type'] ?? null) === 'booking_override_template_schedule',
            ));
            $targetMoves = array_values(array_filter(
                $moves,
                fn (array $move): bool => in_array(
                    $move['status'] ?? null,
                    ['moved', 'unplaced', 'special_event_cancelled'],
                    true,
                ),
            ));
            usort($targetMoves, fn (array $left, array $right): int => (int) $left['booking_id'] <=> (int) $right['booking_id']);

            $reservationIds = collect($moves)
                ->filter(fn (array $move): bool => in_array(
                    $move['type'] ?? null,
                    [
                        'priority_event_reservation',
                        'booking_override_booking',
                        'booking_override_event_fragment',
                    ],
                    true,
                ))
                ->pluck('booking_id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            $targetIds = array_map(fn (array $move): int => (int) $move['booking_id'], $targetMoves);
            $batchBookingIds = array_values(array_unique([...$targetIds, ...$reservationIds]));
            $resourceIds = $this->resourceIdsToLock($batch, $moves);

            Resource::withTrashed()
                ->whereIn('resource_id', $resourceIds)
                ->orderBy('resource_id')
                ->lockForUpdate()
                ->get(['resource_id']);

            $bookings = BookingRequest::withTrashed()
                ->whereIn('booking_id', $batchBookingIds)
                ->with('vehicles')
                ->orderBy('booking_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('booking_id');

            $templateIds = array_values(array_unique(array_map(
                fn (array $move): int => (int) $move['template_id'],
                $scheduleMoves,
            )));
            $templates = SpecialEventTemplate::query()
                ->whereIn('id', $templateIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            foreach ($scheduleMoves as $scheduleMove) {
                $template = $templates->get((int) $scheduleMove['template_id']);
                if (
                    $template === null
                    || ! $this->templateScheduleMatches($template, $scheduleMove['after'])
                ) {
                    return [
                        'undone' => false,
                        'batch_id' => $batchId,
                        'status' => 'blocked',
                        'message' => 'A recurring special-event schedule changed after relocation. Nothing was undone.',
                        'blockers' => [[
                            'template_id' => (int) $scheduleMove['template_id'],
                            'reason' => 'recurring_schedule_changed',
                        ]],
                        'restorable_booking_ids' => [],
                        'can_restore_available_only' => false,
                    ];
                }
            }

            $analysis = $this->analyzeRestorations(
                $targetMoves,
                $bookings,
                $targetIds,
                $batchBookingIds,
            );
            $restorableIds = array_column($analysis['restorable'], 'booking_id');
            $blockers = array_values($analysis['blockers']);

            if ($blockers !== [] && ! $restoreAvailableOnly) {
                return [
                    'undone' => false,
                    'batch_id' => $batchId,
                    'status' => 'blocked',
                    'message' => 'Some original booking slots are no longer available. Nothing was undone; review the blockers or request undo for only the restorable bookings.',
                    'blockers' => $blockers,
                    'restorable_booking_ids' => $restorableIds,
                    'can_restore_available_only' => $restorableIds !== [],
                ];
            }

            if ($restoreAvailableOnly && $restorableIds === [] && $targetMoves !== []) {
                return [
                    'undone' => false,
                    'batch_id' => $batchId,
                    'status' => 'blocked',
                    'message' => 'No bookings can currently be restored to their original slots. Nothing was undone.',
                    'blockers' => $blockers,
                    'restorable_booking_ids' => [],
                    'can_restore_available_only' => false,
                ];
            }

            $restoredIds = $restoreAvailableOnly ? $restorableIds : $targetIds;
            $emailNotifications = [];
            foreach ($analysis['restorable'] as $restoration) {
                if (! in_array($restoration['booking_id'], $restoredIds, true)) {
                    continue;
                }

                /** @var BookingRequest $booking */
                $booking = $restoration['booking'];
                $this->restoreBooking($booking, $restoration['snapshot']);
                $booking->refresh()->load(['resource', 'vehicles', 'facilities', 'user']);

                $resourceNames = $booking->requestedResources()->pluck('name')->all();
                if ($resourceNames === []) {
                    $resourceNames = [$booking->resource?->name ?? 'Unknown Resource'];
                }
                $schedule = $this->scheduleLabel($booking);
                $message = sprintf(
                    'Your booking for %s was restored to %s after the priority event was undone: %s.',
                    implode(', ', $resourceNames),
                    $schedule,
                    $batch->reason,
                );
                $this->notifyRequester($booking, $message);
                $emailNotifications[] = [
                    'booking_id' => (int) $booking->booking_id,
                    'message' => $message,
                ];
            }

            $cancelledReservationIds = [];
            foreach ($reservationIds as $reservationId) {
                $reservation = $bookings->get($reservationId);
                if ($reservation === null || $reservation->trashed()) {
                    continue;
                }

                $reservation->update([
                    'status' => 'cancelled',
                    'priority_decision' => 'priority_event_undone',
                ]);
                $cancelledReservationIds[] = $reservationId;
            }

            if ($scheduleMoves !== []) {
                DB::table('special_event_moves')->where('batch_id', $batchId)->delete();
                foreach ($scheduleMoves as $scheduleMove) {
                    $template = $templates->get((int) $scheduleMove['template_id']);
                    $this->removeUpcomingAnnualReservations(
                        $template,
                        $scheduleMove['after'],
                        $targetIds,
                    );
                    $template->forceFill($scheduleMove['before'])->save();
                    $this->reservationSeeder->syncTemplate(
                        $template,
                        userId: (int) $actor->user_id,
                        rejectConflicts: true,
                    );
                }
            }

            $isPartial = count($restoredIds) < count($targetIds);
            $batchStatus = $isPartial ? 'partially_undone' : 'undone';
            $restoredIdSet = array_flip($restoredIds);
            $blockerIds = array_flip(array_column($blockers, 'booking_id'));
            foreach ($moves as &$move) {
                if (($move['type'] ?? null) === 'booking_override_template_schedule') {
                    $move['undo_status'] = 'restored';
                } elseif (in_array(
                    $move['type'] ?? null,
                    [
                        'priority_event_reservation',
                        'booking_override_booking',
                        'booking_override_event_fragment',
                    ],
                    true,
                )) {
                    $move['undo_status'] = 'cancelled';
                } elseif (isset($move['booking_id']) && isset($restoredIdSet[(int) $move['booking_id']])) {
                    $move['undo_status'] = 'restored';
                } elseif (isset($move['booking_id']) && isset($blockerIds[(int) $move['booking_id']])) {
                    $move['undo_status'] = 'not_restored';
                }
            }
            unset($move);

            DB::table('priority_event_batches')
                ->where('batch_id', $batchId)
                ->update([
                    'status' => $batchStatus,
                    'moves' => json_encode($moves, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);

            $this->activityLogger->record(
                $actor,
                $isPartial ? 'priority_event.partially_undone' : 'priority_event.undone',
                sprintf(
                    'Undid priority event batch %s for "%s" (%d bookings restored, %d not restored).',
                    $batchId,
                    $batch->reason,
                    count($restoredIds),
                    count($targetIds) - count($restoredIds),
                ),
                'priority_event_batch',
                $batchId,
                [
                    'batch_id' => $batchId,
                    'reason' => $batch->reason,
                    'status' => $batchStatus,
                    'restored_booking_ids' => $restoredIds,
                    'not_restored' => $blockers,
                    'cancelled_reservation_ids' => $cancelledReservationIds,
                ],
            );

            return [
                'undone' => true,
                'batch_id' => $batchId,
                'status' => $batchStatus,
                'message' => $isPartial
                    ? 'The priority event was undone for the restorable bookings. Other bookings remain in their current placements.'
                    : 'The priority event was undone and all affected bookings were restored.',
                'restored_booking_ids' => $restoredIds,
                'blockers' => $blockers,
                'cancelled_reservation_ids' => $cancelledReservationIds,
                '_email_notifications' => $emailNotifications,
            ];
        });

        $emailNotifications = $result['_email_notifications'] ?? [];
        unset($result['_email_notifications']);
        $this->sendEmails($emailNotifications);

        return $result;
    }

    /**
     * @param  array<int, array<string, mixed>>  $targetMoves
     * @param  EloquentCollection<int, BookingRequest>  $bookings
     * @param  array<int>  $targetIds
     * @param  array<int>  $batchBookingIds
     * @return array{restorable: array<int, array{booking_id: int, booking: BookingRequest, snapshot: array<string, mixed>, placement: array<string, mixed>}>, blockers: array<int, array<string, mixed>>}
     */
    private function analyzeRestorations(
        array $targetMoves,
        EloquentCollection $bookings,
        array $targetIds,
        array $batchBookingIds,
    ): array {
        $eligible = [];
        $blockers = [];
        foreach ($targetMoves as $move) {
            $bookingId = (int) $move['booking_id'];
            $booking = $bookings->get($bookingId);
            $snapshot = $move['before'] ?? null;
            if (! $booking || $booking->trashed() || ! is_array($snapshot)) {
                $this->addBlocker(
                    $blockers,
                    $bookingId,
                    $booking?->full_name,
                    'booking_unavailable',
                );

                continue;
            }

            $placement = $this->placementFromSnapshot($snapshot);
            $conflictingIds = [];
            foreach ($placement['resource_ids'] as $resourceId) {
                $conflicts = $this->availability->findConfirmedConflicts(
                    $resourceId,
                    $placement['start_date'],
                    $placement['end_date'],
                    $placement['start_time'],
                    $placement['end_time'],
                );
                foreach ($conflicts as $conflict) {
                    $conflictId = (int) $conflict->booking_id;
                    if (! in_array($conflictId, $batchBookingIds, true)) {
                        $conflictingIds[] = $conflictId;
                    }
                }
            }

            $conflictingIds = array_values(array_unique($conflictingIds));
            sort($conflictingIds);
            if ($conflictingIds !== []) {
                $this->addBlocker(
                    $blockers,
                    $bookingId,
                    $booking->full_name,
                    'original_slot_taken',
                    $conflictingIds,
                );

                continue;
            }

            $eligible[] = [
                'booking_id' => $bookingId,
                'booking' => $booking,
                'snapshot' => $snapshot,
                'placement' => $placement,
            ];
        }

        $restorable = [];
        foreach ($eligible as $candidate) {
            $overlappingIds = [];
            foreach ($restorable as $selected) {
                if ($this->planner->placementsConflict($candidate['placement'], $selected['placement'])) {
                    $overlappingIds[] = $selected['booking_id'];
                }
            }

            if ($overlappingIds !== []) {
                $this->addBlocker(
                    $blockers,
                    $candidate['booking_id'],
                    $candidate['booking']->full_name,
                    'original_slot_conflicts_with_batch_booking',
                    $overlappingIds,
                );

                continue;
            }

            $restorable[] = $candidate;
        }

        do {
            $removedIds = [];
            $restorableIds = array_column($restorable, 'booking_id');
            $remainingBatchIds = array_values(array_diff($targetIds, $restorableIds));

            foreach ($restorable as $candidate) {
                $conflictingIds = [];
                foreach ($candidate['placement']['resource_ids'] as $resourceId) {
                    $conflicts = $this->availability->findConfirmedConflicts(
                        $resourceId,
                        $candidate['placement']['start_date'],
                        $candidate['placement']['end_date'],
                        $candidate['placement']['start_time'],
                        $candidate['placement']['end_time'],
                    );
                    foreach ($conflicts as $conflict) {
                        $conflictId = (int) $conflict->booking_id;
                        if (in_array($conflictId, $remainingBatchIds, true)) {
                            $conflictingIds[] = $conflictId;
                        }
                    }
                }

                if ($conflictingIds !== []) {
                    $conflictingIds = array_values(array_unique($conflictingIds));
                    sort($conflictingIds);
                    $this->addBlocker(
                        $blockers,
                        $candidate['booking_id'],
                        $candidate['booking']->full_name,
                        'original_slot_conflicts_with_current_batch_booking',
                        $conflictingIds,
                    );
                    $removedIds[] = $candidate['booking_id'];
                }
            }

            if ($removedIds !== []) {
                $restorable = array_values(array_filter(
                    $restorable,
                    fn (array $candidate): bool => ! in_array($candidate['booking_id'], $removedIds, true),
                ));
            }
        } while ($removedIds !== []);

        return [
            'restorable' => $restorable,
            'blockers' => $blockers,
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array{resource_ids: array<int>, start_date: string, end_date: string, start_time: ?string, end_time: ?string}
     */
    private function placementFromSnapshot(array $snapshot): array
    {
        $resourceIds = array_values(array_unique(array_map(
            'intval',
            $snapshot['resource_ids'] ?? [(int) ($snapshot['resource_id'] ?? 0)],
        )));
        sort($resourceIds);

        return [
            'resource_ids' => $resourceIds,
            'start_date' => (string) $snapshot['start_date'],
            'end_date' => (string) $snapshot['end_date'],
            'start_time' => $snapshot['start_time'] ?? null,
            'end_time' => $snapshot['end_time'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $batch
     * @param  array<int, array<string, mixed>>  $moves
     * @return array<int>
     */
    private function resourceIdsToLock(object $batch, array $moves): array
    {
        $resourceIds = json_decode($batch->resource_ids, true, flags: JSON_THROW_ON_ERROR);
        foreach ($moves as $move) {
            foreach (['before', 'after'] as $snapshotKey) {
                $snapshot = $move[$snapshotKey] ?? [];
                $resourceIds = [...$resourceIds, ...($snapshot['resource_ids'] ?? [])];
                if (isset($snapshot['resource_id'])) {
                    $resourceIds[] = (int) $snapshot['resource_id'];
                }
            }

            if (isset($move['resource_id'])) {
                $resourceIds[] = (int) $move['resource_id'];
            }
        }

        $resourceIds = array_values(array_unique(array_map('intval', $resourceIds)));
        sort($resourceIds);

        return $resourceIds;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function templateScheduleMatches(
        SpecialEventTemplate $template,
        array $attributes,
    ): bool {
        $resourceIds = array_values(array_unique(array_map('intval', $template->resource_ids ?? [])));
        $expectedResourceIds = array_values(array_unique(array_map(
            'intval',
            $attributes['resource_ids'] ?? [],
        )));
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
     * @param  array<string, mixed>  $schedule
     * @param  array<int>  $preservedBookingIds
     */
    private function removeUpcomingAnnualReservations(
        SpecialEventTemplate $template,
        array $schedule,
        array $preservedBookingIds,
    ): void {
        $today = Carbon::now('Asia/Manila')->toDateString();
        $scheduleStart = (int) $schedule['start_month'] * 100 + (int) $schedule['start_day'];
        $scheduleEnd = (int) $schedule['end_month'] * 100 + (int) $schedule['end_day'];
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
                $scheduleStart,
                $scheduleEnd,
            ): bool {
                if (in_array((int) $booking->booking_id, $preservedBookingIds, true)) {
                    return false;
                }

                $date = Carbon::parse($booking->start_date);
                $monthDay = $date->month * 100 + $date->day;

                return $date->year >= (int) $schedule['start_year']
                    && $monthDay >= $scheduleStart
                    && $monthDay <= $scheduleEnd;
            })
            ->pluck('booking_id')
            ->map(fn ($bookingId): int => (int) $bookingId)
            ->all();

        if ($obsoleteBookingIds !== []) {
            DB::table('booking_request')->whereIn('booking_id', $obsoleteBookingIds)->delete();
        }
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function restoreBooking(BookingRequest $booking, array $snapshot): void
    {
        $vehicleIds = $snapshot['vehicle_ids'] ?? null;
        if (is_array($vehicleIds)) {
            $rates = $snapshot['vehicle_rates'] ?? [];
            $syncValues = [];
            foreach ($vehicleIds as $vehicleId) {
                $vehicleId = (int) $vehicleId;
                $syncValues[$vehicleId] = [
                    'price_per_hour' => $rates[$vehicleId] ?? null,
                ];
            }
            $booking->vehicles()->sync($syncValues);
        }

        $facilityIds = $snapshot['facility_ids'] ?? null;
        if (is_array($facilityIds)) {
            $rates = $snapshot['facility_rates'] ?? [];
            $syncValues = [];
            foreach ($facilityIds as $facilityId) {
                $facilityId = (int) $facilityId;
                $syncValues[$facilityId] = [
                    'price_per_day' => $rates[$facilityId] ?? null,
                ];
            }
            $booking->facilities()->sync($syncValues);
        }

        $booking->forceFill([
            'resource_id' => (int) $snapshot['resource_id'],
            'start_date' => $snapshot['start_date'],
            'end_date' => $snapshot['end_date'],
            'start_time' => $snapshot['start_time'],
            'end_time' => $snapshot['end_time'],
            'status' => $snapshot['status'],
            'priority_decision' => $snapshot['priority_decision'] ?? null,
            'priority_tier' => $snapshot['priority_tier'] ?? $booking->priority_tier,
            'cancellation_reason' => $snapshot['cancellation_reason'] ?? null,
            'reminder_sent_at' => $snapshot['reminder_sent_at'] ?? null,
            'reminder_sms_sent_at' => $snapshot['reminder_sms_sent_at'] ?? null,
        ])->save();
    }

    /**
     * @param  array<int, array<string, mixed>>  $blockers
     * @param  array<int>  $conflictingIds
     */
    private function addBlocker(
        array &$blockers,
        int $bookingId,
        ?string $bookingName,
        string $reason,
        array $conflictingIds = [],
    ): void {
        $existing = $blockers[$bookingId] ?? [
            'booking_id' => $bookingId,
            'booking_name' => $bookingName ?: "Booking #{$bookingId}",
            'reason' => $reason,
            'conflicting_booking_ids' => [],
        ];
        $existing['conflicting_booking_ids'] = array_values(array_unique([
            ...$existing['conflicting_booking_ids'],
            ...$conflictingIds,
        ]));
        sort($existing['conflicting_booking_ids']);
        $blockers[$bookingId] = $existing;
    }

    private function notifyRequester(BookingRequest $booking, string $message): void
    {
        Notification::create([
            'booking_id' => $booking->booking_id,
            'user_id' => $booking->user_id,
            'type' => 'BOOKING_RESTORED',
            'title' => 'Booking restored',
            'message' => $message,
            'is_read' => false,
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array<int, array{booking_id: int, message: string}>  $emailNotifications
     */
    private function sendEmails(array $emailNotifications): void
    {
        foreach ($emailNotifications as $notification) {
            $booking = BookingRequest::query()
                ->with(['user', 'resource', 'vehicles', 'facilities'])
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
                    ->send(new BookingPriorityEventUpdate($booking, $notification['message'], false));
            } catch (\Throwable $exception) {
                Log::error('Failed to send priority-event undo email.', [
                    'booking_id' => $booking->booking_id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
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
}
