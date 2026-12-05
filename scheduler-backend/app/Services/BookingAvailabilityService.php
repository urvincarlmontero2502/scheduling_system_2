<?php

namespace App\Services;

use App\Models\BookingRequest;
use App\Models\Resource;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class BookingAvailabilityService
{
    public function findConfirmedConflict(
        int $resourceId,
        string $startDate,
        string $endDate,
        ?string $startTime,
        ?string $endTime,
        ?int $excludeBookingId = null,
        ?int $bufferMinutes = null,
    ): ?BookingRequest {
        $resource = Resource::withTrashed()->find($resourceId);
        if (! $resource) {
            return null;
        }

        $bufferMinutes ??= (int) ($resource->buffer_minutes ?? 30);
        $bufferDays = intdiv($bufferMinutes, 1440) + ($bufferMinutes > 0 ? 1 : 0);
        [$requestedStart, $requestedEnd] = $this->dateTimeRange(
            $startDate,
            $endDate,
            $startTime,
            $endTime
        );

        $candidates = BookingRequest::query()
            ->where('status', 'confirmed')
            ->where(function ($query) use ($resourceId) {
                $query->where('resource_id', $resourceId)
                    ->orWhereHas('vehicles', fn ($vehicles) => $vehicles
                        ->where('resources.resource_id', $resourceId))
                    ->orWhereHas('facilities', fn ($facilities) => $facilities
                        ->where('resources.resource_id', $resourceId));
            })
            ->whereDate('start_date', '<=', Carbon::parse($endDate)->addDays($bufferDays)->toDateString())
            ->whereDate('end_date', '>=', Carbon::parse($startDate)->subDays($bufferDays)->toDateString())
            ->when(
                $excludeBookingId !== null,
                fn ($query) => $query->where('booking_id', '!=', $excludeBookingId)
            )
            ->orderBy('start_date')
            ->orderBy('start_time')
            ->get();

        foreach ($candidates as $booking) {
            [$existingStart, $existingEnd] = $this->dateTimeRange(
                Carbon::parse($booking->start_date)->toDateString(),
                Carbon::parse($booking->end_date)->toDateString(),
                $booking->start_time,
                $booking->end_time
            );

            if (
                $existingStart->copy()->subMinutes($bufferMinutes)->lt($requestedEnd) &&
                $existingEnd->copy()->addMinutes($bufferMinutes)->gt($requestedStart)
            ) {
                return $booking;
            }
        }

        return null;
    }

    /**
     * Return every confirmed booking that overlaps the requested interval.
     *
     * @return Collection<int, BookingRequest>
     */
    public function findConfirmedConflicts(
        int $resourceId,
        string $startDate,
        string $endDate,
        ?string $startTime,
        ?string $endTime,
        ?int $excludeBookingId = null,
        ?int $bufferMinutes = null,
    ): Collection {
        $resource = Resource::withTrashed()->find($resourceId);
        if (! $resource) {
            return collect();
        }

        $bufferMinutes ??= (int) ($resource->buffer_minutes ?? 30);
        $bufferDays = intdiv($bufferMinutes, 1440) + ($bufferMinutes > 0 ? 1 : 0);
        [$requestedStart, $requestedEnd] = $this->dateTimeRange(
            $startDate,
            $endDate,
            $startTime,
            $endTime
        );

        $candidates = BookingRequest::query()
            ->where('status', 'confirmed')
            ->where(function ($query) use ($resourceId) {
                $query->where('resource_id', $resourceId)
                    ->orWhereHas('vehicles', fn ($vehicles) => $vehicles
                        ->where('resources.resource_id', $resourceId))
                    ->orWhereHas('facilities', fn ($facilities) => $facilities
                        ->where('resources.resource_id', $resourceId));
            })
            ->whereDate('start_date', '<=', Carbon::parse($endDate)->addDays($bufferDays)->toDateString())
            ->whereDate('end_date', '>=', Carbon::parse($startDate)->subDays($bufferDays)->toDateString())
            ->when(
                $excludeBookingId !== null,
                fn ($query) => $query->where('booking_id', '!=', $excludeBookingId)
            )
            ->orderBy('start_date')
            ->orderBy('start_time')
            ->get();

        return $candidates->filter(function (BookingRequest $booking) use ($requestedStart, $requestedEnd, $bufferMinutes): bool {
            [$existingStart, $existingEnd] = $this->dateTimeRange(
                Carbon::parse($booking->start_date)->toDateString(),
                Carbon::parse($booking->end_date)->toDateString(),
                $booking->start_time,
                $booking->end_time
            );

            return $existingStart->copy()->subMinutes($bufferMinutes)->lt($requestedEnd)
                && $existingEnd->copy()->addMinutes($bufferMinutes)->gt($requestedStart);
        })->unique('booking_id')->values();
    }

    /**
     * Return the first schedule restriction that prevents a booking.
     *
     * @return array{reason: string, message: string}|null
     */
    public function scheduleRestriction(
        Resource $resource,
        string $startDate,
        string $endDate,
        ?string $startTime,
        ?string $endTime,
    ): ?array {
        $blockedPeriodRestriction = $this->blockedPeriodRestriction($resource, $startDate, $endDate);
        if ($blockedPeriodRestriction !== null) {
            return $blockedPeriodRestriction;
        }

        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();
        $hasTimes = $startTime !== null && $endTime !== null;

        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            $hours = $this->operatingHoursFor($resource, $date);
            if ($hours === null) {
                return [
                    'reason' => 'outside_operating_hours',
                    'message' => 'The resource is closed on one or more selected dates.',
                ];
            }

            $open = $this->minutesSinceMidnight($hours['open']);
            $close = $this->minutesSinceMidnight($hours['close']);
            $requestedStart = $hasTimes && $date->isSameDay($start)
                ? $this->minutesSinceMidnight($startTime)
                : $open;
            $requestedEnd = $hasTimes && $date->isSameDay($end)
                ? $this->minutesSinceMidnight($endTime)
                : $close;

            if ($requestedStart < $open || $requestedEnd > $close || $requestedEnd <= $requestedStart) {
                return [
                    'reason' => 'outside_operating_hours',
                    'message' => "Bookings must fit within this resource's operating hours.",
                ];
            }
        }

        return null;
    }

    /**
     * Return a blocked-date restriction without applying operating hours.
     *
     * @return array{reason: string, message: string}|null
     */
    public function blockedPeriodRestriction(
        Resource $resource,
        string $startDate,
        string $endDate,
    ): ?array {
        if (! Schema::hasTable('resource_blocked_periods')) {
            return null;
        }

        $blocked = $resource->blockedPeriods()
            ->whereDate('start_date', '<=', $endDate)
            ->whereDate('end_date', '>=', $startDate)
            ->first();

        if (! $blocked) {
            return null;
        }

        return [
            'reason' => 'blocked_date',
            'message' => $blocked->reason
                ? "The resource is unavailable during the selected dates: {$blocked->reason}"
                : 'The resource is unavailable during the selected dates.',
        ];
    }

    /**
     * Return the operating window for a day; unset days use the 08:00–18:00 default.
     *
     * @return array{open: string, close: string}|null
     */
    public function operatingHoursFor(Resource $resource, Carbon $date): ?array
    {
        $hours = $resource->operating_hours ?? [];
        $day = strtolower($date->format('l'));
        $window = array_key_exists($day, $hours)
            ? $hours[$day]
            : ['open' => '08:00', 'close' => '18:00'];

        if (
            $window === null ||
            $window === false ||
            (is_array($window) && ($window['closed'] ?? false))
        ) {
            return null;
        }

        if (! is_array($window) || ! isset($window['open'], $window['close'])) {
            return ['open' => '08:00', 'close' => '18:00'];
        }

        return [
            'open' => substr((string) $window['open'], 0, 5),
            'close' => substr((string) $window['close'], 0, 5),
        ];
    }

    private function dateTimeRange(
        string $startDate,
        string $endDate,
        ?string $startTime,
        ?string $endTime,
    ): array {
        $startDay = Carbon::parse($startDate)->startOfDay();
        $endDay = Carbon::parse($endDate)->startOfDay();

        if (! $startTime || ! $endTime) {
            return [$startDay, $endDay->endOfDay()];
        }

        return [
            Carbon::parse($startDate.' '.$startTime),
            Carbon::parse($endDate.' '.$endTime),
        ];
    }

    private function minutesSinceMidnight(string $time): int
    {
        [$hours, $minutes] = array_map('intval', explode(':', substr($time, 0, 5)));

        return ($hours * 60) + $minutes;
    }
}
