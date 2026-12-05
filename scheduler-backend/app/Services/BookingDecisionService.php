<?php

namespace App\Services;

use App\Mail\BookingApproved;
use App\Mail\BookingRejected;
use App\Models\BookingRequest;
use App\Models\Notification;
use App\Models\Resource;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

class BookingDecisionService
{
    public function windowSeconds(): int
    {
        if (
            ! Schema::hasTable('system_settings')
            || ! Schema::hasTable('booking_request')
            || ! Schema::hasColumns('booking_request', [
                'decision_at',
                'cancellation_reason',
                'resolution_suggestions',
            ])
        ) {
            return 0;
        }

        $value = DB::table('system_settings')
            ->where('key', 'booking_decision_window_seconds')
            ->value('value');

        return $value === null ? 30 : (int) $value;
    }

    public function decisionAtFor(BookingRequest $booking, int $windowSeconds): Carbon
    {
        $overlaps = $this->overlappingProcessingBookings($booking);
        $firstDeadline = $overlaps
            ->pluck('decision_at')
            ->filter()
            ->map(fn ($deadline) => Carbon::parse($deadline))
            ->sort()
            ->first();

        return $firstDeadline
            ? Carbon::parse($firstDeadline)
            : Carbon::parse($booking->created_at)->addSeconds($windowSeconds);
    }

    public function resolveDueGroups(?array $resourceIds = null): int
    {
        if (
            ! Schema::hasTable('booking_request')
            || ! Schema::hasColumns('booking_request', [
                'decision_at',
                'cancellation_reason',
                'resolution_suggestions',
            ])
        ) {
            return 0;
        }

        $dueBookings = BookingRequest::query()
            ->where('status', 'processing')
            ->whereNotNull('decision_at')
            ->where('decision_at', '<=', now())
            ->when($resourceIds !== null, function ($query) use ($resourceIds) {
                $query->where(function ($resources) use ($resourceIds) {
                    $resources->whereIn('resource_id', $resourceIds)
                        ->orWhereHas('vehicles', fn ($vehicles) => $vehicles
                            ->whereIn('resources.resource_id', $resourceIds))
                        ->orWhereHas('facilities', fn ($facilities) => $facilities
                            ->whereIn('resources.resource_id', $resourceIds));
                });
            })
            ->orderBy('decision_at')
            ->orderBy('created_at')
            ->orderBy('booking_id')
            ->pluck('booking_id');

        $resolved = 0;
        foreach ($dueBookings as $bookingId) {
            $resolved += $this->resolveDueGroup((int) $bookingId);
        }

        return $resolved;
    }

