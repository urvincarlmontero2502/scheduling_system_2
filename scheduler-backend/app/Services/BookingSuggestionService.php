<?php

namespace App\Services;

use App\Models\BookingRequest;
use App\Models\Resource;
use Carbon\Carbon;

class BookingSuggestionService
{
    public function forBooking(BookingRequest $booking): array
    {
        $booking->loadMissing(['resource', 'vehicles']);
        $resourceIds = $booking->vehicles->pluck('resource_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if ($resourceIds === []) {
            $resourceIds = [(int) $booking->resource_id];
        }

        $resources = Resource::withTrashed()
            ->whereIn('resource_id', $resourceIds)
            ->get()
            ->keyBy('resource_id');
        if ($resources->count() !== count($resourceIds)) {
            return ['suggestions' => [], 'alternatives' => [], 'recommendations' => []];
        }

        $suggestions = $this->timeSuggestions($resourceIds, $resources, $booking);
        $primary = $resources->get($resourceIds[0]);
        $alternatives = $this->resourceAlternatives($primary, $resourceIds, $booking);
        $recommendations = [];

        foreach ($alternatives as $alternative) {
            $recommendations[] = [
                'resource' => $alternative,
                'replaces_resource_id' => $primary->resource_id,
                'start_date' => Carbon::parse($booking->start_date)->toDateString(),
                'end_date' => Carbon::parse($booking->end_date)->toDateString(),
                'start_time' => $booking->start_time,
                'end_time' => $booking->end_time,
                'label' => 'Comparable resource, same time',
            ];
        }

        foreach ($suggestions as $suggestion) {
            $recommendations[] = [
                'resource' => [
                    'resource_id' => $primary->resource_id,
                    'name' => $primary->name,
                    'type' => $primary->type,
                    'resource_type' => $primary->resource_type,
                    'status' => $primary->status,
                ],
                'replaces_resource_id' => null,
                'start_date' => Carbon::parse($suggestion['start_time'])->toDateString(),
                'end_date' => Carbon::parse($suggestion['end_time'])->toDateString(),
                'start_time' => $booking->start_time ? Carbon::parse($suggestion['start_time'])->format('H:i') : null,
                'end_time' => $booking->end_time ? Carbon::parse($suggestion['end_time'])->format('H:i') : null,
                'label' => $suggestion['label'],
            ];
        }

        return [
            'suggestions' => $suggestions,
            'alternatives' => $alternatives,
            'recommendations' => array_slice($recommendations, 0, 5),
        ];
    }

