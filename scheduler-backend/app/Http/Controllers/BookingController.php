<?php

namespace App\Http\Controllers;

use App\Mail\BookingApproved;
use App\Mail\BookingRejected;
use App\Models\Approval;
use App\Models\BookingRemovalRequest;
use App\Models\BookingRequest;
use App\Models\Notification;
use App\Models\PriorityCategory;
use App\Models\Resource;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\BookingAvailabilityService;
use App\Services\BookingPriorityService;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class BookingController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Dashboard Statistics
    |--------------------------------------------------------------------------
    */

    public function stats()
    {
        // Counters are global; request details remain scoped in the bookings endpoint.
        $bookings = BookingRequest::notSpecialEvent();

        return response()->json([
            'pending' => (clone $bookings)
                ->where('status', 'pending')
                ->count(),
            'confirmed' => (clone $bookings)
                ->where('status', 'confirmed')
                ->count(),
            'rejected' => (clone $bookings)
                ->where('status', 'rejected')
                ->count(),
            'total' => (clone $bookings)->count(),
            'resources' => Resource::count(),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Get All Bookings
    |--------------------------------------------------------------------------
    */

    public function index(Request $request)
    {
        try {
            $user = $request->user();
            if (! $user) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            $query = BookingRequest::with([
                'resource',
                'user',
                'vehicles',
                'priorityCategory',
                'priorityAudits',
            ]);

            // Barangay admins only see request details from their barangay.
            // Municipal special events remain visible in their booking view.
            if ($user->isBarangayAdmin()) {
                $query->where(function ($q) use ($user) {
                    $q->where('is_special_event', true)
                        ->orWhereHas('user', function ($inner) use ($user) {
                            $inner->where('barangay', $user->barangay);
                        });
                });
            } elseif (! $user->isAdmin()) {
                $query->where('user_id', $user->user_id);
            }

            $bookings = $query
                ->latest('booking_id')
                ->get();

            $formatted = $bookings->map(function ($b) {
                $ownerName = $b->user?->full_name;
                $displayName = $b->full_name ?: ($ownerName ?: '—');
                $vehicles = $this->formatVehicles($b);

                return [
                    'id' => $b->booking_id,
                    'owner_user_id' => $b->user_id,
                    'submitted_by' => $b->user ? [
                        'user_id' => $b->user->user_id,
                        'full_name' => $b->user->full_name,
                        'email' => $b->user->email,
                        'role' => $b->user->role,
                    ] : null,
                    'resource_id' => $b->resource_id,
                    'resource_ids' => array_column($vehicles, 'resource_id'),
                    'resource' => $b->resource?->name ?? 'Unknown Resource',
                    'resource_type' => $b->resource?->type,
                    'price_per_day' => $b->price_per_day ?? $b->resource?->price_per_day,
                    'price_per_hour' => $b->price_per_hour ?? $b->resource?->price_per_hour,
                    'buffer_minutes' => $b->resource?->buffer_minutes ?? 30,
                    'resource_image' => ($b->resource && $b->resource->image) ? Storage::disk('assets')->url($b->resource->image) : null,
                    'vehicles' => $vehicles,
                    'resource_names' => array_column($vehicles, 'name'),
                    'full_name' => $displayName,
                    'requester' => $displayName,
                    'barangay' => $b->user?->barangay ?? $b->user?->name ?? 'Poblacion',
                    'cell_number' => $b->cell_number ?? 'N/A',
                    'where_do_you_live' => $b->address ?? 'N/A',
                    'address' => $b->address ?? 'N/A',
                    'destination' => $b->destination,
                    'purpose' => $b->priorityCategory?->name ?? $b->purpose ?? 'No purpose provided',
                    'purpose_category' => $b->priorityCategory?->name,
                    'priority_category' => $b->priorityCategory ? [
                        'id' => $b->priorityCategory->id,
                        'name' => $b->priorityCategory->name,
                        'tier' => $b->priorityCategory->tier,
                        'weight' => $b->priorityCategory->weight,
                    ] : null,
                    'activity_title' => $b->activity_title,
                    'start_date' => Carbon::parse($b->start_date)->toDateString(),
                    'end_date' => Carbon::parse($b->end_date)->toDateString(),
                    'date' => Carbon::parse($b->start_date)->toDateString().' to '.Carbon::parse($b->end_date)->toDateString(),
                    'start_time' => $b->start_time,
                    'end_time' => $b->end_time,
                    'time' => ($b->start_time && $b->end_time) ? "{$b->start_time} - {$b->end_time}" : 'All Day',
                    'status' => $b->status,
                    'email' => $b->email ?? ($b->user?->email ?? 'N/A'),
                    'reference_id' => $b->reference_id,
                    'is_special_event' => $b->is_special_event ?? false,
                    'attendees' => $b->attendees,
                    'priority' => $b->priority ?? 'normal',
                    'priority_score' => (int) ($b->priority_score ?? 1),
                    'priority_document_status' => $b->priority_document_status ?? 'not_required',
                    'priority_document_due_at' => $b->priority_document_due_at,
                    'priority_document_verified_at' => $b->priority_document_verified_at,
                    'priority_decision' => $b->priority_decision,
                    'priority_alternatives' => $b->priorityAudits
                        ->whereIn('decision', ['displaced_to_pending', 'verified_conflict_unresolved'])
                        ->sortByDesc('created_at')
                        ->first()?->details['schedule_alternatives'] ?? [],
                ];
            });

            return response()->json($formatted);
        } catch (Exception $e) {
            Log::error('Failed to fetch bookings: '.$e->getMessage());

            return response()->json(['message' => 'Failed to fetch bookings.'], 500);
        }
    }

    public function removed(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $query = BookingRequest::onlyTrashed()->with(['resource', 'user', 'vehicles']);
        if ($user->isBarangayAdmin()) {
            $query->whereHas('user', fn ($builder) => $builder->where('barangay', $user->barangay));
        } elseif (! $user->isAdmin()) {
            $query->where('user_id', $user->user_id);
        }

        return response()->json($query->latest('deleted_at')->get()->map(function ($booking) {
            $ownerName = $booking->user?->full_name;
            $displayName = ($booking->full_name && $booking->full_name !== $ownerName)
                ? $booking->full_name
                : '—';
            $vehicles = $this->formatVehicles($booking);

            return [
                'id' => $booking->booking_id,
                'booking_id' => $booking->booking_id,
                'owner_user_id' => $booking->user_id,
                'submitted_by' => $booking->user ? [
                    'user_id' => $booking->user->user_id,
                    'full_name' => $booking->user->full_name,
                    'email' => $booking->user->email,
                    'role' => $booking->user->role,
                ] : null,
                'resource_id' => $booking->resource_id,
                'resource_ids' => array_column($vehicles, 'resource_id'),
                'resource' => $booking->resource?->name ?? 'Unknown Resource',
                'vehicles' => $vehicles,
                'resource_names' => array_column($vehicles, 'name'),
                'full_name' => $displayName,
                'requester' => $displayName,
                'barangay' => $booking->user?->barangay ?? 'Poblacion',
                'purpose' => $booking->purpose ?? 'No purpose provided',
                'start_date' => Carbon::parse($booking->start_date)->toDateString(),
                'end_date' => Carbon::parse($booking->end_date)->toDateString(),
                'start_time' => $booking->start_time,
                'end_time' => $booking->end_time,
                'status' => $booking->status,
                'reference_id' => $booking->reference_id,
                'deleted_at' => $booking->deleted_at,
            ];
        }));
    }

    public function calendar(Request $request)
    {
        $viewer = $request->user();
        $bookings = BookingRequest::with(['resource', 'user', 'vehicles'])
            ->orderBy('start_date')
            ->orderBy('booking_id')
            ->get();

        return response()->json($bookings->map(function ($booking) use ($viewer) {
            $isSpecialEvent = (bool) $booking->is_special_event;
            $isSameBarangay = $viewer->isBarangayAdmin()
                && $booking->user?->barangay !== null
                && $booking->user->barangay === $viewer->barangay;
            $isCrossBarangay = ! $viewer->isAdmin()
                && ! $isSpecialEvent
                && $viewer->barangay !== null
                && $booking->user?->barangay !== null
                && $booking->user->barangay !== $viewer->barangay;
            $canViewDetails = $viewer->isAdmin()
                || $isSpecialEvent
                || $isSameBarangay
                || (int) $booking->user_id === (int) $viewer->user_id;
            $isRedacted = ! $canViewDetails;
            $vehicles = $this->formatVehicles($booking);
            $resourceNames = $vehicles !== []
                ? array_column($vehicles, 'name')
                : [$booking->resource?->name ?? 'Unknown Resource'];
            $resourceIds = $vehicles !== []
                ? array_column($vehicles, 'resource_id')
                : [$booking->resource_id];
            $barangay = $booking->user?->barangay
                ?? ($isSpecialEvent ? 'Municipal' : null);

            $formatted = [
                'id' => $booking->booking_id,
                'booking_id' => $booking->booking_id,
                'resource_id' => $booking->resource_id,
                'resource_ids' => $resourceIds,
                'resource_names' => $resourceNames,
                'resource' => $booking->resource?->name ?? 'Unknown Resource',
                'resource_type' => $booking->resource?->type,
                'vehicles' => $isRedacted
                    ? array_map(
                        fn ($vehicle) => [
                            'resource_id' => $vehicle['resource_id'],
                            'name' => $vehicle['name'],
                            'type' => $vehicle['type'],
                        ],
                        $vehicles
                    )
                    : $vehicles,
                'start_date' => Carbon::parse($booking->start_date)->toDateString(),
                'end_date' => Carbon::parse($booking->end_date)->toDateString(),
                'start_time' => $booking->start_time,
                'end_time' => $booking->end_time,
                'time' => ($booking->start_time && $booking->end_time)
                    ? "{$booking->start_time} - {$booking->end_time}"
                    : 'All Day',
                'status' => $booking->status,
                'barangay' => $barangay,
                'is_special_event' => $isSpecialEvent,
                'is_redacted' => $isRedacted,
                'is_cross_barangay' => $isCrossBarangay,
                'calendar_label' => $isRedacted
                    ? (($barangay ?: 'Other barangay').' request')
                    : null,
            ];

            if (! $isRedacted) {
                $displayName = $booking->full_name
                    ?: ($booking->user?->full_name ?: '—');
                $formatted += [
                    'owner_user_id' => $isSpecialEvent ? null : $booking->user_id,
                    'full_name' => $displayName,
                    'requester' => $displayName,
                    'purpose' => $booking->purpose,
                    'destination' => $booking->destination,
                    'cell_number' => $isSpecialEvent ? null : $booking->cell_number,
                    'address' => $isSpecialEvent ? null : $booking->address,
                    'email' => $isSpecialEvent ? null : ($booking->email ?? $booking->user?->email),
                    'attendees' => $booking->attendees,
                    'priority' => $booking->priority ?? 'normal',
                    'reference_id' => $booking->reference_id,
                    'price_per_day' => $booking->price_per_day ?? $booking->resource?->price_per_day,
                    'price_per_hour' => $booking->price_per_hour ?? $booking->resource?->price_per_hour,
                    'submitted_by' => ! $isSpecialEvent && $booking->user ? [
                        'user_id' => $booking->user->user_id,
                        'full_name' => $booking->user->full_name,
                        'email' => $booking->user->email,
                        'role' => $booking->user->role,
                    ] : null,
                ];
            }

            return $formatted;
        }));
    }

    public function restore(Request $request, $id)
    {
        $user = $request->user();
        if (! $user || ! $user->isApprover()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $booking = BookingRequest::onlyTrashed()->with(['user', 'vehicles'])->find($id);
        if (! $booking) {
            return response()->json(['message' => 'Removed booking not found.'], 404);
        }
        if ($user->isBarangayAdmin() && $booking->user?->barangay !== $user->barangay) {
            return response()->json(['message' => 'You can only restore bookings from your barangay.'], 403);
        }

        $conflicts = $booking->status === 'confirmed'
            ? $this->conflictsForResources(
                $this->resourceIdsForBooking($booking),
                $booking->start_date,
                $booking->end_date,
                $booking->start_time,
                $booking->end_time,
                $booking->booking_id
            )
            : [];
        if ($conflicts !== []) {
            return response()->json([
                'message' => 'This booking cannot be restored because '
                    .$conflicts[0]['resource_name'].' conflicts with another active booking.',
                'unavailable_vehicles' => array_map(
                    fn ($item) => [
                        'resource_id' => $item['resource_id'],
                        'name' => $item['resource_name'],
                    ],
                    $conflicts
                ),
            ], 409);
        }

        $booking->restore();

        $resourceName = implode(', ', array_column(
            $this->formatVehicles($booking),
            'name'
        )) ?: ($booking->resource?->name ?? 'Unknown Resource');
        app(ActivityLogger::class)->record(
            $user,
            'booking.restored',
            sprintf('Restored booking #%d for %s.', $booking->booking_id, $resourceName),
            'booking',
            $booking->booking_id,
            ['status' => $booking->status]
        );

        return response()->json(['message' => 'Booking restored successfully.']);
    }

    public function forceDelete(Request $request, $id)
    {
        $actor = $request->user();
        if (! $actor || ! $actor->isAdmin()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $bookingId = (int) $id;

        DB::transaction(function () use ($actor, $bookingId) {
            $booking = BookingRequest::withTrashed()
                ->where('booking_id', $bookingId)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $booking->trashed()) {
                abort(409, 'Move the booking to the Trash Bin before permanently deleting it.');
            }

            BookingRemovalRequest::where('booking_id', $bookingId)->delete();

            $referenceId = $booking->reference_id ?: '#'.$bookingId;
            $booking->forceDelete();

            app(ActivityLogger::class)->record(
                $actor,
                'booking.permanently_deleted',
                sprintf('Permanently deleted booking request %s.', $referenceId),
                'booking',
                $bookingId,
                ['reference_id' => $referenceId]
            );
        });

        return response()->json(['message' => 'Booking permanently deleted.']);
    }

    /*
    |--------------------------------------------------------------------------
    | Check Availability & Get Suggested Slots
    |--------------------------------------------------------------------------
    |
    | Given a resource and date, return all available time slots that
    | match (or exceed) the requested duration. Used by the frontend
    | to power the "suggested times" recommendation engine.
    */
    public function availability(Request $request)
    {
        $resourceId = $request->input('resource_id')
            ?? $request->input('item_id')
            ?? null;

        $date = $request->input('date');
        if (! $date) {
            return response()->json(['message' => 'Date is required'], 422);
        }

        $startMins = $this->timeToMinutes($request->input('start_time'));
        $endMins = $this->timeToMinutes($request->input('end_time'));

        $bufferMinutes = $this->bufferMinutesForResource($resourceId);
        $slots = $this->findAvailableSlots(
            $resourceId,
            $date,
            $startMins,
            $endMins,
            $bufferMinutes
        );

        return response()->json([
            'date' => $date,
            'available_slots' => $slots,
            'buffer_minutes' => $bufferMinutes,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Create Booking
    |--------------------------------------------------------------------------
    */

    public function store(Request $request)
    {
        $priorityDocumentPath = null;
        $priorityDocumentAssociated = false;
        $discardPriorityDocument = function () use (&$priorityDocumentPath): void {
            if (
                $priorityDocumentPath &&
                ! Storage::disk('priority_documents')->delete($priorityDocumentPath)
            ) {
                Log::warning('Failed to remove an unassociated priority document.', [
                    'path' => $priorityDocumentPath,
                ]);
            }
        };

        try {
            $request->validate([
                'priority_category_id' => ['required', 'integer', 'exists:priority_categories,id'],
            ]);
            $category = PriorityCategory::query()
                ->where('is_active', true)
                ->find($request->input('priority_category_id'));
            if (! $category) {
                throw ValidationException::withMessages([
                    'priority_category_id' => ['Select an active purpose category.'],
                ]);
            }

            $user = $request->user();
            if (! $user) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            $minimumBookingDate = now('Asia/Manila')->toDateString();
            $documentRules = $category->allows_document
                ? ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240']
                : ['prohibited'];
            $validated = $request->validate([
                'priority_category_id' => ['required', 'integer', 'exists:priority_categories,id'],
                'activity_title' => ['nullable', 'string', 'max:255'],
                'priority_document' => $documentRules,
                'resource_id' => [
                    'nullable',
                    'exists:resources,resource_id',
                ],

                'item_id' => [
                    'nullable',
                    'exists:resources,resource_id',
                ],

                'resource_ids' => ['nullable', 'array', 'min:1'],
                'resource_ids.*' => ['required', 'integer', 'distinct', 'exists:resources,resource_id'],

                'full_name' => [
                    'nullable',
                    'string',
                ],

                'start_date' => [
                    'required',
                    'date',
                    'after_or_equal:'.$minimumBookingDate,
                ],

                'end_date' => [
                    'required',
                    'date',
                    'after_or_equal:start_date',
                ],

                'start_time' => [
                    'nullable',
                    'date_format:H:i,H:i:s,g:i A,g:iA,h:i A,h:iA',
                    'required_with:end_time',
                ],

                'end_time' => [
                    'nullable',
                    'date_format:H:i,H:i:s,g:i A,g:iA,h:i A,h:iA',
                    'required_with:start_time',
                ],

                'purpose' => [
                    'nullable',
                    'string',
                ],

                'destination' => [
                    'nullable',
                    'string',
                ],

                'cell_number' => [
                    'nullable',
                    'string',
                ],

                'address' => [
                    'nullable',
                    'string',
                ],

                'email' => ['nullable', 'email', 'string'],

                'status' => ['prohibited'],
                'accept_pending_conflicts' => ['prohibited'],
                'priority_document_status' => ['prohibited'],
                'priority_document_verified_at' => ['prohibited'],
                'priority_document_verified_by' => ['prohibited'],

                'attendees' => [
                    'nullable',
                    'integer',
                    'min:1',
                ],

            ]);

            if (
                $validated['start_date'] === $validated['end_date'] &&
                isset($validated['start_time'], $validated['end_time']) &&
                Carbon::parse('2000-01-01 '.$validated['start_time'])
                    ->greaterThanOrEqualTo(Carbon::parse('2000-01-01 '.$validated['end_time']))
            ) {
                throw ValidationException::withMessages([
                    'end_time' => ['The end time must be later than the start time.'],
                ]);
            }
            foreach (['start_time', 'end_time'] as $timeField) {
                if (isset($validated[$timeField])) {
                    $validated[$timeField] = Carbon::parse('2000-01-01 '.$validated[$timeField])
                        ->format('H:i:s');
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Determine Resource ID
            |--------------------------------------------------------------------------
            */

            $resourceIds = $validated['resource_ids'] ?? array_filter([
                $validated['resource_id'] ?? $validated['item_id'] ?? null,
            ]);
            $resourceIds = array_values(array_map('intval', $resourceIds));
            if ($resourceIds === []) {
                throw ValidationException::withMessages([
                    'resource_id' => ['A resource must be selected.'],
                ]);
            }

            $resourceId = $resourceIds[0];
            $resources = Resource::whereIn('resource_id', $resourceIds)
                ->get()
                ->keyBy('resource_id');
            if ($resources->count() !== count($resourceIds)) {
                throw ValidationException::withMessages([
                    'resource_ids' => ['One or more selected resources are unavailable.'],
                ]);
            }

            $selectedResources = collect($resourceIds)->map(
                fn ($id) => $resources->get($id)
            );
            $resource = $selectedResources->first();

            if (isset($validated['resource_ids']) && $selectedResources->contains(
                fn ($selectedResource) => strtolower($selectedResource->type) !== 'vehicle'
            )) {
                throw ValidationException::withMessages([
                    'resource_ids' => ['Only utility vehicles may be requested together.'],
                ]);
            }

            $this->validatePriorityCategoryAppliesToResources($category, $selectedResources);
            if ($category->requires_document && ! $request->hasFile('priority_document')) {
                app(BookingPriorityService::class)->recordMissingDocumentSelection($user, $category);
                throw ValidationException::withMessages([
                    'priority_document' => ['A supporting document is required for this purpose category.'],
                ]);
            }

            // --- Capacity Matching ---
            // If the user specified an attendee count, validate it against
            // the resource capacity (facilities only).
            if (isset($validated['attendees']) && $resourceId) {
                if ($resource && $resource->type === 'facility') {
                    $facilityDetail = $resource->facilityDetails;
                    $capacity = $facilityDetail ? $facilityDetail->capacity : null;
                    if ($capacity && $validated['attendees'] > $capacity) {
                        return response()->json([
                            'message' => 'The selected facility cannot accommodate the specified number of attendees.',
                            'capacity' => (int) $capacity,
                            'attendees' => (int) $validated['attendees'],
                            'resource_id' => $resourceId,
                        ], 422);
                    }
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Create Booking
            |--------------------------------------------------------------------------
            */

            $priorityService = app(BookingPriorityService::class);
            $result = DB::transaction(function () use (
                $user,
                $validated,
                $resourceId,
                $resourceIds,
                $category,
                $priorityService,
                $request,
                &$priorityDocumentPath
            ) {
                $lockedResources = Resource::whereIn('resource_id', $resourceIds)
                    ->orderBy('resource_id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('resource_id');

                if ($lockedResources->count() !== count($resourceIds)) {
                    return ['response' => response()->json([
                        'message' => 'One or more selected resources are unavailable.',
                    ], 422)];
                }

                $selectedResources = collect($resourceIds)->map(
                    fn ($id) => $lockedResources->get($id)
                );
                $resource = $selectedResources->first();

                if (isset($validated['resource_ids']) && $selectedResources->contains(
                    fn ($selectedResource) => strtolower($selectedResource->type) !== 'vehicle'
                )) {
                    return ['response' => response()->json([
                        'message' => 'Only utility vehicles may be requested together.',
                        'errors' => ['resource_ids' => ['Only utility vehicles may be requested together.']],
                    ], 422)];
                }

                $this->validatePriorityCategoryAppliesToResources($category, $selectedResources);

                $maintenanceResources = $selectedResources
                    ->filter(fn ($selectedResource) => $selectedResource->status !== 'available')
                    ->values();
                if ($maintenanceResources->isNotEmpty()) {
                    return [
                        'maintenance_resources' => $maintenanceResources,
                        'resources' => $selectedResources,
                    ];
                }

                foreach ($selectedResources as $selectedResource) {
                    $restriction = app(BookingAvailabilityService::class)->scheduleRestriction(
                        $selectedResource,
                        $validated['start_date'],
                        $validated['end_date'],
                        $validated['start_time'] ?? null,
                        $validated['end_time'] ?? null
                    );

                    if ($restriction) {
                        return [
                            'restriction' => $restriction,
                            'restricted_resource' => $selectedResource,
                            'resources' => $selectedResources,
                        ];
                    }
                }

                $conflicts = $this->conflictsForResources(
                    $resourceIds,
                    $validated['start_date'],
                    $validated['end_date'],
                    $validated['start_time'] ?? null,
                    $validated['end_time'] ?? null,
                    null
                );

                $persistBooking = function (string $status, string $decision) use (
                    $user,
                    $validated,
                    $resourceId,
                    $category,
                    $priorityService,
                    $request,
                    $selectedResources,
                    $resource,
                    &$priorityDocumentPath
                ): BookingRequest {
                    if ($request->hasFile('priority_document')) {
                        $priorityDocumentPath = $request->file('priority_document')
                            ->store('booking-priority-documents', 'priority_documents');
                        if (! $priorityDocumentPath) {
                            throw new \RuntimeException('The priority document could not be stored.');
                        }
                    }

                    $documentStatus = $category->requires_document
                        ? 'pending'
                        : ($priorityDocumentPath ? 'optional_uploaded' : 'not_required');
                    $documentDueAt = $category->slug === 'emergency-response'
                        ? Carbon::now('Asia/Manila')->addHours(24)
                        : null;
                    $priorityScore = $priorityService->scoreFor(
                        $category,
                        $documentStatus,
                        $documentDueAt,
                        null
                    );

                    $booking = BookingRequest::create([
                        'user_id' => $user->user_id,
                        'resource_id' => $resourceId,
                        'full_name' => $validated['full_name'] ?? $user->full_name,
                        'purpose' => $category->name,
                        'destination' => $validated['destination'] ?? null,
                        'price_per_day' => $resource?->type === 'facility'
                            ? $resource->price_per_day
                            : null,
                        'price_per_hour' => $resource?->type === 'vehicle'
                            ? $resource->price_per_hour
                            : null,
                        'start_date' => $validated['start_date'],
                        'end_date' => $validated['end_date'],
                        'start_time' => $validated['start_time'] ?? null,
                        'end_time' => $validated['end_time'] ?? null,
                        'cell_number' => $validated['cell_number'] ?? null,
                        'address' => $validated['address'] ?? null,
                        'email' => ($validated['email'] ?? null) ?: ($user->email ?? 'N/A'),
                        'status' => $status,
                        'attendees' => $validated['attendees'] ?? null,
                        'priority' => 'normal',
                        'priority_category_id' => $category->id,
                        'activity_title' => $validated['activity_title'] ?? null,
                        'priority_score' => $priorityScore,
                        'priority_document_path' => $priorityDocumentPath,
                        'priority_document_status' => $documentStatus,
                        'priority_document_due_at' => $documentDueAt,
                        'priority_decision' => $decision,
                    ]);

                    if (strtolower($resource->type) === 'vehicle') {
                        $vehicleRates = $selectedResources->mapWithKeys(fn ($vehicle) => [
                            $vehicle->resource_id => ['price_per_hour' => $vehicle->price_per_hour],
                        ])->all();
                        $booking->vehicles()->sync($vehicleRates);
                    }

                    $referenceId = 'JBG-'.date('Y').'-'.str_pad($booking->booking_id, 4, '0', STR_PAD_LEFT);
                    $booking->update(['reference_id' => $referenceId]);
                    $priorityService->recordDecision($booking, $decision, $user, [
                        'priority_score' => $priorityScore,
                        'document_due_at' => $documentDueAt?->toIso8601String(),
                    ]);

                    return $booking;
                };

                if ($conflicts !== []) {
                    if ($category->tier <= 2 && $category->weight > $priorityService->regularWeight()) {
                        $booking = $persistBooking('pending', 'awaiting_priority_document_verification');

                        return [
                            'booking' => $booking,
                            'resources' => $selectedResources,
                            'awaiting_priority_verification' => true,
                            'conflicts' => $conflicts,
                        ];
                    }

                    return [
                        'conflicts' => $conflicts,
                        'resources' => $lockedResources,
                    ];
                }

                $documentDecision = $category->requires_document
                    ? ($category->slug === 'emergency-response'
                        ? 'provisional_emergency_confirmation'
                        : 'confirmed_regular_priority_pending_verification')
                    : 'confirmed_by_category';
                $booking = $persistBooking('confirmed', $documentDecision);

                return ['booking' => $booking, 'resources' => $selectedResources];
            });
            $priorityDocumentAssociated = isset($result['booking']);
            if (isset($result['response'])) {
                return $result['response'];
            }
            if (isset($result['maintenance_resources'])) {
                $selectedResources = $result['resources'];
                $resource = $selectedResources->first();
                $alternatives = $this->findAvailableAlternatives(
                    $resource->resource_type,
                    $validated['start_date'],
                    $validated['end_date'],
                    $validated['start_time'] ?? null,
                    $validated['end_time'] ?? null,
                    $resourceId,
                    $resourceIds
                );
                $names = $result['maintenance_resources']->pluck('name')->all();

                return response()->json([
                    'message' => count($resourceIds) === 1
                        ? 'The selected resource is unavailable during this time.'
                        : 'Unavailable vehicles: '.implode(', ', $names).'.',
                    'conflict' => true,
                    'reason' => 'maintenance',
                    'unavailable_vehicles' => $result['maintenance_resources']->map(fn ($item) => [
                        'resource_id' => $item->resource_id,
                        'name' => $item->name,
                    ])->all(),
                    'alternatives' => $alternatives,
                    'recommendations' => $this->resourceRecommendations(
                        $alternatives,
                        $resourceId,
                        $validated['start_date'],
                        $validated['end_date'],
                        $validated['start_time'] ?? null,
                        $validated['end_time'] ?? null
                    ),
                ], 409);
            }
            if (isset($result['restriction'])) {
                return $this->scheduleRestrictionResponse(
                    $result['restriction'],
                    $result['restricted_resource'],
                    $resourceIds,
                    $validated['start_date'],
                    $validated['end_date'],
                    $validated['start_time'] ?? null,
                    $validated['end_time'] ?? null
                );
            }
            if (isset($result['awaiting_priority_verification'])) {
                $booking = $result['booking']->load(['resource', 'user', 'vehicles', 'priorityCategory']);
                $selectedResources = $result['resources'];
                $resourceName = implode(', ', $selectedResources->pluck('name')->all());
                $alternatives = $this->findAvailableTimeSuggestions(
                    $resourceIds,
                    $validated['start_date'],
                    $validated['end_date'],
                    $validated['start_time'] ?? null,
                    $validated['end_time'] ?? null,
                    $resourceIds
                );

                foreach (User::query()->where('role', 'admin')->get() as $admin) {
                    Notification::create([
                        'booking_id' => $booking->booking_id,
                        'user_id' => $admin->user_id,
                        'type' => 'PRIORITY_DOCUMENT_REVIEW',
                        'title' => 'Priority document review required',
                        'message' => "{$booking->full_name} submitted a {$category->name} booking that conflicts with a confirmed booking.",
                        'is_read' => false,
                    ]);
                }

                Notification::create([
                    'booking_id' => $booking->booking_id,
                    'user_id' => $user->user_id,
                    'type' => 'BOOKING_PENDING_PRIORITY_REVIEW',
                    'title' => 'Booking pending document review',
                    'message' => "Your request for '{$resourceName}' conflicts with a confirmed booking. It will remain pending until an administrator verifies the required document.",
                    'is_read' => false,
                ]);

                app(ActivityLogger::class)->record(
                    $user,
                    'booking.priority_document_pending',
                    sprintf(
                        'Created pending booking #%d for priority document review.',
                        $booking->booking_id
                    ),
                    'booking',
                    $booking->booking_id,
                    [
                        'category' => $category->name,
                        'document_status' => $booking->priority_document_status,
                        'decision' => $booking->priority_decision,
                    ]
                );

                return response()->json([
                    'message' => 'Your booking is pending document verification because the selected time conflicts with a confirmed booking.',
                    'booking' => $booking,
                    'priority_score' => $booking->priority_score,
                    'priority_document_status' => $booking->priority_document_status,
                    'suggestions' => $alternatives,
                    'alternatives' => $alternatives,
                    'recommendations' => $this->resourceRecommendations(
                        $alternatives,
                        $resourceId,
                        $validated['start_date'],
                        $validated['end_date'],
                        $validated['start_time'] ?? null,
                        $validated['end_time'] ?? null
                    ),
                ], 202);
            }
            if (isset($result['conflicts'])) {
                return $this->bookingConflictResponse(
                    $result['conflicts'],
                    $resourceIds,
                    $result['resources'],
                    $validated['start_date'],
                    $validated['end_date'],
                    $validated['start_time'] ?? null,
                    $validated['end_time'] ?? null
                );
            }
            $booking = $result['booking'];
            $selectedResources = $result['resources'];

            // Notify administrators of a booking confirmed automatically.
            $admins = User::where('role', 'admin')->get();
            $resourceName = implode(', ', $selectedResources->pluck('name')->all());
            $requesterName = $booking->full_name ?? ($user->full_name ?? 'Unknown');

            foreach ($admins as $admin) {
                Notification::create([
                    'booking_id' => $booking->booking_id,
                    'user_id' => $admin->user_id,
                    'type' => 'BOOKING_CONFIRMED',
                    'title' => 'Booking Confirmed',
                    'message' => "{$requesterName}'s booking for '{$resourceName}' was confirmed ({$booking->start_date} to {$booking->end_date}).",
                    'is_read' => false,
                ]);
            }

            Notification::create([
                'booking_id' => $booking->booking_id,
                'user_id' => $user->user_id,
                'type' => 'BOOKING_CONFIRMED',
                'title' => 'Booking Confirmed',
                'message' => "Your booking for '{$resourceName}' has been confirmed.",
                'is_read' => false,
            ]);

            app(ActivityLogger::class)->record(
                $user,
                'booking.confirmed',
                sprintf(
                    'Automatically confirmed booking #%d for %s (%s to %s).',
                    $booking->booking_id,
                    $resourceName,
                    $booking->start_date,
                    $booking->end_date
                ),
                'booking',
                $booking->booking_id,
                ['status' => $booking->status, 'resource_name' => $resourceName]
            );

            $emailNotificationSent = false;
            $emailNotificationMessage = null;
            try {
                $recipientEmail = $booking->email;
                if (! is_string($recipientEmail) || ! filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
                    $recipientEmail = $user->email;
                }

                if ($recipientEmail && filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
                    Mail::mailer('brevo')->to($recipientEmail)->send(new BookingApproved($booking, $user));
                    $emailNotificationSent = true;
                } else {
                    $emailNotificationMessage = 'No valid requestor email address is available.';
                }
            } catch (Exception $e) {
                Log::error('Failed to send booking confirmation email: '.$e->getMessage(), [
                    'booking_id' => $booking->booking_id,
                ]);
                $emailNotificationMessage = 'The booking was confirmed, but its email notification could not be sent. Check the backend mail configuration.';
            }

            return response()->json(
                array_merge($booking->load(['resource', 'user', 'vehicles'])->toArray(), [
                    'email_notification_sent' => $emailNotificationSent,
                    'email_notification_message' => $emailNotificationMessage,
                ]),
                201
            );
        } catch (ValidationException $e) {
            if (! $priorityDocumentAssociated) {
                $discardPriorityDocument();
            }
            throw $e;
        } catch (Exception $e) {
            if (! $priorityDocumentAssociated) {
                $discardPriorityDocument();
            }
            Log::error('Failed to create booking: '.$e->getMessage());

            return response()->json(['message' => 'Failed to create booking. Please try again.'], 500);
        }
    }

    /**
     * @param  iterable<resource>  $resources
     */
    private function validatePriorityCategoryAppliesToResources(
        PriorityCategory $category,
        iterable $resources,
    ): void {
        $isVehicleBooking = collect($resources)->contains(
            fn (Resource $resource): bool => strtolower($resource->type) === 'vehicle'
        );
        $bookingType = $isVehicleBooking ? 'vehicle' : 'facility';

        if ($category->applies_to !== 'all' && $category->applies_to !== $bookingType) {
            throw ValidationException::withMessages([
                'priority_category_id' => ['This purpose category does not apply to the selected resource type.'],
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Approve / Reject Booking
    |--------------------------------------------------------------------------
    */

    public function updateStatus(
        Request $request,
        BookingRequest $booking
    ) {
        try {
            $user = $request->user();
            if (! $user) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            if (! $user->isAdmin()) {
                return response()->json(['message' => 'Forbidden.'], 403);
            }

            $validated = $request->validate([
                'status' => [
                    'required',
                    'in:confirmed,approved,rejected',
                ],

                'remarks' => [
                    'nullable',
                    'string',
                ],
            ]);
            $newStatus = $validated['status'] === 'approved'
                ? 'confirmed'
                : $validated['status'];

            $result = DB::transaction(function () use ($booking, $validated, $user, $newStatus) {
                $lockedBooking = BookingRequest::where('booking_id', $booking->booking_id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $lockedBooking->load('vehicles');

                if ($newStatus === 'confirmed') {
                    $bookingResourceIds = $this->resourceIdsForBooking($lockedBooking);
                    Resource::whereIn('resource_id', $bookingResourceIds)
                        ->orderBy('resource_id')
                        ->lockForUpdate()
                        ->get();

                    foreach ($bookingResourceIds as $resourceId) {
                        $resource = Resource::find($resourceId);
                        $restriction = $resource
                            ? app(BookingAvailabilityService::class)->scheduleRestriction(
                                $resource,
                                Carbon::parse($lockedBooking->start_date)->toDateString(),
                                Carbon::parse($lockedBooking->end_date)->toDateString(),
                                $lockedBooking->start_time,
                                $lockedBooking->end_time
                            )
                            : null;

                        if ($restriction) {
                            return [
                                'booking' => $lockedBooking,
                                'restriction' => $restriction,
                                'resource_ids' => $bookingResourceIds,
                            ];
                        }
                    }

                    $conflicts = $this->conflictsForResources(
                        $bookingResourceIds,
                        Carbon::parse($lockedBooking->start_date)->toDateString(),
                        Carbon::parse($lockedBooking->end_date)->toDateString(),
                        $lockedBooking->start_time,
                        $lockedBooking->end_time,
                        $lockedBooking->booking_id
                    );

                    if ($conflicts !== []) {
                        return [
                            'booking' => $lockedBooking,
                            'conflicts' => $conflicts,
                            'resource_ids' => $bookingResourceIds,
                        ];
                    }
                }

                $lockedBooking->update(['status' => $newStatus]);
                Approval::create([
                    'booking_id' => $lockedBooking->booking_id,
                    'admin_id' => $user->user_id,
                    'action' => $newStatus,
                    'remarks' => $validated['remarks'] ?? null,
                ]);

                return ['booking' => $lockedBooking, 'conflicts' => [], 'restriction' => null];
            });
            $booking = $result['booking'];

            if ($result['restriction'] ?? null) {
                return response()->json([
                    'message' => $result['restriction']['message'],
                    'reason' => $result['restriction']['reason'],
                ], 409);
            }

            if ($result['conflicts'] !== []) {
                $conflicts = $result['conflicts'];

                return response()->json([
                    'message' => count($result['resource_ids']) === 1
                        ? 'Cannot confirm this booking because the resource conflicts with an existing confirmed booking or its turnaround buffer.'
                        : 'Cannot confirm this booking because selected vehicles conflict with confirmed bookings or their turnaround buffers.',
                    'conflict' => true,
                    'unavailable_vehicles' => array_map(
                        fn ($item) => [
                            'resource_id' => $item['resource_id'],
                            'name' => $item['resource_name'],
                        ],
                        $conflicts
                    ),
                    'conflicts' => array_map(
                        fn ($item) => [
                            'resource_name' => $item['resource_name'],
                            'status' => $item['booking']->status,
                            'start_date' => Carbon::parse($item['booking']->start_date)->toDateString(),
                            'end_date' => Carbon::parse($item['booking']->end_date)->toDateString(),
                            'start_time' => $item['booking']->start_time,
                            'end_time' => $item['booking']->end_time,
                            'buffer_minutes' => $this->bufferMinutesForResource($item['resource_id']),
                        ],
                        $conflicts
                    ),
                    'suggestions' => $this->findAvailableScheduleSuggestions(
                        $result['resource_ids'],
                        Carbon::parse($booking->start_date)->toDateString(),
                        Carbon::parse($booking->end_date)->toDateString(),
                        $booking->start_time,
                        $booking->end_time
                    ),
                ], 422);
            }

            $booking->loadMissing('vehicles');
            $resourceName = implode(', ', array_column(
                $this->formatVehicles($booking),
                'name'
            )) ?: ($booking->resource?->name ?? 'Unknown Resource');
            Notification::create([
                'booking_id' => $booking->booking_id,
                'user_id' => $booking->user_id,
                'message' => "Your booking request for '{$resourceName}' has been {$newStatus}.",
                'is_read' => false,
                'type' => $newStatus === 'confirmed' ? 'BOOKING_CONFIRMED' : 'BOOKING_REJECTED',
                'title' => $newStatus === 'confirmed' ? 'Booking Confirmed' : 'Booking Rejected',
            ]);

            app(ActivityLogger::class)->record(
                $user,
                'booking.'.$newStatus,
                sprintf(
                    '%s booking #%d for %s.',
                    ucfirst($newStatus),
                    $booking->booking_id,
                    $resourceName
                ),
                'booking',
                $booking->booking_id,
                ['status' => $newStatus, 'resource_name' => $resourceName]
            );

            $emailNotificationSent = false;
            $emailNotificationMessage = null;
            try {
                $requester = User::find($booking->user_id);
                $recipientEmail = $booking->email;
                if (! is_string($recipientEmail) || ! filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
                    $recipientEmail = $requester?->email;
                }

                if ($requester && $recipientEmail && filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
                    if ($newStatus === 'confirmed') {
                        Mail::mailer('brevo')->to($recipientEmail)->send(new BookingApproved($booking, $requester));
                    } else {
                        Mail::mailer('brevo')->to($recipientEmail)->send(new BookingRejected(
                            $booking,
                            $requester,
                            $validated['remarks'] ?? null
                        ));
                    }
                    $emailNotificationSent = true;
                } else {
                    Log::warning('Skipped booking status email because the requestor has no valid email address.', [
                        'booking_id' => $booking->booking_id,
                    ]);
                    $emailNotificationMessage = 'No valid requestor email address is available.';
                }
            } catch (Exception $e) {
                Log::error('Failed to send booking status email: '.$e->getMessage(), [
                    'booking_id' => $booking->booking_id,
                ]);
                $emailNotificationMessage = 'The booking status changed, but its email notification could not be sent. Check the backend mail configuration.';
            }

            return response()->json(array_merge($booking->load(['resource', 'vehicles'])->toArray(), [
                'email_notification_sent' => $emailNotificationSent,
                'email_notification_message' => $emailNotificationMessage,
            ]));
        } catch (Exception $e) {
            Log::error('Failed to update booking status: '.$e->getMessage());

            return response()->json(['message' => 'Failed to update booking status.'], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Delete Booking
    |--------------------------------------------------------------------------
    */

    public function destroy(Request $request, $id)
    {
        try {
            $user = $request->user();
            if (! $user) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            $booking = BookingRequest::find($id);
            if (! $booking) {
                return response()->json([
                    'message' => 'Booking already deleted or not found.',
                ], 404);
            }

            if (! $user->isAdmin()) {
                if (! $user->isBarangayAdmin()) {
                    return response()->json(['message' => 'Forbidden.'], 403);
                }

                if (! in_array($booking->status, ['pending', 'confirmed'], true)) {
                    return response()->json(['message' => 'Barangay admins may only remove pending or confirmed bookings.'], 403);
                }

                if ($booking->user?->barangay !== $user->barangay) {
                    return response()->json(['message' => 'You can only remove pending or confirmed bookings from your barangay.'], 403);
                }
            }

            $booking->loadMissing('vehicles');
            $resourceName = implode(', ', array_column(
                $this->formatVehicles($booking),
                'name'
            )) ?: ($booking->resource?->name ?? 'Unknown Resource');
            $bookingSummary = [
                'status' => $booking->status,
                'resource_name' => $resourceName,
                'start_date' => Carbon::parse($booking->start_date)->toDateString(),
                'end_date' => Carbon::parse($booking->end_date)->toDateString(),
            ];
            $booking->delete();

            app(ActivityLogger::class)->record(
                $user,
                'booking.deleted',
                sprintf('Deleted booking #%d for %s.', $id, $resourceName),
                'booking',
                $id,
                $bookingSummary
            );

            return response()->json([
                'message' => 'Booking deleted successfully.',
            ]);
        } catch (Exception $e) {
            Log::error('Failed to delete booking: '.$e->getMessage());

            return response()->json(['message' => 'Failed to delete booking.'], 500);
        }
    }

    /**
     * Serialize the vehicles linked to a booking while keeping the legacy
     * resource fields available to existing clients.
     */
    private function formatVehicles(BookingRequest $booking): array
    {
        $vehicles = $booking->vehicles;
        if ($vehicles->isEmpty() && strtolower((string) $booking->resource?->type) === 'vehicle') {
            $vehicles = collect([$booking->resource]);
        }

        return $vehicles
            ->sortBy(fn ($vehicle) => (int) $vehicle->resource_id === (int) $booking->resource_id ? 0 : 1)
            ->map(fn ($vehicle) => [
                'resource_id' => $vehicle->resource_id,
                'name' => $vehicle->name,
                'type' => $vehicle->type,
                'price_per_hour' => $vehicle->pivot?->price_per_hour
                    ?? ((int) $vehicle->resource_id === (int) $booking->resource_id
                        ? $booking->price_per_hour
                        : $vehicle->price_per_hour),
                'buffer_minutes' => $vehicle->buffer_minutes ?? 30,
                'image_url' => $vehicle->image
                    ? Storage::disk('assets')->url($vehicle->image)
                    : null,
            ])
            ->values()
            ->all();
    }

    private function resourceIdsForBooking(BookingRequest $booking): array
    {
        $vehicleIds = $booking->vehicles
            ->pluck('resource_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($vehicleIds === []) {
            return $booking->resource_id ? [(int) $booking->resource_id] : [];
        }

        return array_values(array_unique($vehicleIds));
    }

    private function conflictsForResources(
        array $resourceIds,
        $startDate,
        $endDate,
        $startTime,
        $endTime,
        $excludeBookingId = null
    ): array {
        $conflicts = [];
        foreach ($resourceIds as $resourceId) {
            $booking = $this->hasBookingConflict(
                $resourceId,
                $startDate,
                $endDate,
                $startTime,
                $endTime,
                $excludeBookingId
            );
            if (! $booking) {
                continue;
            }

            $conflicts[] = [
                'resource_id' => (int) $resourceId,
                'resource_name' => Resource::withTrashed()->find($resourceId)?->name ?? 'Unknown Vehicle',
                'booking' => $booking,
            ];
        }

        return $conflicts;
    }

    private function findAvailableScheduleSuggestions(
        array $resourceIds,
        $startDate,
        $endDate,
        $startTime,
        $endTime
    ): array {
        return $this->findAvailableTimeSuggestions(
            $resourceIds,
            $startDate,
            $endDate,
            $startTime,
            $endTime
        );
    }

    private function bookingConflictResponse(
        array $conflicts,
        array $resourceIds,
        $resources,
        $startDate,
        $endDate,
        $startTime,
        $endTime
    ) {
        $firstConflict = $conflicts[0];
        $booking = $firstConflict['booking'];
        $resource = $resources->get($firstConflict['resource_id']);
        $alternatives = [];
        $suggestions = [];

        if ($resource) {
            $alternatives = $this->findAvailableAlternatives(
                $resource->resource_type,
                $startDate,
                $endDate,
                $startTime,
                $endTime,
                $resource->resource_id,
                $resourceIds
            );
            $suggestions = $this->findAvailableTimeSuggestions(
                $resourceIds,
                $startDate,
                $endDate,
                $startTime,
                $endTime
            );
        }

        return response()->json([
            'message' => count($resourceIds) === 1
                ? 'The requested time slot conflicts with an existing confirmed booking.'
                : 'Unavailable vehicles: '.implode(', ', array_column($conflicts, 'resource_name')).'.',
            'conflict' => true,
            'conflict_type' => 'confirmed',
            'unavailable_vehicles' => array_map(
                fn ($item) => [
                    'resource_id' => $item['resource_id'],
                    'name' => $item['resource_name'],
                    'status' => $item['booking']->status,
                ],
                $conflicts
            ),
            'conflicting_booking' => [
                'start_date' => $booking->start_date,
                'end_date' => $booking->end_date,
                'start_time' => $booking->start_time,
                'end_time' => $booking->end_time,
                'full_name' => $booking->full_name,
                'purpose' => $booking->purpose,
                'status' => $booking->status,
            ],
            'alternatives' => $alternatives,
            'suggestions' => $suggestions,
            'recommendations' => $resource
                ? $this->resourceRecommendations(
                    $alternatives,
                    $resource->resource_id,
                    $startDate,
                    $endDate,
                    $startTime,
                    $endTime,
                    $suggestions
                )
                : [],
        ], 409);
    }

    private function scheduleRestrictionResponse(
        array $restriction,
        Resource $resource,
        array $resourceIds,
        $startDate,
        $endDate,
        $startTime,
        $endTime
    ) {
        $alternatives = $this->findAvailableAlternatives(
            $resource->resource_type,
            $startDate,
            $endDate,
            $startTime,
            $endTime,
            $resource->resource_id,
            $resourceIds
        );
        $suggestions = $this->findAvailableTimeSuggestions(
            $resourceIds,
            $startDate,
            $endDate,
            $startTime,
            $endTime
        );

        return response()->json([
            'message' => $restriction['message'],
            'conflict' => true,
            'reason' => $restriction['reason'],
            'unavailable_vehicles' => [[
                'resource_id' => $resource->resource_id,
                'name' => $resource->name,
            ]],
            'alternatives' => $alternatives,
            'recommendations' => $this->resourceRecommendations(
                $alternatives,
                $resource->resource_id,
                $startDate,
                $endDate,
                $startTime,
                $endTime,
                $suggestions
            ),
        ], 409);
    }

    private function resourceRecommendations(
        array $alternatives,
        int $replacesResourceId,
        $startDate,
        $endDate,
        $startTime,
        $endTime,
        array $timeSuggestions = []
    ): array {
        $requestedAt = Carbon::parse($startDate.' '.($startTime ?: '08:00'));
        $recommendations = [];

        foreach ($alternatives as $alternative) {
            $recommendations[] = [
                'resource' => $alternative,
                'replaces_resource_id' => $replacesResourceId,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'label' => 'Comparable resource, same time',
                '_distance' => 0,
            ];
        }

        $currentResource = Resource::withTrashed()->find($replacesResourceId);
        foreach ($timeSuggestions as $suggestion) {
            $candidateStart = Carbon::parse($suggestion['start_time']);
            $candidateEnd = Carbon::parse($suggestion['end_time']);
            $recommendations[] = [
                'resource' => [
                    'resource_id' => $replacesResourceId,
                    'name' => $currentResource?->name ?? 'Selected resource',
                    'type' => $currentResource?->type,
                    'resource_type' => $currentResource?->resource_type,
                    'status' => $currentResource?->status,
                ],
                'replaces_resource_id' => null,
                'start_date' => $candidateStart->toDateString(),
                'end_date' => $candidateEnd->toDateString(),
                'start_time' => $startTime ? $candidateStart->format('H:i') : null,
                'end_time' => $endTime ? $candidateEnd->format('H:i') : null,
                'label' => $suggestion['label'],
                '_distance' => abs($requestedAt->diffInSeconds($candidateStart)),
            ];
        }

        usort(
            $recommendations,
            fn (array $left, array $right) => ($left['_distance'] <=> $right['_distance'])
                ?: strcmp($left['resource']['name'] ?? '', $right['resource']['name'] ?? '')
        );

        return array_map(
            function (array $recommendation): array {
                unset($recommendation['_distance']);

                return $recommendation;
            },
            array_slice($recommendations, 0, 5)
        );
    }

    private function bookingsForResource($resourceId)
    {
        return BookingRequest::where(function ($query) use ($resourceId) {
            $query->where('resource_id', $resourceId)
                ->orWhereHas('vehicles', fn ($vehicles) => $vehicles
                    ->where('resources.resource_id', $resourceId));
        });
    }

    /**
     * Check confirmed bookings using datetime interval overlap.
     * Existing reservations block the resource for its configured buffer
     * before and after their scheduled interval.
     *
     * @param  int  $resourceId
     * @param  string  $startDate  (Y-m-d)
     * @param  string  $endDate  (Y-m-d)
     * @param  string|null  $startTime  (HH:MM or HH:MM:SS)
     * @param  string|null  $endTime  (HH:MM or HH:MM:SS)
     * @param  int|null  $excludeBookingId  Booking ID to exclude (self on update)
     * @return BookingRequest|null Returns the conflicting booking or null
     */
    private function hasBookingConflict(
        $resourceId,
        $startDate,
        $endDate,
        $startTime,
        $endTime,
        $excludeBookingId = null,
        $bufferMinutes = null
    ) {
        if (! $resourceId) {
            return null;
        }

        return app(BookingAvailabilityService::class)->findConfirmedConflict(
            (int) $resourceId,
            (string) $startDate,
            (string) $endDate,
            $startTime,
            $endTime,
            $excludeBookingId,
            $bufferMinutes
        );
    }

    /**
     * Treat reservations without a complete time pair as all-day bookings.
     */
    private function bookingDateTimeRange($startDate, $endDate, $startTime, $endTime)
    {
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

    /**
     * Find the closest available schedule alternatives for every selected resource.
     */
    private function findAvailableTimeSuggestions(
        array $resourceIds,
        string $startDate,
        string $endDate,
        ?string $startTime,
        ?string $endTime
    ): array {
        if ($resourceIds === []) {
            return [];
        }

        $resources = Resource::whereIn('resource_id', $resourceIds)
            ->get()
            ->keyBy('resource_id');

        if ($resources->count() !== count($resourceIds) || $resources->contains(
            fn (Resource $resource) => $resource->status !== 'available'
        )) {
            return [];
        }

        $availability = app(BookingAvailabilityService::class);
        $hasTimes = $startTime !== null && $endTime !== null;
        $requestedStart = $hasTimes
            ? Carbon::parse($startDate.' '.$startTime)
            : Carbon::parse($startDate)->startOfDay();
        $requestedEnd = $hasTimes
            ? Carbon::parse($endDate.' '.$endTime)
            : Carbon::parse($endDate)->endOfDay();
        $durationSeconds = $requestedStart->diffInSeconds($requestedEnd);
        if ($durationSeconds <= 0) {
            return [];
        }

        $daySpan = Carbon::parse($startDate)->startOfDay()
            ->diffInDays(Carbon::parse($endDate)->startOfDay());
        $requestedMinute = ($requestedStart->hour * 60) + $requestedStart->minute;
        $suggestions = [];
        $firstResource = $resources->get($resourceIds[0]);

        for ($dayOffset = 0; $dayOffset <= 30 && count($suggestions) < 5; $dayOffset++) {
            if (! $hasTimes && $dayOffset === 0) {
                continue;
            }

            $candidateDay = Carbon::parse($startDate)->startOfDay()->addDays($dayOffset);
            $hours = $availability->operatingHoursFor($firstResource, $candidateDay);
            if ($hours === null) {
                continue;
            }

            if (! $hasTimes) {
                $candidateStart = $candidateDay->copy();
                $candidateEnd = $candidateStart->copy()->addDays($daySpan)->endOfDay();

                if ($this->scheduleCandidateIsAvailable(
                    $resources,
                    $resourceIds,
                    $candidateStart,
                    $candidateEnd,
                    null,
                    null
                )) {
                    $suggestions[] = [
                        'start_time' => $candidateStart->format('Y-m-d H:i:s'),
                        'end_time' => $candidateEnd->format('Y-m-d H:i:s'),
                        'label' => 'Next available day, same time slot',
                    ];
                }

                continue;
            }

            $openMinute = $this->timeToMinutes($hours['open']);
            $closeMinute = $this->timeToMinutes($hours['close']);
            $candidateMinute = max($openMinute, $requestedMinute);

            if ($dayOffset === 0) {
                $candidateMinute = max($openMinute, $requestedMinute + 30);
            } elseif ($requestedMinute >= $closeMinute) {
                $candidateMinute = $openMinute;
            }

            while ($candidateMinute < $closeMinute) {
                $candidateStart = $candidateDay->copy()->setTime(
                    intdiv($candidateMinute, 60),
                    $candidateMinute % 60
                );
                $candidateEnd = $candidateStart->copy()->addSeconds($durationSeconds);
                $candidateStartTime = $candidateStart->format('H:i:s');
                $candidateEndTime = $candidateEnd->format('H:i:s');

                if ($this->scheduleCandidateIsAvailable(
                    $resources,
                    $resourceIds,
                    $candidateStart,
                    $candidateEnd,
                    $candidateStartTime,
                    $candidateEndTime
                )) {
                    $suggestions[] = [
                        'start_time' => $candidateStart->format('Y-m-d H:i:s'),
                        'end_time' => $candidateEnd->format('Y-m-d H:i:s'),
                        'label' => $dayOffset === 0
                            ? 'Same day, later slot'
                            : 'Next available day, same time slot',
                    ];
                    break;
                }

                $candidateMinute += 30;
            }
        }

        return $suggestions;
    }

    private function scheduleCandidateIsAvailable(
        $resources,
        array $resourceIds,
        Carbon $candidateStart,
        Carbon $candidateEnd,
        ?string $startTime,
        ?string $endTime
    ): bool {
        foreach ($resourceIds as $resourceId) {
            $resource = $resources->get($resourceId);
            if (! $resource) {
                return false;
            }

            if (app(BookingAvailabilityService::class)->scheduleRestriction(
                $resource,
                $candidateStart->toDateString(),
                $candidateEnd->toDateString(),
                $startTime,
                $endTime
            )) {
                return false;
            }

            if ($this->hasBookingConflict(
                $resourceId,
                $candidateStart->toDateString(),
                $candidateEnd->toDateString(),
                $startTime,
                $endTime
            )) {
                return false;
            }
        }

        return true;
    }

    /**
     * Find available alternative resources with the same resource subtype
     * during the requested time window.
     *
     * Iterates through all active resources of the given subtype (excluding
     * the specified resource), testing each against hasBookingConflict().
     * Returns up to five available candidates in a deterministic order.
     *
     * @param  string  $resourceType  A resource subtype such as 'gym' or 'heavy_machine'
     * @param  string  $startDate
     * @param  string  $endDate
     * @param  string|null  $startTime
     * @param  string|null  $endTime
     * @param  int  $excludeResourceId  Resource ID to exclude from results
     * @return array
     */
    private function findAvailableAlternatives(
        $resourceType,
        $startDate,
        $endDate,
        $startTime,
        $endTime,
        $excludeResourceId,
        array $alsoExcludeResourceIds = []
    ) {
        $requestedResource = Resource::withTrashed()->find($excludeResourceId);
        if (! $requestedResource) {
            return [];
        }

        $candidates = Resource::where('resource_type', $resourceType)
            ->where('type', $requestedResource->type)
            ->where('status', 'available')
            ->where('resource_id', '!=', $excludeResourceId)
            ->whereNotIn('resource_id', $alsoExcludeResourceIds)
            ->orderBy('name')
            ->get();

        $alternatives = [];

        foreach ($candidates as $resource) {
            $restriction = app(BookingAvailabilityService::class)->scheduleRestriction(
                $resource,
                $startDate,
                $endDate,
                $startTime,
                $endTime
            );
            $conflict = $this->hasBookingConflict(
                $resource->resource_id,
                $startDate,
                $endDate,
                $startTime,
                $endTime,
                null,
                $resource->buffer_minutes ?? 30
            );

            if (! $conflict && ! $restriction) {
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
        }

        return $alternatives;
    }

    private function timeToMinutes($time)
    {
        if (! $time) {
            return null;
        }

        $t = strtotime($time);
        if ($t === false) {
            return null;
        }

        return ((int) date('G', $t)) * 60 + (int) date('i', $t);
    }

    /**
     * Find available time slots on a given date that are long enough
     * for the requested duration. Confirmed reservations are
     * extended by the resource's buffer on both sides.
     */
    private function findAvailableSlots(
        $resourceId,
        $date,
        $reqStartMins = null,
        $reqEndMins = null,
        $bufferMinutes = 30
    ) {
        if (! $resourceId) {
            return [];
        }

        $resource = Resource::find($resourceId);
        if (! $resource) {
            return [];
        }

        $operatingHours = app(BookingAvailabilityService::class)
            ->operatingHoursFor($resource, Carbon::parse($date));
        if (! $operatingHours || $resource->blockedPeriods()
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->exists()) {
            return [];
        }

        $openingMinutes = $this->timeToMinutes($operatingHours['open']);
        $closingMinutes = $this->timeToMinutes($operatingHours['close']);

        // Default to the resource's operating hours when no time was requested.
        if ($reqStartMins === null && $reqEndMins === null) {
            $reqStartMins = $openingMinutes;
            $reqEndMins = $closingMinutes;
        }

        $duration = ($reqEndMins ?? 18 * 60) - ($reqStartMins ?? 8 * 60);
        if ($duration <= 0) {
            $duration = 60; // fallback to 1-hour slot
        }

        $dayStartDate = Carbon::parse($date)->startOfDay();
        $dayEndDate = $dayStartDate->copy()->endOfDay();

        $bufferDays = intdiv($bufferMinutes, 1440) + ($bufferMinutes > 0 ? 1 : 0);

        // Include adjacent dates because resource buffers can cross midnight.
        $bookings = $this->bookingsForResource($resourceId)
            ->where('status', 'confirmed')
            ->whereDate('start_date', '<=', $dayStartDate->copy()->addDays($bufferDays)->toDateString())
            ->whereDate('end_date', '>=', $dayStartDate->copy()->subDays($bufferDays)->toDateString())
            ->orderBy('start_date')
            ->get();

        // Build busy intervals for the day, including turnaround buffers.
        $dayStart = 0;
        $dayEnd = 24 * 60;
        $intervals = [];

        foreach ($bookings as $b) {
            [$bookingStart, $bookingEnd] = $this->bookingDateTimeRange(
                Carbon::parse($b->start_date)->toDateString(),
                Carbon::parse($b->end_date)->toDateString(),
                $b->start_time,
                $b->end_time
            );
            $blockingStart = $bookingStart->copy()->subMinutes($bufferMinutes);
            $blockingEnd = $bookingEnd->copy()->addMinutes($bufferMinutes);

            if ($blockingStart->gt($dayEndDate) || $blockingEnd->lt($dayStartDate)) {
                continue;
            }

            $startOffset = (int) floor(
                ($blockingStart->getTimestamp() - $dayStartDate->getTimestamp()) / 60
            );
            $endOffset = (int) ceil(
                ($blockingEnd->getTimestamp() - $dayStartDate->getTimestamp()) / 60
            );
            $intervals[] = [
                max($dayStart, $startOffset),
                min($dayEnd, $endOffset),
            ];
        }

        // Sort intervals by start time
        usort($intervals, fn ($a, $b) => $a[0] <=> $b[0]);

        // Merge overlapping intervals
        $merged = [];
        foreach ($intervals as $iv) {
            if (empty($merged) || $merged[count($merged) - 1][1] < $iv[0]) {
                $merged[] = $iv;
            } else {
                $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $iv[1]);
            }
        }

        // Walk business hours and find gaps >= duration
        $searchStart = max($openingMinutes, (int) ($reqStartMins ?? $openingMinutes));
        $searchEnd = min($closingMinutes, (int) ($reqEndMins ?? $closingMinutes));
        $available = [];

        foreach ($merged as $busy) {
            $gapStart = $searchStart;
            $gapEnd = min($busy[0], $searchEnd);

            if ($gapEnd - $gapStart >= $duration) {
                $available[] = [
                    'date' => $date,
                    'start_time' => $this->minutesToTime($gapStart),
                    'end_time' => $this->minutesToTime($gapStart + $duration),
                    'duration_minutes' => $duration,
                ];
            }

            $searchStart = max($searchStart, $busy[1]);
            if ($searchStart >= $searchEnd) {
                break;
            }
        }

        // Check final gap after last booking
        if ($searchStart < $searchEnd && ($searchEnd - $searchStart) >= $duration) {
            $available[] = [
                'date' => $date,
                'start_time' => $this->minutesToTime($searchStart),
                'end_time' => $this->minutesToTime($searchStart + $duration),
                'duration_minutes' => $duration,
            ];
        }

        return $available;
    }

    private function bufferMinutesForResource($resourceId)
    {
        return (int) (Resource::whereKey($resourceId)->value('buffer_minutes') ?? 30);
    }

    /**
     * Convert minutes-since-midnight to "HH:MM" format.
     */
    private function minutesToTime($mins)
    {
        $hours = (int) floor($mins / 60);
        $minutes = $mins % 60;

        return sprintf('%02d:%02d', $hours, $minutes);
    }
}