    private function resolveDueGroup(int $bookingId): int
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $result = DB::transaction(function () use ($bookingId) {
                $seed = BookingRequest::query()
                    ->where('booking_id', $bookingId)
                    ->where('status', 'processing')
                    ->whereNotNull('decision_at')
                    ->where('decision_at', '<=', now())
                    ->with(['vehicles', 'facilities'])
                    ->first();
                if (! $seed) {
                    return ['retry' => false, 'decisions' => []];
                }

                $group = $this->overlapGroup($seed);
                $resourceIds = $group->flatMap(fn (BookingRequest $item) => $this->resourceIds($item))
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();
                if ($resourceIds === []) {
                    return ['retry' => false, 'decisions' => []];
                }

                Resource::withTrashed()
                    ->whereIn('resource_id', $resourceIds)
                    ->orderBy('resource_id')
                    ->lockForUpdate()
                    ->get();

                $seed = BookingRequest::query()
                    ->where('booking_id', $bookingId)
                    ->where('status', 'processing')
                    ->whereNotNull('decision_at')
                    ->where('decision_at', '<=', now())
                    ->with('vehicles')
                    ->lockForUpdate()
                    ->first();
                if (! $seed) {
                    return ['retry' => false, 'decisions' => []];
                }

                $group = $this->overlapGroup($seed);
                $expandedResourceIds = $group
                    ->flatMap(fn (BookingRequest $item) => $this->resourceIds($item))
                    ->unique()
                    ->all();
                if (array_diff($expandedResourceIds, $resourceIds) !== []) {
                    return ['retry' => true, 'decisions' => []];
                }

                $groupIds = $group->pluck('booking_id')->all();
                $lockedGroup = BookingRequest::query()
                    ->whereIn('booking_id', $groupIds)
                    ->where('status', 'processing')
                    ->with(['user', 'resource', 'vehicles', 'facilities'])
                    ->orderBy('booking_id')
                    ->lockForUpdate()
                    ->get();
                $ordered = $lockedGroup->sort(function (BookingRequest $left, BookingRequest $right): int {
                    return ((int) $left->priority_tier <=> (int) $right->priority_tier)
                        ?: (Carbon::parse($left->created_at)->getTimestamp() <=> Carbon::parse($right->created_at)->getTimestamp())
                        ?: ((int) $left->booking_id <=> (int) $right->booking_id);
                });

                $decisions = [];
                $availability = app(BookingAvailabilityService::class);
                foreach ($ordered as $booking) {
                    $bookingResources = $this->resourceIds($booking);
                    $restriction = null;
                    foreach ($bookingResources as $resourceId) {
                        $resource = Resource::withTrashed()->find($resourceId);
                        if (! $resource || $resource->status !== 'available') {
                            $restriction = ['reason' => 'resource_unavailable', 'message' => 'The requested resource is no longer available.'];
                            break;
                        }
                        $restriction = $availability->scheduleRestriction(
                            $resource,
                            Carbon::parse($booking->start_date)->toDateString(),
                            Carbon::parse($booking->end_date)->toDateString(),
                            $booking->start_time,
                            $booking->end_time
                        );
                        if ($restriction) {
                            break;
                        }
                    }

                    $conflicts = collect();
                    if (! $restriction) {
                        foreach ($bookingResources as $resourceId) {
                            $conflicts = $conflicts->merge($availability->findConfirmedConflicts(
                                $resourceId,
                                Carbon::parse($booking->start_date)->toDateString(),
                                Carbon::parse($booking->end_date)->toDateString(),
                                $booking->start_time,
                                $booking->end_time,
                                $booking->booking_id
                            ));
                        }
                        $conflicts = $conflicts->unique('booking_id')->values();
                    }

                    if ($conflicts->isEmpty() && ! $restriction) {
                        $booking->update([
                            'status' => 'confirmed',
                            'priority_decision' => 'confirmed_decision_window',
                            'decision_at' => null,
                        ]);
                        $this->recordDecision($booking, 'confirmed_decision_window', [
                            'priority_tier' => (int) $booking->priority_tier,
                        ]);
                        $decisions[] = ['booking' => $booking->fresh(['user', 'resource', 'vehicles', 'facilities']), 'status' => 'confirmed'];

                        continue;
                    }

                    $suggestions = app(BookingSuggestionService::class)->forBooking($booking);
                    $reason = $restriction ? $restriction['reason'] : 'lost_slot';
                    $message = $restriction
                        ? $restriction['message']
                        : 'Lost to a higher-tier request in the same decision window.';
                    $booking->update([
                        'status' => 'cancelled',
                        'priority_decision' => $reason,
                        'cancellation_reason' => $message,
                        'resolution_suggestions' => $suggestions,
                        'decision_at' => null,
                    ]);
                    $this->recordDecision($booking, $reason, [
                        'priority_tier' => (int) $booking->priority_tier,
                        'reason' => $message,
                        'suggestions' => $suggestions,
                    ]);
                    $decisions[] = [
                        'booking' => $booking->fresh(['user', 'resource', 'vehicles', 'facilities']),
                        'status' => 'cancelled',
                        'reason' => $message,
                        'suggestions' => $suggestions,
                    ];
                }

                return ['retry' => false, 'decisions' => $decisions];
            });

            if ($result['retry']) {
                continue;
            }

            $this->notifyDecisions($result['decisions']);