    private function timeSuggestions(array $resourceIds, $resources, BookingRequest $booking): array
    {
        $availability = app(BookingAvailabilityService::class);
        $hasTimes = $booking->start_time !== null && $booking->end_time !== null;
        $start = $hasTimes
            ? Carbon::parse(Carbon::parse($booking->start_date)->toDateString().' '.$booking->start_time)
            : Carbon::parse($booking->start_date)->startOfDay();
        $end = $hasTimes
            ? Carbon::parse(Carbon::parse($booking->end_date)->toDateString().' '.$booking->end_time)
            : Carbon::parse($booking->end_date)->endOfDay();
        $duration = $start->diffInSeconds($end);
        if ($duration <= 0) {
            return [];
        }

        $candidateStarts = [];
        if ($hasTimes) {
            $day = $start->copy()->startOfDay();
            $requestedMinute = $start->hour * 60 + $start->minute;
            $hours = $availability->operatingHoursFor($resources->get($resourceIds[0]), $day);
            if ($hours) {
                $open = $this->minutes($hours['open']);
                $close = $this->minutes($hours['close']);
                for ($minute = $requestedMinute - 30; $minute >= $open; $minute -= 30) {
                    $candidateStarts[] = [$day->copy()->setTime(intdiv($minute, 60), $minute % 60), 'Same day, earlier slot'];
                }
                for ($minute = $requestedMinute + 30; $minute < $close; $minute += 30) {
                    $candidateStarts[] = [$day->copy()->setTime(intdiv($minute, 60), $minute % 60), 'Same day, later slot'];
                }
            }

            foreach ([-1, 1] as $offset) {
                $candidateDay = $start->copy()->startOfDay()->addDays($offset);
                $hours = $availability->operatingHoursFor($resources->get($resourceIds[0]), $candidateDay);
                if ($hours) {
                    $candidateMinute = max($this->minutes($hours['open']), min($requestedMinute, $this->minutes($hours['close']) - 1));
                    $candidateStarts[] = [
                        $candidateDay->copy()->setTime(intdiv($candidateMinute, 60), $candidateMinute % 60),
                        $offset < 0 ? 'Day before, same time slot' : 'Day after, same time slot',
                    ];
                }
            }
        } else {
            foreach ([-1, 1] as $offset) {
                $candidateStarts[] = [
                    $start->copy()->addDays($offset),
                    $offset < 0 ? 'Day before' : 'Day after',
                ];
            }
        }

        $today = now('Asia/Manila')->startOfDay();
        $suggestions = [];
        foreach ($candidateStarts as [$candidateStart, $label]) {
            if ($candidateStart->copy()->startOfDay()->lt($today)) {
                continue;
            }

            $candidateEnd = $candidateStart->copy()->addSeconds($duration);
            $startTime = $hasTimes ? $candidateStart->format('H:i:s') : null;
            $endTime = $hasTimes ? $candidateEnd->format('H:i:s') : null;
            $available = true;
            foreach ($resourceIds as $resourceId) {
                $resource = $resources->get($resourceId);
                if (
                    ! $resource ||
                    $availability->scheduleRestriction(
                        $resource,
                        $candidateStart->toDateString(),
                        $candidateEnd->toDateString(),
                        $startTime,
                        $endTime
                    ) ||
                    $availability->findConfirmedConflict(
                        $resourceId,
                        $candidateStart->toDateString(),
                        $candidateEnd->toDateString(),
                        $startTime,
                        $endTime
                    )
                ) {
                    $available = false;
                    break;
                }
            }

            if ($available) {
                $suggestions[] = [
                    'start_time' => $candidateStart->format('Y-m-d H:i:s'),
                    'end_time' => $candidateEnd->format('Y-m-d H:i:s'),
                    'label' => $label,
                ];
                if (count($suggestions) === 5) {
                    break;
                }
            }
        }

        return $suggestions;
    }

    private function resourceAlternatives(?Resource $primary, array $resourceIds, BookingRequest $booking): array
    {
        if (! $primary) {
            return [];
        }

        $availability = app(BookingAvailabilityService::class);
        $alternatives = [];
        $candidates = Resource::query()
            ->where('resource_type', $primary->resource_type)
            ->where('type', $primary->type)
            ->where('status', 'available')
            ->whereNotIn('resource_id', $resourceIds)
            ->orderBy('name')
            ->get();

        foreach ($candidates as $resource) {
            if (
                $availability->scheduleRestriction(
                    $resource,
                    Carbon::parse($booking->start_date)->toDateString(),
                    Carbon::parse($booking->end_date)->toDateString(),
                    $booking->start_time,
                    $booking->end_time
                ) ||
                $availability->findConfirmedConflict(
                    (int) $resource->resource_id,
                    Carbon::parse($booking->start_date)->toDateString(),
                    Carbon::parse($booking->end_date)->toDateString(),
                    $booking->start_time,
                    $booking->end_time,
                    null,
                    (int) ($resource->buffer_minutes ?? 30)
                )
            ) {
                continue;
            }

            $alternatives[] = [
                'resource_id' => $resource->resource_id,
                'name' => $resource->name,
                'type' => $resource->type,
                'resource_type' => $resource->resource_type,
                'status' => $resource->status,
            ];
            if (count($alternatives) === 5) {
                break;
            }
        }

        return $alternatives;
    }

    private function minutes(string $time): int
    {
        [$hours, $minutes] = array_map('intval', explode(':', substr($time, 0, 5)));

        return $hours * 60 + $minutes;
    }
}
