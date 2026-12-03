<?php

namespace App\Console\Commands;

use App\Models\BookingRequest;
use App\Models\Notification;
use App\Services\BookingPriorityService;
use Carbon\Carbon;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('bookings:expire-emergency-priority-documents')]
#[Description('Revert unverified emergency-response bookings to regular priority after 24 hours')]
class ExpireEmergencyPriorityDocuments extends Command
{
    public function handle(BookingPriorityService $priorityService): int
    {
        BookingRequest::query()
            ->where('priority_document_status', 'pending')
            ->whereNotNull('priority_document_due_at')
            ->where('priority_document_due_at', '<=', now('Asia/Manila'))
            ->whereHas('priorityCategory', fn ($query) => $query->where('slug', 'emergency-response'))
            ->orderBy('booking_id')
            ->chunkById(100, function ($bookings) use ($priorityService): void {
                foreach ($bookings as $booking) {
                    $booking->update([
                        'priority_document_status' => 'overdue',
                        'priority_score' => $priorityService->regularWeight(),
                        'priority_decision' => 'regular_priority_document_expired',
                    ]);
                    $priorityService->recordDecision($booking, 'emergency_document_expired');

                    Notification::create([
                        'booking_id' => $booking->booking_id,
                        'user_id' => $booking->user_id,
                        'type' => 'PRIORITY_DOCUMENT_OVERDUE',
                        'title' => 'Priority document verification expired',
                        'message' => 'The Emergency response document was not verified within 24 hours. The booking remains confirmed at regular priority.',
                        'is_read' => false,
                        'created_at' => Carbon::now('Asia/Manila'),
                    ]);
                }
            }, 'booking_id');

        return self::SUCCESS;
    }
}
