<?php

namespace App\Services;

use App\Models\BookingRequest;
use Carbon\Carbon;

class BookingStatementOfAccount
{
    public function build(BookingRequest $booking): array
    {
        $booking->loadMissing(['resource', 'user', 'vehicles', 'facilities']);

        $startDate = Carbon::parse($booking->start_date)->startOfDay();
        $endDate = Carbon::parse($booking->end_date ?? $booking->start_date)->startOfDay();
        $resource = $booking->resource;
        $isVehicle = strtolower((string) $resource?->type) === 'vehicle';
        $isMixed = $booking->vehicles->isNotEmpty() && $booking->facilities->isNotEmpty();
        $resourceType = $isVehicle ? 'Vehicle' : 'Facility';

        if ($isVehicle) {
            $startAt = Carbon::parse(
                $startDate->toDateString().' '.($booking->start_time ?: '00:00')
            );
            $endAt = $booking->end_time
                ? Carbon::parse($endDate->toDateString().' '.$booking->end_time)
                : $endDate->copy()->addDay()->startOfDay();
            $bookingDurationMinutes = max(0, (int) floor(($endAt->getTimestamp() - $startAt->getTimestamp()) / 60));
            $durationMinutes = $bookingDurationMinutes;
            $quantity = (int) ceil($bookingDurationMinutes / 60);
            $vehicles = $booking->vehicles;
            if ($vehicles->isEmpty()) {
                $vehicles = collect([$resource]);
            }
            $charges = $vehicles->map(function ($vehicle) use ($booking, $bookingDurationMinutes) {
                $durationMinutes = (int) ($vehicle->pivot?->duration_minutes ?? $bookingDurationMinutes);
                $quantity = (int) ceil($durationMinutes / 60);
                $rate = $this->validRate(
                    $vehicle->pivot?->price_per_hour
                        ?? ((int) $vehicle->resource_id === (int) $booking->resource_id
                            ? $booking->price_per_hour
                            : $vehicle->price_per_hour)
                );
                $amount = $rate !== null && $quantity > 0
                    ? round($rate * $quantity, 2)
                    : null;

                return [
                    'resource_name' => $vehicle->name,
                    'quantity' => $quantity,
                    'quantity_label' => "{$quantity} billable hour".($quantity === 1 ? '' : 's'),
                    'duration_minutes' => $durationMinutes,
                    'duration_label' => sprintf(
                        '%dh%s',
                        intdiv($durationMinutes, 60),
                        $durationMinutes % 60 ? ' '.($durationMinutes % 60).'m' : ''
                    ),
                    'rate_unit' => 'hour',
                    'rate' => $rate,
                    'amount' => $amount,
                    'amount_formatted' => $amount === null ? null : '₱'.number_format($amount, 2),
                ];
            })->values();
            $rate = $charges->count() === 1 ? $charges->first()['rate'] : null;
            $amount = $charges->contains(fn ($charge) => $charge['amount'] === null)
                ? null
                : round((float) $charges->sum('amount'), 2);
            $chargeTitle = $charges->count() === 1 ? 'Vehicle rental' : 'Vehicle rentals';
            $quantityLabel = $charges->count() === 1
                ? $charges->first()['quantity_label']
                : 'Billable durations listed per vehicle';
            $rateLabel = 'Hourly rate';
            $durationLabel = $charges->count() === 1
                ? $charges->first()['duration_label']
                : null;
        } else {
            $quantity = $endDate >= $startDate
                ? (int) $startDate->diffInDays($endDate) + 1
                : 0;
            $facilities = $booking->facilities;
            if ($facilities->isEmpty()) {
                $facilities = collect([$resource])->filter();
            }
            $charges = $facilities->map(function ($facility) use ($booking, $quantity) {
                $rate = $this->validRate(
                    $facility->pivot?->price_per_day
                        ?? ((int) $facility->resource_id === (int) $booking->resource_id
                            ? $booking->price_per_day
                            : $facility->price_per_day)
                );
                $amount = $rate !== null && $quantity > 0
                    ? round($rate * $quantity, 2)
                    : null;

                return [
                    'resource_name' => $facility->name,
                    'quantity' => $quantity,
                    'quantity_label' => "{$quantity} booked day".($quantity === 1 ? '' : 's'),
                    'duration_label' => null,
                    'rate_unit' => 'day',
                    'rate' => $rate,
                    'amount' => $amount,
                    'amount_formatted' => $amount === null ? null : '₱'.number_format($amount, 2),
                ];
            })->values();
            $rate = $charges->count() === 1 ? $charges->first()['rate'] : null;
            $amount = $charges->contains(fn ($charge) => $charge['amount'] === null)
                ? null
                : round((float) $charges->sum('amount'), 2);
            $chargeTitle = 'Facility use';
            $quantityLabel = "{$quantity} booked day".($quantity === 1 ? '' : 's');
            $rateLabel = 'Daily rate';
            $durationLabel = null;
        }

        if ($isMixed) {
            if ($isVehicle) {
                $facilityQuantity = $endDate >= $startDate
                    ? (int) $startDate->diffInDays($endDate) + 1
                    : 0;
                $secondaryCharges = $booking->facilities->map(function ($facility) use ($booking, $facilityQuantity) {
                    $rate = $this->validRate(
                        $facility->pivot?->price_per_day
                            ?? ((int) $facility->resource_id === (int) $booking->resource_id
                                ? $booking->price_per_day
                                : $facility->price_per_day)
                    );
                    $amount = $rate !== null && $facilityQuantity > 0
                        ? round($rate * $facilityQuantity, 2)
                        : null;

                    return [
                        'resource_name' => $facility->name,
                        'quantity' => $facilityQuantity,
                        'quantity_label' => "{$facilityQuantity} booked day".($facilityQuantity === 1 ? '' : 's'),
                        'duration_label' => null,
                        'rate_unit' => 'day',
                        'rate' => $rate,
                        'amount' => $amount,
                        'amount_formatted' => $amount === null ? null : '₱'.number_format($amount, 2),
                    ];
                })->values();
                $vehicleQuantity = $quantity;
            } else {
                $startAt = Carbon::parse(
                    $startDate->toDateString().' '.($booking->start_time ?: '00:00')
                );
                $endAt = $booking->end_time
                    ? Carbon::parse($endDate->toDateString().' '.$booking->end_time)
                    : $endDate->copy()->addDay()->startOfDay();
                $vehicleDurationMinutes = max(0, (int) floor(($endAt->getTimestamp() - $startAt->getTimestamp()) / 60));
                $vehicleQuantity = (int) ceil($vehicleDurationMinutes / 60);
                $secondaryCharges = $booking->vehicles->map(function ($vehicle) use ($booking, $vehicleDurationMinutes) {
                    $durationMinutes = (int) ($vehicle->pivot?->duration_minutes ?? $vehicleDurationMinutes);
                    $billableHours = (int) ceil($durationMinutes / 60);
                    $rate = $this->validRate(
                        $vehicle->pivot?->price_per_hour
                            ?? ((int) $vehicle->resource_id === (int) $booking->resource_id
                                ? $booking->price_per_hour
                                : $vehicle->price_per_hour)
                    );
                    $amount = $rate !== null && $billableHours > 0
                        ? round($rate * $billableHours, 2)
                        : null;

                    return [
                        'resource_name' => $vehicle->name,
                        'quantity' => $billableHours,
                        'quantity_label' => "{$billableHours} billable hour".($billableHours === 1 ? '' : 's'),
                        'duration_minutes' => $durationMinutes,
                        'duration_label' => sprintf(
                            '%dh%s',
                            intdiv($durationMinutes, 60),
                            $durationMinutes % 60 ? ' '.($durationMinutes % 60).'m' : ''
                        ),
                        'rate_unit' => 'hour',
                        'rate' => $rate,
                        'amount' => $amount,
                        'amount_formatted' => $amount === null ? null : '₱'.number_format($amount, 2),
                    ];
                })->values();
                $durationMinutes = $vehicleDurationMinutes;
                $durationLabel = sprintf(
                    '%dh%s',
                    intdiv($vehicleDurationMinutes, 60),
                    $vehicleDurationMinutes % 60 ? ' '.($vehicleDurationMinutes % 60).'m' : ''
                );
                $facilityQuantity = $quantity;
            }

            $charges = $charges->concat($secondaryCharges)->values();
            $amount = $charges->contains(fn ($charge) => $charge['amount'] === null)
                ? null
                : round((float) $charges->sum('amount'), 2);
            $rate = null;
            $resourceType = 'Mixed';
            $chargeTitle = 'Facility use and vehicle rental';
            $quantityLabel = "{$facilityQuantity} booked day".($facilityQuantity === 1 ? '' : 's')
                .'; vehicle rental durations are listed per vehicle';
            $rateLabel = 'Daily and hourly rates';
            $durationLabel = null;
        }

        $referenceNumber = $booking->reference_id ?: '#'.$booking->booking_id;
        $safeReference = preg_replace('/[^A-Za-z0-9._-]/', '-', $referenceNumber);
        $resourceNames = $charges->pluck('resource_name')->all();
        $formattedAmount = $amount === null ? null : '₱'.number_format($amount, 2);

        return [
            'reference_number' => $referenceNumber,
            'booking_id' => $booking->booking_id,
            'client_name' => $booking->full_name ?: ($booking->user?->full_name ?: 'Requestor'),
            'barangay' => $booking->user?->barangay ?: '—',
            'contact_number' => $booking->cell_number ?: '—',
            'email' => $booking->email ?: ($booking->user?->email ?: '—'),
            'address' => $booking->address ?: '—',
            'resource_name' => implode(', ', $resourceNames),
            'resource_names' => $resourceNames,
            'resource_type' => $resourceType,
            'start_date' => $startDate->format('M d, Y'),
            'end_date' => $endDate->format('M d, Y'),
            'time' => $this->formatTimeRange($booking->start_time, $booking->end_time),
            'purpose' => $booking->purpose ?: 'Not specified',
            'destination' => $booking->destination,
            'attendees' => $booking->attendees,
            'charge_title' => $chargeTitle,
            'quantity_label' => $quantityLabel,
            'rate_label' => $rateLabel,
            'rate' => $rate,
            'amount' => $amount,
            'amount_formatted' => $formattedAmount,
            'charges' => $charges->all(),
            'duration' => $durationLabel,
            'generated_at' => now()->format('M d, Y'),
            'file_name' => "SOA-{$safeReference}.pdf",
        ];
    }

    private function validRate(mixed $rate): ?float
    {
        return is_numeric($rate) && (float) $rate >= 0
            ? (float) $rate
            : null;
    }

    private function formatTimeRange(?string $startTime, ?string $endTime): string
    {
        if (! $startTime && ! $endTime) {
            return 'All day';
        }

        $start = $startTime ? Carbon::parse($startTime)->format('g:i A') : '12:00 AM';
        $end = $endTime ? Carbon::parse($endTime)->format('g:i A') : 'End of day';

        return "{$start} – {$end}";
    }
}
