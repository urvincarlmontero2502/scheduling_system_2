<?php

namespace App\Http\Controllers;

use App\Models\BookingRequest;
use App\Models\Notification;
use App\Models\UserPriorityReviewFlag;
use App\Services\BookingPriorityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class BookingPriorityReviewController extends Controller
{
    public function index(): JsonResponse
    {
        $bookings = BookingRequest::query()
            ->with(['priorityCategory', 'user', 'resource'])
            ->whereIn('priority_document_status', ['pending', 'overdue', 'optional_uploaded'])
            ->whereNotNull('priority_document_path')
            ->orderBy('priority_document_due_at')
            ->orderByDesc('booking_id')
            ->get()
            ->map(fn (BookingRequest $booking) => [
                'id' => $booking->booking_id,
                'user_id' => $booking->user_id,
                'user_name' => $booking->user?->full_name ?? 'Unknown user',
                'category' => $booking->priorityCategory?->name ?? 'Unknown category',
                'tier' => $booking->priorityCategory?->tier,
                'weight' => $booking->priorityCategory?->weight,
                'document_status' => $booking->priority_document_status,
                'document_due_at' => $booking->priority_document_due_at,
                'status' => $booking->status,
                'resource' => $booking->resource?->name ?? 'Unknown resource',
                'start_date' => $booking->start_date,
                'end_date' => $booking->end_date,
                'priority_decision' => $booking->priority_decision,
                'can_verify' => in_array($booking->priority_document_status, ['pending', 'optional_uploaded'], true)
                    && (
                        $booking->priorityCategory?->slug !== 'emergency-response' ||
                        ! $booking->priority_document_due_at ||
                        $booking->priority_document_due_at->isFuture()
                    ),
            ]);

        $flags = UserPriorityReviewFlag::query()
            ->with('user')
            ->whereNull('cleared_at')
            ->orderByDesc('flagged_at')
            ->get()
            ->map(fn (UserPriorityReviewFlag $flag) => [
                'id' => $flag->id,
                'user_id' => $flag->user_id,
                'user_name' => $flag->user?->full_name ?? 'Unknown user',
                'failure_count' => $flag->failure_count,
                'window_started_at' => $flag->window_started_at,
                'flagged_at' => $flag->flagged_at,
            ]);

        return response()->json([
            'documents' => $bookings,
            'flags' => $flags,
        ]);
    }

    public function document(BookingRequest $booking)
    {
        abort_unless($booking->priority_document_path, 404);

        $disk = Storage::disk('priority_documents');
        abort_unless($disk->exists($booking->priority_document_path), 404);

        return $disk->download(
            $booking->priority_document_path,
            'booking-'.$booking->booking_id.'-supporting-document'
        );
    }

    public function reviewDocument(
        Request $request,
        BookingRequest $booking,
        BookingPriorityService $priorityService,
    ): JsonResponse {
        $validated = $request->validate([
            'decision' => ['required', 'in:verified,rejected'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);
        $admin = $request->user();

        $result = DB::transaction(function () use ($booking, $validated, $admin, $priorityService) {
            $lockedBooking = BookingRequest::query()
                ->where('booking_id', $booking->booking_id)
                ->lockForUpdate()
                ->firstOrFail();
            $lockedBooking->load(['priorityCategory', 'user', 'resource', 'vehicles']);

            if (! $lockedBooking->priorityCategory || ! $lockedBooking->priority_document_path) {
                abort(409, 'This booking has no priority document to review.');
            }

            if (
                ! $lockedBooking->priorityCategory->allows_document ||
                ! in_array($lockedBooking->priority_document_status, ['pending', 'optional_uploaded'], true)
            ) {
                abort(409, 'This priority document has already been reviewed or its review window expired.');
            }

            if ($validated['decision'] === 'rejected') {
                $lockedBooking->update([
                    'priority_document_status' => 'rejected',
                    'priority_score' => $priorityService->scoreFor(
                        $lockedBooking->priorityCategory,
                        'rejected',
                        $lockedBooking->priority_document_due_at,
                        null
                    ),
                    'priority_document_verified_at' => null,
                    'priority_document_verified_by' => null,
                    'priority_decision' => 'regular_priority_document_rejected',
                ]);
                $priorityService->recordRejectedDocument(
                    $lockedBooking,
                    $admin,
                    $validated['remarks'] ?? null
                );

                Notification::create([
                    'booking_id' => $lockedBooking->booking_id,
                    'user_id' => $lockedBooking->user_id,
                    'type' => 'PRIORITY_DOCUMENT_REJECTED',
                    'title' => 'Priority document was not verified',
                    'message' => $validated['remarks']
                        ? 'Your supporting document was not verified: '.$validated['remarks']
                        : 'Your supporting document was not verified. The booking keeps regular priority.',
                    'is_read' => false,
                    'created_at' => now(),
                ]);

                return [
                    'booking' => $lockedBooking,
                    'message' => 'Document marked as rejected; the booking remains at regular priority.',
                    'resolution' => null,
                ];
            }

            $deadlinePassed = $lockedBooking->priorityCategory->slug === 'emergency-response'
                && $lockedBooking->priority_document_due_at
                && $lockedBooking->priority_document_due_at->isPast();
            if ($deadlinePassed) {
                $lockedBooking->update([
                    'priority_document_status' => 'overdue',
                    'priority_score' => $priorityService->regularWeight(),
                    'priority_decision' => 'regular_priority_document_expired',
                ]);
                $priorityService->recordDecision(
                    $lockedBooking,
                    'emergency_document_expired_during_review',
                    $admin
                );

                return [
                    'booking' => $lockedBooking,
                    'message' => 'The 24-hour Emergency response verification window has expired. The booking remains at regular priority.',
                    'resolution' => null,
                ];
            }

            $verificationDecision = $lockedBooking->priorityCategory->requires_document
                ? 'document_verified'
                : 'optional_document_verified';
            $lockedBooking->update([
                'priority_document_status' => 'verified',
                'priority_document_verified_at' => now(),
                'priority_document_verified_by' => $admin->user_id,
                'priority_score' => $priorityService->scoreFor(
                    $lockedBooking->priorityCategory,
                    'verified',
                    $lockedBooking->priority_document_due_at,
                    now()
                ),
                'priority_decision' => $verificationDecision,
            ]);
            $priorityService->recordDecision($lockedBooking, $verificationDecision, $admin, [
                'remarks' => $validated['remarks'] ?? null,
                'priority_score' => $lockedBooking->priority_score,
            ]);

            if (! $lockedBooking->priorityCategory->requires_document) {
                return [
                    'booking' => $lockedBooking->refresh(),
                    'message' => 'Optional supporting document verified. The category priority score is unchanged.',
                    'resolution' => null,
                ];
            }

            $resolution = $priorityService->resolveVerifiedBooking($lockedBooking, $admin);
            if (! $resolution['confirmed']) {
                $lockedBooking->update(['priority_decision' => $resolution['decision']]);
                $priorityService->recordDecision(
                    $lockedBooking,
                    $resolution['decision'],
                    $admin,
                    [
                        'message' => $resolution['message'],
                        'schedule_alternatives' => $resolution['alternatives'],
                    ]
                );

                Notification::create([
                    'booking_id' => $lockedBooking->booking_id,
                    'user_id' => $lockedBooking->user_id,
                    'type' => 'PRIORITY_VERIFIED_CONFLICT',
                    'title' => 'Document verified; schedule conflict remains',
                    'message' => $resolution['message'].' Check the booking details for suggested alternative dates.',
                    'is_read' => false,
                    'created_at' => now(),
                ]);
            }

            return [
                'booking' => $lockedBooking->refresh(),
                'message' => $resolution['message'],
                'resolution' => $resolution,
            ];
        });

        return response()->json([
            'booking_id' => $result['booking']->booking_id,
            'document_status' => $result['booking']->priority_document_status,
            'priority_score' => $result['booking']->priority_score,
            'status' => $result['booking']->status,
            'message' => $result['message'],
            'resolution' => $result['resolution'],
        ]);
    }

    public function clearFlag(
        Request $request,
        UserPriorityReviewFlag $flag,
        BookingPriorityService $priorityService,
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        abort_if($flag->cleared_at, 409, 'This review flag has already been cleared.');

        $priorityService->clearFlag($flag, $request->user(), $validated['reason'] ?? null);

        return response()->json(['message' => 'Priority review flag cleared.']);
    }
}
