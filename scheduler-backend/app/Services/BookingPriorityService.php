<?php

namespace App\Services;

use App\Models\BookingPriorityAudit;
use App\Models\BookingRequest;
use App\Models\PriorityCategory;
use App\Models\User;

class BookingPriorityService
{
    private const FALLBACK_CATEGORY_SLUGS = [
        'facility' => 'personal-other',
        'vehicle' => 'personal-other-vehicle',
    ];

    public function recordDecision(
        BookingRequest $booking,
        string $decision,
        ?User $actor = null,
        array $details = [],
    ): BookingPriorityAudit {
        $booking->loadMissing(['priorityCategory', 'resource', 'vehicles']);
        $resourceType = $this->resourceTypeForBooking($booking);
        $category = $booking->priorityCategory;
        if (! $category || $category->applies_to !== $resourceType) {
            $category = $this->fallbackCategoryForType($resourceType);
        }

        return BookingPriorityAudit::create([
            'booking_id' => $booking->booking_id,
            'user_id' => $booking->user_id,
            'priority_category_id' => $category->id,
            'actor_user_id' => $actor?->user_id,
            'decision' => $decision,
            'details' => $details,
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
}
