<?php

namespace App\Services;

use App\Models\BookingPriorityAudit;
use App\Models\BookingRequest;
use App\Models\Notification;
use App\Models\PriorityCategory;
use App\Models\Resource;
use App\Models\User;
use App\Models\UserPriorityReviewFlag;
use Carbon\Carbon;

class BookingPriorityService
{
    private const UNVERIFIED_FLAG_THRESHOLD = 3;

    private const UNVERIFIED_FLAG_DAYS = 90;

    private const FALLBACK_CATEGORY_SLUGS = [
        'facility' => 'personal-other',
        'vehicle' => 'personal-other-vehicle-use',
    ];

    public function scoreFor(PriorityCategory $category): int
    {
        return $category->weight;
    }

    public function recordDecision(
        BookingRequest $booking,
        string $decision,
        ?User $actor = null,
        array $details = [],
    ): BookingPriorityAudit {
        $booking->loadMissing(['priorityCategory', 'resource', 'vehicles']);
        $category = $booking->priorityCategory
            ?? $this->fallbackCategoryForType($this->resourceTypeForBooking($booking));

        return BookingPriorityAudit::create([
            'booking_id' => $booking->booking_id,
            'user_id' => $booking->user_id,
            'priority_category_id' => $category->id,
            'actor_user_id' => $actor?->user_id,
            'document_status' => $booking->priority_document_status,
            'decision' => $decision,
            'details' => $details,
            'created_at' => now(),
        ]);
    }

    public function recordRejectedDocument(BookingRequest $booking, User $admin, ?string $remarks): void
    {
        $audit = $this->recordDecision($booking, 'document_rejected', $admin, [
            'remarks' => $remarks,
        ]);

        $this->flagIfNeeded($booking->user, $booking->priorityCategory, $audit->created_at);
    }

    public function flagIfNeeded(
        User $user,
        PriorityCategory $category,
        ?Carbon $failureAt = null,
    ): ?UserPriorityReviewFlag {
        if ($category->tier > 2) {
            return null;
        }

        if (UserPriorityReviewFlag::query()
            ->where('user_id', $user->user_id)
            ->whereNull('cleared_at')
            ->exists()) {
            return null;
        }

        $lastClearedAt = UserPriorityReviewFlag::query()
            ->where('user_id', $user->user_id)
            ->whereNotNull('cleared_at')
            ->max('cleared_at');
        $windowStartedAt = Carbon::now()->subDays(self::UNVERIFIED_FLAG_DAYS);

        if ($lastClearedAt && Carbon::parse($lastClearedAt)->greaterThan($windowStartedAt)) {
            $windowStartedAt = Carbon::parse($lastClearedAt);
        }

        $failures = BookingPriorityAudit::query()
            ->where('user_id', $user->user_id)
            ->whereIn('document_status', ['not_uploaded', 'rejected'])
            ->where('created_at', '>=', $windowStartedAt)
            ->whereHas('category', fn ($query) => $query->where('tier', '<=', 2))
            ->count();

        if ($failures < self::UNVERIFIED_FLAG_THRESHOLD) {
            return null;
        }

        $flag = UserPriorityReviewFlag::create([
            'user_id' => $user->user_id,
            'failure_count' => $failures,
            'window_started_at' => $windowStartedAt,
            'flagged_at' => $failureAt ?? now(),
        ]);

        foreach (User::query()->where('role', 'admin')->get() as $admin) {
            Notification::create([
                'booking_id' => null,
                'user_id' => $admin->user_id,
                'type' => 'PRIORITY_REVIEW_FLAG',
                'title' => 'Priority category review required',
                'message' => "{$user->full_name} has {$failures} high-tier booking selections with missing or rejected documents in the last 90 days.",
                'is_read' => false,
                'created_at' => now(),
            ]);
        }

        return $flag;
    }

    public function clearFlag(UserPriorityReviewFlag $flag, User $admin, ?string $reason = null): void
    {
        $flag->update([
            'cleared_by' => $admin->user_id,
            'cleared_at' => now(),
            'clear_reason' => $reason,
        ]);

        $category = BookingPriorityAudit::query()
            ->where('user_id', $flag->user_id)
            ->latest('id')
            ->first()
            ?->category ?? $this->fallbackCategoryForType('facility');

        BookingPriorityAudit::create([
            'booking_id' => null,
            'user_id' => $flag->user_id,
            'priority_category_id' => $category->id,
            'actor_user_id' => $admin->user_id,
            'document_status' => 'not_required',
            'decision' => 'review_flag_cleared',
            'details' => [
                'flag_id' => $flag->id,
                'reason' => $reason,
            ],
            'created_at' => now(),
        ]);
    }