            return count($result['decisions']);
        }

        return 0;
    }

    private function overlapGroup(BookingRequest $seed): Collection
    {
        $group = collect([$seed]);
        $knownIds = [$seed->booking_id => true];
        $queue = collect([$seed]);

        while ($queue->isNotEmpty()) {
            $current = $queue->shift();
            foreach ($this->overlappingProcessingBookings($current) as $candidate) {
                if (isset($knownIds[$candidate->booking_id])) {
                    continue;
                }
                $knownIds[$candidate->booking_id] = true;
                $group->push($candidate);
                $queue->push($candidate);
            }
        }

        return $group;
    }

    private function overlappingProcessingBookings(BookingRequest $booking): Collection
    {
        $booking->loadMissing(['vehicles', 'facilities']);
        $resourceIds = $this->resourceIds($booking);
        if ($resourceIds === []) {
            return collect();
        }

        $candidates = BookingRequest::query()
            ->where('status', 'processing')
            ->where('booking_id', '!=', $booking->booking_id)
            ->where(function ($query) use ($resourceIds) {
                $query->whereIn('resource_id', $resourceIds)
                    ->orWhereHas('vehicles', fn ($vehicles) => $vehicles
                        ->whereIn('resources.resource_id', $resourceIds))
                    ->orWhereHas('facilities', fn ($facilities) => $facilities
                        ->whereIn('resources.resource_id', $resourceIds));
            })
            ->with(['vehicles', 'facilities'])
            ->get();
        if ($candidates->isEmpty()) {
            return $candidates;
        }

        $buffers = Resource::withTrashed()
            ->whereIn('resource_id', $resourceIds)
            ->pluck('buffer_minutes', 'resource_id');

        return $candidates->filter(function (BookingRequest $candidate) use ($booking, $resourceIds, $buffers): bool {
            $sharedResources = array_intersect($resourceIds, $this->resourceIds($candidate));
            if ($sharedResources === []) {
                return false;
            }

            $buffer = collect($sharedResources)
                ->map(fn ($resourceId) => (int) ($buffers->get($resourceId) ?? 30))
                ->max() ?? 30;
            [$bookingStart, $bookingEnd] = $this->dateTimeRange($booking);
            [$candidateStart, $candidateEnd] = $this->dateTimeRange($candidate);

            return $candidateStart->copy()->subMinutes($buffer)->lt($bookingEnd)
                && $candidateEnd->copy()->addMinutes($buffer)->gt($bookingStart);
        })->values();
    }

    private function dateTimeRange(BookingRequest $booking): array
    {
        $startDate = Carbon::parse($booking->start_date)->toDateString();
        $endDate = Carbon::parse($booking->end_date)->toDateString();
        if (! $booking->start_time || ! $booking->end_time) {
            return [Carbon::parse($startDate)->startOfDay(), Carbon::parse($endDate)->endOfDay()];
        }

        return [
            Carbon::parse($startDate.' '.$booking->start_time),
            Carbon::parse($endDate.' '.$booking->end_time),
        ];
    }

    private function resourceIds(BookingRequest $booking): array
    {
        $booking->loadMissing(['vehicles', 'facilities']);
        $ids = $booking->requestedResourceIds();

        return array_values(array_unique($ids === [] ? [(int) $booking->resource_id] : $ids));
    }

    private function recordDecision(BookingRequest $booking, string $decision, array $details): void
    {
        app(BookingPriorityService::class)->recordDecision($booking, $decision, null, $details);
    }

    private function notifyDecisions(array $decisions): void
    {
        foreach ($decisions as $decision) {
            /** @var BookingRequest $booking */
            $booking = $decision['booking'];
            $user = $booking->user;
            if (! $user) {
                continue;
            }

            $resourceNames = $booking->requestedResources()->pluck('name')->all();
            $resourceName = implode(', ', $resourceNames) ?: ($booking->resource?->name ?? 'Unknown Resource');
            $isConfirmed = $decision['status'] === 'confirmed';
            $reason = $decision['reason'] ?? null;
            $suggestions = $decision['suggestions'] ?? [];
            $message = $isConfirmed
                ? "Your booking for '{$resourceName}' has been confirmed."
                : ($reason ?: 'Your booking could not be confirmed.');
            if (! $isConfirmed && ! empty($suggestions['recommendations'])) {
                $labels = array_map(
                    fn (array $item) => $item['label'] ?? 'an available alternative',
                    $suggestions['recommendations']
                );
                $message .= ' Suggested alternatives: '.implode('; ', array_unique($labels)).'.';
            }

            Notification::create([
                'booking_id' => $booking->booking_id,
                'user_id' => $user->user_id,
                'type' => $isConfirmed ? 'BOOKING_CONFIRMED' : 'BOOKING_REJECTED',
                'title' => $isConfirmed ? 'Booking Confirmed' : 'Booking Request Update',
                'message' => $message,
                'is_read' => false,
                'created_at' => now(),
            ]);

            $email = $booking->email ?: $user->email;
            if (! $email || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            try {
                if ($isConfirmed) {
                    Mail::mailer('brevo')->to($email)->send(new BookingApproved($booking, $user));
                } else {
                    Mail::mailer('brevo')->to($email)->send(new BookingRejected($booking, $user, $message));
                }
            } catch (\Throwable $exception) {
                Log::error('Failed to send booking decision email.', [
                    'booking_id' => $booking->booking_id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }
}