    private function fallbackCategoryForType(string $resourceType): PriorityCategory
    {
        $slug = self::FALLBACK_CATEGORY_SLUGS[$resourceType]
            ?? throw new \InvalidArgumentException("Unsupported resource type: {$resourceType}");

        return PriorityCategory::query()
            ->where('applies_to', $resourceType)
            ->where('slug', $slug)
            ->firstOrFail();
    }

    private function resourceTypeForBooking(BookingRequest $booking): string
    {
        return $booking->vehicles->isNotEmpty()
            || strtolower((string) $booking->resource?->type) === 'vehicle'
                ? 'vehicle'
                : 'facility';
    }

    public function recalculateCategory(PriorityCategory $category): void
    {
        BookingRequest::query()
            ->where('priority_category_id', $category->id)
            ->with('priorityCategory')
            ->orderBy('booking_id')
            ->chunkById(100, function ($bookings): void {
                foreach ($bookings as $booking) {
                    $booking->update([
                        'priority_score' => $this->scoreFor($booking->priorityCategory),
                    ]);
                }
            }, 'booking_id');
    }

    public function recalculateAll(): void
    {
        BookingRequest::query()
            ->whereNotNull('priority_category_id')
            ->with('priorityCategory')
            ->orderBy('booking_id')
            ->chunkById(100, function ($bookings): void {
                foreach ($bookings as $booking) {
                    if (! $booking->priorityCategory) {
                        continue;
                    }

                    $booking->update([
                        'priority_score' => $this->scoreFor($booking->priorityCategory),
                    ]);
                }
            }, 'booking_id');
    }

    /**
     * Confirm a booking only when its category outranks every confirmed conflict.
     *
     * @return array{confirmed: bool, decision: string, message: string, alternatives: array, displaced_ids: array}
     */
    public function resolveHigherTierBooking(
        BookingRequest $booking,
        User $actor,
        bool $sendConfirmationNotification = true,
    ): array {
        $booking->loadMissing(['priorityCategory', 'user', 'resource', 'vehicles']);
        $category = $booking->priorityCategory;
        if (! $category) {
            return [
                'confirmed' => false,
                'decision' => 'higher_tier_conflict_unresolved',
                'message' => 'The booking has no active purpose category for priority comparison.',
                'alternatives' => $this->scheduleAlternativesFor($booking),
                'displaced_ids' => [],
            ];
        }

        $resourceIds = $booking->vehicles->pluck('resource_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if ($resourceIds === []) {
            $resourceIds = $booking->resource_id ? [(int) $booking->resource_id] : [];
        }

        $resources = Resource::query()
            ->whereIn('resource_id', $resourceIds)
            ->orderBy('resource_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('resource_id');

        if ($resourceIds === [] || $resources->count() !== count($resourceIds)) {
            return [
                'confirmed' => false,
                'decision' => 'higher_tier_conflict_unresolved',
                'message' => 'The requested resource is no longer available.',
                'alternatives' => $this->scheduleAlternativesFor($booking),
                'displaced_ids' => [],
            ];
        }

        $availability = app(BookingAvailabilityService::class);
        foreach ($resources as $resource) {
            if ($resource->status !== 'available') {
                return [
                    'confirmed' => false,
                    'decision' => 'higher_tier_conflict_unresolved',
                    'message' => 'The resource is no longer available for booking.',
                    'alternatives' => $this->scheduleAlternativesFor($booking),
                    'displaced_ids' => [],
                ];
            }

            $restriction = $availability->scheduleRestriction(
                $resource,
                Carbon::parse($booking->start_date)->toDateString(),
                Carbon::parse($booking->end_date)->toDateString(),
                $booking->start_time,
                $booking->end_time
            );
            if ($restriction) {
                return [
                    'confirmed' => false,
                    'decision' => 'higher_tier_conflict_unresolved',
                    'message' => $restriction['message'],
                    'alternatives' => $this->scheduleAlternativesFor($booking),
                    'displaced_ids' => [],
                ];
            }
        }

        $conflicts = collect();
        foreach ($resourceIds as $resourceId) {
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

        if ($conflicts->isNotEmpty()) {
            $requestedStart = Carbon::parse(
                Carbon::parse($booking->start_date)->toDateString().' '.($booking->start_time ?: '00:00:00'),
                'Asia/Manila'
            );
            if (
                $requestedStart->lessThanOrEqualTo(Carbon::now('Asia/Manila')->addHours(24)) &&
                $category->tier !== 1
            ) {
                return [
                    'confirmed' => false,
                    'decision' => 'higher_tier_conflict_unresolved',
                    'message' => 'Only Tier 1 categories may displace a booking that starts within 24 hours.',
                    'alternatives' => $this->scheduleAlternativesFor($booking),
                    'displaced_ids' => [],
                ];
            }

            $conflicts->each(fn (BookingRequest $conflict) => $conflict->loadMissing('priorityCategory'));
            $cannotDisplace = $conflicts->first(function (BookingRequest $conflict) use ($category): bool {
                $existingTier = $conflict->priorityCategory?->tier ?? 4;

                return $category->tier >= $existingTier;
            });

            if ($cannotDisplace) {
                return [
                    'confirmed' => false,
                    'decision' => 'higher_tier_conflict_unresolved',
                    'message' => 'A conflicting booking has an equal or higher purpose-category tier.',
                    'alternatives' => $this->scheduleAlternativesFor($booking),
                    'displaced_ids' => [],
                ];
            }
        }

        $displacedIds = [];
        foreach ($conflicts as $conflict) {
            $alternatives = $this->scheduleAlternativesFor($conflict);
            $conflict->update([
                'status' => 'pending',
                'priority_decision' => 'displaced_by_higher_tier_booking',
            ]);
            $displacedIds[] = $conflict->booking_id;
            $this->recordDecision($conflict, 'displaced_to_pending', $actor, [
                'by_booking_id' => $booking->booking_id,
                'schedule_alternatives' => $alternatives,
            ]);
            Notification::create([
                'booking_id' => $conflict->booking_id,
                'user_id' => $conflict->user_id,
                'type' => 'BOOKING_DISPLACED_BY_PRIORITY',
                'title' => 'Booking moved to pending',
                'message' => 'A booking with a higher purpose-category tier needs this time slot. Your booking is now pending; review the suggested alternative dates in your booking details.',
                'is_read' => false,
                'created_at' => now(),
            ]);
        }

        $booking->update([
            'status' => 'confirmed',
            'priority_decision' => $displacedIds === []
                ? 'higher_tier_confirmed'
                : 'higher_tier_priority_bump',
        ]);
        $this->recordDecision($booking, $displacedIds === [] ? 'higher_tier_confirmed' : 'higher_tier_priority_bump', $actor, [
            'displaced_booking_ids' => $displacedIds,
        ]);

        if ($sendConfirmationNotification && $booking->user && $booking->wasChanged('status')) {
            Notification::create([
                'booking_id' => $booking->booking_id,
                'user_id' => $booking->user_id,
                'type' => 'BOOKING_CONFIRMED',
                'title' => 'Booking confirmed by purpose-category priority',
                'message' => 'Your booking was confirmed because its purpose category has a higher tier.',
                'is_read' => false,
                'created_at' => now(),
            ]);
        }

        return [
            'confirmed' => true,
            'decision' => $booking->priority_decision,
            'message' => $displacedIds === []
                ? 'Booking confirmed by purpose-category tier.'
                : 'Booking confirmed by purpose-category tier; lower-tier confirmed bookings were moved to pending.',
            'alternatives' => [],
            'displaced_ids' => $displacedIds,
        ];
    }

    /**
     * @return array<int, array{start_date: string, end_date: string, start_time: ?string, end_time: ?string}>
     */
    public function scheduleAlternativesFor(BookingRequest $booking): array
    {
        $resourceIds = $booking->vehicles->pluck('resource_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if ($resourceIds === []) {
            $resourceIds = $booking->resource_id ? [(int) $booking->resource_id] : [];
        }

        $resources = Resource::query()->whereIn('resource_id', $resourceIds)->get();
        if ($resourceIds === [] || $resources->count() !== count($resourceIds)) {
            return [];
        }

        $availability = app(BookingAvailabilityService::class);
        $startDate = Carbon::parse($booking->start_date)->startOfDay();
        $daySpan = $startDate->diffInDays(Carbon::parse($booking->end_date)->startOfDay());
        $alternatives = [];

        for ($offset = 1; $offset <= 30 && count($alternatives) < 5; $offset++) {
            $candidateStart = $startDate->copy()->addDays($offset);
            $candidateEnd = $candidateStart->copy()->addDays($daySpan);
            $isAvailable = true;

            foreach ($resources as $resource) {
                if (
                    $resource->status !== 'available' ||
                    $availability->scheduleRestriction(
                        $resource,
                        $candidateStart->toDateString(),
                        $candidateEnd->toDateString(),
                        $booking->start_time,
                        $booking->end_time
                    ) ||
                    $availability->findConfirmedConflict(
                        $resource->resource_id,
                        $candidateStart->toDateString(),
                        $candidateEnd->toDateString(),
                        $booking->start_time,
                        $booking->end_time
                    )
                ) {
                    $isAvailable = false;
                    break;
                }
            }

            if ($isAvailable) {
                $alternatives[] = [
                    'start_date' => $candidateStart->toDateString(),
                    'end_date' => $candidateEnd->toDateString(),
                    'start_time' => $booking->start_time,
                    'end_time' => $booking->end_time,
                ];
            }
        }

        return $alternatives;
    }
}
