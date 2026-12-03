<?php

namespace Tests\Feature;

use App\Mail\BookingApproved;
use App\Mail\BookingRejected;
use App\Models\BookingRequest;
use App\Models\Resource;
use App\Models\ResourceBlockedPeriod;
use App\Models\User;
use App\Services\BookingStatementOfAccount;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BookingConflictDetectionTest extends TestCase
{
    private User $user;

    private Resource $resource;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-01 12:00:00', 'Asia/Manila'));

        Schema::dropIfExists('booking_vehicles');
        Schema::dropIfExists('user_priority_review_flags');
        Schema::dropIfExists('booking_priority_audits');
        Schema::dropIfExists('booking_request');
        Schema::dropIfExists('priority_categories');
        Schema::dropIfExists('resource_blocked_periods');
        Schema::dropIfExists('approval');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('activity_logs');
        Schema::dropIfExists('facility_details');
        Schema::dropIfExists('resources');
        Schema::dropIfExists('users');
        Schema::create('users', function (Blueprint $table) {
            $table->id('user_id');
            $table->string('full_name');
            $table->string('email');
            $table->string('password_hash');
            $table->string('role');
            $table->string('barangay')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('priority_categories', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name')->unique();
            $table->text('description');
            $table->unsignedTinyInteger('tier');
            $table->unsignedTinyInteger('safety_score')->default(0);
            $table->unsignedTinyInteger('mandated_score')->default(0);
            $table->unsignedTinyInteger('time_sensitivity_score')->default(0);
            $table->unsignedTinyInteger('people_affected_score')->default(0);
            $table->boolean('allows_document')->default(false);
            $table->boolean('requires_document')->default(false);
            $table->string('applies_to')->default('all');
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });
        DB::table('priority_categories')->insert([
            [
                'id' => 1,
                'slug' => 'personal-other',
                'name' => 'Personal/other',
                'description' => 'Personal or other purpose.',
                'tier' => 4,
                'safety_score' => 0,
                'mandated_score' => 0,
                'time_sensitivity_score' => 1,
                'people_affected_score' => 0,
                'allows_document' => false,
                'requires_document' => false,
                'is_active' => true,
                'sort_order' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'slug' => 'emergency-response',
                'name' => 'Emergency response',
                'description' => 'Immediate emergency response.',
                'tier' => 1,
                'safety_score' => 5,
                'mandated_score' => 5,
                'time_sensitivity_score' => 5,
                'people_affected_score' => 4,
                'allows_document' => true,
                'requires_document' => true,
                'is_active' => true,
                'sort_order' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 3,
                'slug' => 'health-welfare-program',
                'name' => 'Health and welfare program',
                'description' => 'Health and welfare program.',
                'tier' => 2,
                'safety_score' => 4,
                'mandated_score' => 2,
                'time_sensitivity_score' => 2,
                'people_affected_score' => 4,
                'allows_document' => true,
                'requires_document' => true,
                'is_active' => true,
                'sort_order' => 3,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::table('priority_categories')->insert([
            [
                'id' => 4,
                'slug' => 'vehicle-participant-transport',
                'name' => 'Vehicle participant transport',
                'description' => 'Vehicle-only transportation category.',
                'tier' => 3,
                'applies_to' => 'vehicle',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 5,
                'slug' => 'facility-community-program',
                'name' => 'Facility community program',
                'description' => 'Facility-only community program category.',
                'tier' => 3,
                'applies_to' => 'facility',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        Schema::create('resources', function (Blueprint $table) {
            $table->id('resource_id');
            $table->string('name');
            $table->string('type');
            $table->string('resource_type')->default('general');
            $table->json('operating_hours')->nullable();
            $table->string('status');
            $table->decimal('price_per_day', 10, 2)->nullable();
            $table->decimal('price_per_hour', 10, 2)->nullable();
            $table->unsignedInteger('buffer_minutes')->default(30);
            $table->json('images')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('resource_blocked_periods', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resource_id');
            $table->date('start_date');
            $table->date('end_date');
            $table->string('reason')->nullable();
            $table->timestamps();
        });
        Schema::create('facility_details', function (Blueprint $table) {
            $table->unsignedBigInteger('resource_id')->primary();
            $table->unsignedInteger('capacity')->nullable();
        });
        Schema::create('booking_request', function (Blueprint $table) {
            $table->id('booking_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('resource_id');
            $table->string('reference_id')->nullable();
            $table->string('full_name')->nullable();
            $table->string('purpose')->nullable();
            $table->text('destination')->nullable();
            $table->decimal('price_per_day', 10, 2)->nullable();
            $table->decimal('price_per_hour', 10, 2)->nullable();
            $table->date('start_date');
            $table->date('end_date');
            $table->string('start_time')->nullable();
            $table->string('end_time')->nullable();
            $table->string('cell_number')->nullable();
            $table->text('address')->nullable();
            $table->string('email')->nullable();
            $table->string('status');
            $table->unsignedInteger('attendees')->nullable();
            $table->string('priority')->nullable();
            $table->boolean('is_special_event')->default(false);
            $table->unsignedBigInteger('priority_category_id')->nullable();
            $table->string('activity_title')->nullable();
            $table->unsignedTinyInteger('priority_score')->default(1);
            $table->string('priority_document_path')->nullable();
            $table->string('priority_document_status', 24)->default('not_required');
            $table->timestamp('priority_document_due_at')->nullable();
            $table->timestamp('priority_document_verified_at')->nullable();
            $table->unsignedBigInteger('priority_document_verified_by')->nullable();
            $table->string('priority_decision', 48)->default('regular_priority');
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('booking_priority_audits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('booking_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('priority_category_id');
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('document_status', 24);
            $table->string('decision', 48);
            $table->json('details')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('user_priority_review_flags', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedSmallInteger('failure_count');
            $table->timestamp('window_started_at');
            $table->timestamp('flagged_at')->nullable();
            $table->unsignedBigInteger('cleared_by')->nullable();
            $table->timestamp('cleared_at')->nullable();
            $table->text('clear_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('booking_vehicles', function (Blueprint $table) {
            $table->unsignedBigInteger('booking_id');
            $table->unsignedBigInteger('resource_id');
            $table->decimal('price_per_hour', 10, 2)->nullable();
            $table->primary(['booking_id', 'resource_id']);
        });
        Schema::create('approval', function (Blueprint $table) {
            $table->id('log_id');
            $table->unsignedBigInteger('booking_id');
            $table->unsignedBigInteger('admin_id');
            $table->string('action');
            $table->text('remarks')->nullable();
        });
        Schema::create('notifications', function (Blueprint $table) {
            $table->id('notif_id');
            $table->unsignedBigInteger('booking_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->text('message');
            $table->boolean('is_read')->default(false);
            $table->string('type');
            $table->string('title');
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->bigIncrements('activity_log_id');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name');
            $table->string('actor_role');
            $table->string('action');
            $table->string('subject_type')->nullable();
            $table->string('subject_id')->nullable();
            $table->text('description');
            $table->json('properties')->nullable();
            $table->timestamp('created_at');
        });

        $this->user = User::create([
            'full_name' => 'Booking Test User',
            'email' => 'booking-test@example.test',
            'password_hash' => 'not-a-real-password',
            'role' => 'user',
        ]);
        $this->resource = Resource::create([
            'name' => 'Barangay Conference Room',
            'type' => 'facility',
            'status' => 'available',
        ]);

        Sanctum::actingAs($this->user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_priority_category_endpoint_filters_by_resource_type_and_returns_all_without_a_filter(): void
    {
        $this->getJson('/api/priority-categories?resource_type=vehicle')
            ->assertOk()
            ->assertJsonCount(4)
            ->assertJsonFragment(['slug' => 'vehicle-participant-transport'])
            ->assertJsonMissing(['slug' => 'facility-community-program']);

        $this->getJson('/api/priority-categories?resource_type=facility')
            ->assertOk()
            ->assertJsonCount(4)
            ->assertJsonFragment(['slug' => 'facility-community-program'])
            ->assertJsonMissing(['slug' => 'vehicle-participant-transport']);

        $this->getJson('/api/priority-categories')
            ->assertOk()
            ->assertJsonCount(5)
            ->assertJsonFragment(['slug' => 'vehicle-participant-transport'])
            ->assertJsonFragment(['slug' => 'facility-community-program']);
    }

    public function test_vehicle_booking_accepts_a_vehicle_only_purpose_category(): void
    {
        $vehicle = Resource::create([
            'name' => 'Community Transport Van',
            'type' => 'vehicle',
            'status' => 'available',
        ]);
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['resource_id'] = $vehicle->resource_id;
        $payload['priority_category_id'] = 4;

        $this->postJson('/api/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('priority_category_id', 4);

        $this->assertDatabaseHas('booking_request', [
            'resource_id' => $vehicle->resource_id,
            'priority_category_id' => 4,
        ]);
    }

    public function test_facility_booking_rejects_a_vehicle_only_purpose_category(): void
    {
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['priority_category_id'] = 4;

        $this->postJson('/api/bookings', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['priority_category_id']);

        $this->assertDatabaseCount('booking_request', 0);
    }

    public function test_vehicle_booking_rejects_a_facility_only_purpose_category(): void
    {
        $vehicle = Resource::create([
            'name' => 'Community Transport Van',
            'type' => 'vehicle',
            'status' => 'available',
        ]);
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['resource_id'] = $vehicle->resource_id;
        $payload['priority_category_id'] = 5;

        $this->postJson('/api/bookings', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['priority_category_id']);

        $this->assertDatabaseCount('booking_request', 0);
    }

    public function test_booking_request_rejects_dates_before_today_in_manila(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-12 12:00:00', 'Asia/Manila'));

        $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-11',
            '2026-11-11',
            '08:00',
            '17:00'
        ))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['start_date']);
    }

    public function test_regular_users_only_receive_their_own_bookings(): void
    {
        $this->user->update(['barangay' => 'Santo Nino']);
        $otherUser = User::create([
            'full_name' => 'Another User',
            'email' => 'another-user@example.test',
            'password_hash' => 'not-a-real-password',
            'role' => 'user',
            'barangay' => 'Poblacion',
        ]);
        foreach ([
            [$this->user->user_id, 'pending'],
            [$otherUser->user_id, 'rejected'],
        ] as [$userId, $status]) {
            DB::table('booking_request')->insert([
                'user_id' => $userId,
                'resource_id' => $this->resource->resource_id,
                'start_date' => '2026-11-02',
                'end_date' => '2026-11-02',
                'status' => $status,
            ]);
        }

        $this->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.owner_user_id', $this->user->user_id)
            ->assertJsonPath('0.submitted_by.user_id', $this->user->user_id)
            ->assertJsonPath('0.submitted_by.full_name', $this->user->full_name)
            ->assertJsonPath('0.submitted_by.email', $this->user->email)
            ->assertJsonPath('0.submitted_by.role', $this->user->role);

        $this->getJson('/api/dashboard/stats')
            ->assertOk()
            ->assertJsonPath('pending', 1)
            ->assertJsonPath('confirmed', 0)
            ->assertJsonPath('rejected', 1)
            ->assertJsonPath('total', 2);
    }

    public function test_calendar_shows_cross_barangay_slots_without_requester_details(): void
    {
        $barangayAdmin = User::create([
            'full_name' => 'Santo Nino Admin',
            'email' => 'santo-nino-admin@example.test',
            'password_hash' => 'not-a-real-password',
            'role' => 'barangay_admin',
            'barangay' => 'Santo Nino',
        ]);
        $ownStaff = User::create([
            'full_name' => 'Own Requester',
            'email' => 'own-requester@example.test',
            'password_hash' => 'not-a-real-password',
            'role' => 'staff',
            'barangay' => 'Santo Nino',
        ]);
        $otherStaff = User::create([
            'full_name' => 'Private Requester',
            'email' => 'private-requester@example.test',
            'password_hash' => 'not-a-real-password',
            'role' => 'staff',
            'barangay' => 'Poblacion',
        ]);

        $ownBookingId = DB::table('booking_request')->insertGetId([
            'user_id' => $ownStaff->user_id,
            'resource_id' => $this->resource->resource_id,
            'full_name' => 'Own Applicant',
            'purpose' => 'Own purpose',
            'email' => 'own-contact@example.test',
            'cell_number' => '09123456789',
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'status' => 'pending',
        ]);
        $otherBookingId = DB::table('booking_request')->insertGetId([
            'user_id' => $otherStaff->user_id,
            'resource_id' => $this->resource->resource_id,
            'full_name' => 'Private Applicant',
            'purpose' => 'Private purpose',
            'email' => 'private-contact@example.test',
            'cell_number' => '09998887777',
            'address' => 'Private address',
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'status' => 'pending',
        ]);

        Sanctum::actingAs($barangayAdmin);
        $bookings = $this->getJson('/api/bookings/calendar')
            ->assertOk()
            ->json();

        $ownBooking = collect($bookings)->firstWhere('id', $ownBookingId);
        $otherBooking = collect($bookings)->firstWhere('id', $otherBookingId);

        $this->assertFalse($ownBooking['is_redacted']);
        $this->assertFalse($ownBooking['is_cross_barangay']);
        $this->assertSame('Own Applicant', $ownBooking['full_name']);
        $this->assertSame('own-requester@example.test', $ownBooking['submitted_by']['email']);

        $this->assertTrue($otherBooking['is_redacted']);
        $this->assertTrue($otherBooking['is_cross_barangay']);
        $this->assertSame('Poblacion', $otherBooking['barangay']);
        $this->assertSame('Poblacion request', $otherBooking['calendar_label']);
        $this->assertSame('Barangay Conference Room', $otherBooking['resource']);
        $this->assertSame('2026-11-02', $otherBooking['start_date']);
        $this->assertSame('pending', $otherBooking['status']);
        foreach (['full_name', 'requester', 'purpose', 'email', 'cell_number', 'address', 'submitted_by', 'owner_user_id'] as $privateField) {
            $this->assertArrayNotHasKey($privateField, $otherBooking);
        }
    }

    public function test_booking_request_allows_starting_today_in_manila(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-12 12:00:00', 'Asia/Manila'));

        $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-12',
            '2026-11-12',
            '08:00',
            '17:00'
        ))->assertCreated();

        $this->assertDatabaseHas('activity_logs', [
            'actor_id' => $this->user->user_id,
            'action' => 'booking.confirmed',
            'subject_type' => 'booking',
        ]);
    }

    public function test_available_booking_is_confirmed_and_notified_on_creation(): void
    {
        Mail::fake();

        $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '09:00'
        ))
            ->assertCreated()
            ->assertJsonPath('status', 'confirmed');

        $this->assertDatabaseHas('booking_request', ['status' => 'confirmed']);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->user->user_id,
            'type' => 'BOOKING_CONFIRMED',
        ]);
        Mail::assertSent(BookingApproved::class, fn (BookingApproved $mail) => $mail->hasTo($this->user->email));
    }

    public function test_default_operating_hours_reject_requests_outside_eight_to_six(): void
    {
        $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-02',
            '2026-11-02',
            '07:00',
            '08:00'
        ))
            ->assertStatus(409)
            ->assertJsonPath('reason', 'outside_operating_hours')
            ->assertJsonPath('recommendations.0.start_time', '08:00');

        $this->assertDatabaseCount('booking_request', 0);
    }

    public function test_resource_operating_hours_are_enforced_and_suggestions_use_opening_time(): void
    {
        $this->resource->update([
            'operating_hours' => ['monday' => ['open' => '10:00', 'close' => '18:00']],
        ]);

        $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '09:00'
        ))
            ->assertStatus(409)
            ->assertJsonPath('reason', 'outside_operating_hours')
            ->assertJsonPath('recommendations.0.start_time', '10:00');

        $this->assertDatabaseCount('booking_request', 0);
    }

    public function test_blocked_dates_reject_requests_and_suggest_the_next_available_date(): void
    {
        ResourceBlockedPeriod::create([
            'resource_id' => $this->resource->resource_id,
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'reason' => 'Community maintenance',
        ]);

        $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '09:00'
        ))
            ->assertStatus(409)
            ->assertJsonPath('reason', 'blocked_date')
            ->assertJsonPath('recommendations.0.start_date', '2026-11-03')
            ->assertJsonPath('recommendations.0.label', 'Next available day, same time slot');

        $this->assertDatabaseCount('booking_request', 0);
    }

    public function test_resource_conflict_recommends_only_available_resources_of_the_same_subtype(): void
    {
        $this->resource->update(['resource_type' => 'community_hall']);
        for ($number = 1; $number <= 5; $number++) {
            Resource::create([
                'name' => "Community Hall {$number}",
                'type' => 'facility',
                'resource_type' => 'community_hall',
                'status' => 'available',
            ]);
        }
        $wrongKind = Resource::create([
            'name' => 'Community Hall Vehicle',
            'type' => 'vehicle',
            'resource_type' => 'community_hall',
            'status' => 'available',
        ]);
        Resource::create([
            'name' => 'Sports Court',
            'type' => 'facility',
            'resource_type' => 'sports_court',
            'status' => 'available',
        ]);
        $this->createBooking('confirmed', '2026-11-02', '2026-11-02', '08:00', '09:00');

        $response = $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '09:00'
        ))->assertStatus(409)
            ->assertJsonMissing(['resource_id' => $wrongKind->resource_id])
            ->assertJsonMissing(['name' => 'Sports Court']);

        $recommendations = $response->json('recommendations');
        $this->assertCount(5, $recommendations);
        $this->assertSame(
            ['community_hall'],
            array_values(array_unique(array_column(
                array_column($recommendations, 'resource'),
                'resource_type'
            )))
        );
    }

    public function test_booking_details_preserve_the_values_submitted_from_booking_modal(): void
    {
        $payload = array_merge(
            $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00'),
            [
                'full_name' => $this->user->full_name,
                'purpose' => 'Deliver materials',
                'activity_title' => 'Material delivery',
                'destination' => 'Barangay Hall',
                'cell_number' => '09123456789',
                'email' => 'contact@example.test',
                'address' => '123 Main Street',
                'attendees' => 25,
                'priority' => 'high',
                'priority_score' => 99,
            ],
        );

        $this->postJson('/api/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('full_name', $this->user->full_name)
            ->assertJsonPath('purpose', 'Personal/other')
            ->assertJsonPath('activity_title', 'Material delivery')
            ->assertJsonPath('destination', 'Barangay Hall')
            ->assertJsonPath('attendees', 25)
            ->assertJsonPath('priority', 'normal')
            ->assertJsonPath('priority_score', 1);

        $this->assertDatabaseHas('booking_request', [
            'destination' => 'Barangay Hall',
            'purpose' => 'Personal/other',
            'attendees' => 25,
            'priority' => 'normal',
            'activity_title' => 'Material delivery',
        ]);

        $this->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonPath('0.full_name', $this->user->full_name)
            ->assertJsonPath('0.resource_type', 'facility')
            ->assertJsonPath('0.destination', 'Barangay Hall')
            ->assertJsonPath('0.cell_number', '09123456789')
            ->assertJsonPath('0.email', 'contact@example.test')
            ->assertJsonPath('0.submitted_by.email', $this->user->email)
            ->assertJsonPath('0.address', '123 Main Street')
            ->assertJsonPath('0.attendees', 25)
            ->assertJsonPath('0.priority', 'normal')
            ->assertJsonPath('0.priority_category.name', 'Personal/other')
            ->assertJsonPath('0.priority_score', 1);
    }

    public function test_required_priority_document_is_audited_when_missing(): void
    {
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['priority_category_id'] = 2;

        $this->postJson('/api/bookings', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['priority_document']);

        $this->assertDatabaseHas('booking_priority_audits', [
            'booking_id' => null,
            'user_id' => $this->user->user_id,
            'priority_category_id' => 2,
            'document_status' => 'not_uploaded',
            'decision' => 'missing_document',
        ]);
        $this->assertDatabaseCount('booking_request', 0);
    }

    public function test_three_missing_high_tier_documents_create_an_admin_review_flag(): void
    {
        $this->createAdmin();
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['priority_category_id'] = 2;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson('/api/bookings', $payload)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['priority_document']);
        }

        $this->assertDatabaseHas('user_priority_review_flags', [
            'user_id' => $this->user->user_id,
            'failure_count' => 3,
            'cleared_at' => null,
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => User::query()->where('role', 'admin')->value('user_id'),
            'type' => 'PRIORITY_REVIEW_FLAG',
        ]);
    }

    public function test_required_document_keeps_regular_score_until_admin_verifies_it(): void
    {
        Storage::fake('priority_documents');
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['priority_category_id'] = 2;
        $payload['priority_document'] = UploadedFile::fake()->create(
            'emergency.pdf',
            20,
            'application/pdf'
        );

        $response = $this->post('/api/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('priority_document_status', 'pending')
            ->assertJsonPath('priority_score', 1);
        $bookingId = $response->json('booking_id');
        $documentPath = DB::table('booking_request')
            ->where('booking_id', $bookingId)
            ->value('priority_document_path');
        Storage::disk('priority_documents')->assertExists($documentPath);

        Sanctum::actingAs($this->createAdmin());
        $this->postJson("/api/admin/bookings/{$bookingId}/priority-document/review", [
            'decision' => 'verified',
        ])
            ->assertOk()
            ->assertJsonPath('document_status', 'verified')
            ->assertJsonPath('priority_score', 19)
            ->assertJsonPath('status', 'confirmed');
    }

    public function test_emergency_response_cannot_displace_a_confirmed_booking_before_verification(): void
    {
        Storage::fake('priority_documents');
        $existingBooking = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '11:00'
        );
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['priority_category_id'] = 2;
        $payload['priority_document'] = UploadedFile::fake()->create(
            'emergency.pdf',
            20,
            'application/pdf'
        );
        $response = $this->post('/api/bookings', $payload)
            ->assertStatus(202)
            ->assertJsonPath('booking.status', 'pending')
            ->assertJsonPath('priority_score', 1);
        $bookingId = $response->json('booking.booking_id');

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $existingBooking->booking_id,
            'status' => 'confirmed',
        ]);

        Sanctum::actingAs($this->createAdmin());
        $this->postJson("/api/admin/bookings/{$bookingId}/priority-document/review", [
            'decision' => 'verified',
        ])
            ->assertOk()
            ->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('priority_score', 19)
            ->assertJsonPath('resolution.confirmed', true)
            ->assertJsonPath('resolution.displaced_ids.0', $existingBooking->booking_id);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $existingBooking->booking_id,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('booking_priority_audits', [
            'booking_id' => $existingBooking->booking_id,
            'decision' => 'displaced_to_pending',
        ]);
    }

    public function test_emergency_document_expiry_keeps_booking_confirmed_at_regular_priority(): void
    {
        Storage::fake('priority_documents');
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['priority_category_id'] = 2;
        $payload['priority_document'] = UploadedFile::fake()->create(
            'emergency.pdf',
            20,
            'application/pdf'
        );
        $response = $this->post('/api/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('priority_score', 1);
        $bookingId = $response->json('booking_id');

        Carbon::setTestNow(Carbon::parse('2026-11-02 13:00:00', 'Asia/Manila'));
        $this->artisan('bookings:expire-emergency-priority-documents')
            ->assertSuccessful();

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'status' => 'confirmed',
            'priority_document_status' => 'overdue',
            'priority_score' => 1,
        ]);
        $this->assertDatabaseHas('booking_priority_audits', [
            'booking_id' => $bookingId,
            'decision' => 'emergency_document_expired',
        ]);
        $this->assertDatabaseHas('notifications', [
            'booking_id' => $bookingId,
            'type' => 'PRIORITY_DOCUMENT_OVERDUE',
        ]);
    }

    public function test_tier_two_booking_can_auto_confirm_within_24_hours_when_there_is_no_conflict(): void
    {
        Storage::fake('priority_documents');
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['priority_category_id'] = 3;
        $payload['priority_document'] = UploadedFile::fake()->create(
            'health-program.pdf',
            20,
            'application/pdf'
        );

        $this->post('/api/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('priority_document_status', 'pending')
            ->assertJsonPath('priority_score', 1);
    }

    public function test_tier_two_document_verification_does_not_displace_a_booking_starting_within_24_hours(): void
    {
        Storage::fake('priority_documents');
        $existingBooking = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '11:00'
        );
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['priority_category_id'] = 3;
        $payload['priority_document'] = UploadedFile::fake()->create(
            'health-program.pdf',
            20,
            'application/pdf'
        );
        $response = $this->post('/api/bookings', $payload)
            ->assertStatus(202)
            ->assertJsonPath('booking.status', 'pending')
            ->assertJsonPath('priority_score', 1);
        $bookingId = $response->json('booking.booking_id');

        Sanctum::actingAs($this->createAdmin());
        $this->postJson("/api/admin/bookings/{$bookingId}/priority-document/review", [
            'decision' => 'verified',
        ])
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('priority_score', 12)
            ->assertJsonPath('resolution.confirmed', false);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $existingBooking->booking_id,
            'status' => 'confirmed',
        ]);
    }

    public function test_vehicle_booking_details_include_the_hourly_rate_at_submission_time(): void
    {
        $vehicle = Resource::create([
            'name' => 'Backhoe',
            'type' => 'vehicle',
            'status' => 'available',
            'price_per_hour' => 2543,
        ]);
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['resource_id'] = $vehicle->resource_id;

        $this->postJson('/api/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('price_per_hour', '2543.00');

        $this->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonPath('0.price_per_hour', '2543.00');
        $this->assertDatabaseHas('booking_vehicles', [
            'resource_id' => $vehicle->resource_id,
            'price_per_hour' => 2543,
        ]);
    }

    public function test_multiple_vehicles_are_saved_as_one_booking_and_returned_together(): void
    {
        $navara = Resource::create([
            'name' => 'Nissan Navara',
            'type' => 'vehicle',
            'status' => 'available',
            'price_per_hour' => 1000,
        ]);
        $van = Resource::create([
            'name' => 'Toyota HiAce Van',
            'type' => 'vehicle',
            'status' => 'available',
            'price_per_hour' => 1500,
        ]);
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['resource_id'] = $navara->resource_id;
        $payload['resource_ids'] = [$navara->resource_id, $van->resource_id];

        $response = $this->postJson('/api/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('resource_id', $navara->resource_id)
            ->assertJsonPath('vehicles.0.name', 'Nissan Navara')
            ->assertJsonPath('vehicles.1.name', 'Toyota HiAce Van');

        $bookingId = $response->json('booking_id');
        $this->assertDatabaseCount('booking_request', 1);
        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $bookingId,
            'resource_id' => $navara->resource_id,
            'price_per_hour' => 1000,
        ]);
        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $bookingId,
            'resource_id' => $van->resource_id,
            'price_per_hour' => 1500,
        ]);

        $this->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonPath('0.resource_ids', [$navara->resource_id, $van->resource_id])
            ->assertJsonPath('0.resource_names', ['Nissan Navara', 'Toyota HiAce Van']);
    }

    public function test_multi_vehicle_request_rejects_facilities(): void
    {
        $vehicle = Resource::create([
            'name' => 'Ambulance #1',
            'type' => 'vehicle',
            'status' => 'available',
        ]);
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['resource_ids'] = [$this->resource->resource_id, $vehicle->resource_id];

        $this->postJson('/api/bookings', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['resource_ids']);

        $this->assertDatabaseCount('booking_request', 0);
    }

    public function test_multi_vehicle_request_rejects_duplicate_resource_ids(): void
    {
        $vehicle = Resource::create([
            'name' => 'Ambulance #1',
            'type' => 'vehicle',
            'status' => 'available',
        ]);
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['resource_ids'] = [$vehicle->resource_id, $vehicle->resource_id];

        $this->postJson('/api/bookings', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['resource_ids.1']);

        $this->assertDatabaseCount('booking_request', 0);
    }

    public function test_conflicts_on_secondary_vehicle_block_the_entire_request(): void
    {
        $navara = Resource::create([
            'name' => 'Nissan Navara',
            'type' => 'vehicle',
            'status' => 'available',
        ]);
        $van = Resource::create([
            'name' => 'Toyota HiAce Van',
            'type' => 'vehicle',
            'status' => 'available',
        ]);
        $dumpTruck = Resource::create([
            'name' => 'Dump Truck #1',
            'type' => 'vehicle',
            'status' => 'available',
        ]);
        $existing = BookingRequest::create([
            'user_id' => $this->user->user_id,
            'resource_id' => $dumpTruck->resource_id,
            'full_name' => 'Existing Requester',
            'purpose' => 'Test reservation',
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'start_time' => '08:00',
            'end_time' => '12:00',
            'status' => 'confirmed',
        ]);
        $existing->vehicles()->attach($van->resource_id, ['price_per_hour' => null]);

        $this->getJson('/api/bookings/availability?'.http_build_query([
            'resource_id' => $van->resource_id,
            'date' => '2026-11-02',
            'start_time' => '08:00',
            'end_time' => '09:00',
        ]))
            ->assertOk()
            ->assertJsonCount(0, 'available_slots');

        $this->getJson('/api/bookings/availability?'.http_build_query([
            'resource_id' => $van->resource_id,
            'date' => '2026-11-02',
            'start_time' => '12:30',
            'end_time' => '13:30',
        ]))
            ->assertOk()
            ->assertJsonPath('available_slots.0.start_time', '12:30');

        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['resource_id'] = $navara->resource_id;
        $payload['resource_ids'] = [$navara->resource_id, $van->resource_id];

        $this->postJson('/api/bookings', $payload)
            ->assertStatus(409)
            ->assertJsonPath('unavailable_vehicles.0.name', 'Toyota HiAce Van');

        $this->assertDatabaseCount('booking_request', 1);
    }

    public function test_approval_rechecks_conflicts_for_every_linked_vehicle(): void
    {
        $navara = Resource::create([
            'name' => 'Nissan Navara',
            'type' => 'vehicle',
            'status' => 'available',
        ]);
        $van = Resource::create([
            'name' => 'Toyota HiAce Van',
            'type' => 'vehicle',
            'status' => 'available',
        ]);
        $dumpTruck = Resource::create([
            'name' => 'Dump Truck #1',
            'type' => 'vehicle',
            'status' => 'available',
        ]);
        $existing = BookingRequest::create([
            'user_id' => $this->user->user_id,
            'resource_id' => $dumpTruck->resource_id,
            'full_name' => 'Existing Requester',
            'purpose' => 'Test reservation',
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'start_time' => '08:00',
            'end_time' => '12:00',
            'status' => 'confirmed',
        ]);
        $existing->vehicles()->attach($van->resource_id, ['price_per_hour' => null]);

        $request = BookingRequest::create([
            'user_id' => $this->user->user_id,
            'resource_id' => $navara->resource_id,
            'full_name' => 'Pending Requester',
            'purpose' => 'Test reservation',
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'start_time' => '08:00',
            'end_time' => '11:00',
            'status' => 'pending',
        ]);
        $request->vehicles()->sync([
            $navara->resource_id => ['price_per_hour' => null],
            $van->resource_id => ['price_per_hour' => null],
        ]);
        BookingRequest::create([
            'user_id' => $this->user->user_id,
            'resource_id' => $navara->resource_id,
            'full_name' => 'Next Day Requester',
            'purpose' => 'Test reservation',
            'start_date' => '2026-11-03',
            'end_date' => '2026-11-03',
            'start_time' => '08:00',
            'end_time' => '12:00',
            'status' => 'confirmed',
        ]);
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $this->patchJson("/api/bookings/{$request->booking_id}/status", [
            'status' => 'confirmed',
        ])
            ->assertStatus(422)
            ->assertJsonPath('unavailable_vehicles.0.name', 'Toyota HiAce Van')
            ->assertJsonPath('conflicts.0.resource_name', 'Toyota HiAce Van')
            ->assertJsonPath('conflicts.0.status', 'confirmed')
            ->assertJsonPath('conflicts.0.start_date', '2026-11-02')
            ->assertJsonPath('conflicts.0.start_time', '08:00')
            ->assertJsonPath('conflicts.0.buffer_minutes', 30)
            ->assertJsonPath('suggestions.0.start_time', '2026-11-02 12:30:00')
            ->assertJsonMissing(['start_time' => '2026-11-03 08:00:00']);
    }

    public function test_facility_booking_details_include_the_daily_rate_at_submission_time(): void
    {
        $facility = Resource::create([
            'name' => 'Community Hall',
            'type' => 'facility',
            'status' => 'available',
            'price_per_day' => 1500,
        ]);
        $payload = $this->bookingPayload('2026-11-02', '2026-11-03', '08:00', '17:00');
        $payload['resource_id'] = $facility->resource_id;

        $this->postJson('/api/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('price_per_day', '1500.00');

        $facility->update(['price_per_day' => 2000]);

        $this->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonPath('0.price_per_day', '1500.00');
    }

    public function test_confirmed_email_contains_the_soa_and_attaches_a_pdf(): void
    {
        $this->resource->update(['price_per_day' => 1500]);
        $booking = $this->createBooking('confirmed', '2026-11-02', '2026-11-03', '08:00', '17:00');
        $booking->update([
            'price_per_day' => 1500,
            'reference_id' => 'JBG-2026-0001',
        ]);
        $mail = new BookingApproved($booking, $this->user);

        $this->assertSame(3000.0, $mail->soa['amount']);
        $rendered = $mail->render();
        $this->assertStringContainsString('JBG-2026-0001', $rendered);
        $this->assertStringContainsString('Hello Existing Requester,', $rendered);
        $this->assertStringNotContainsString('Hello Booking Test User,', $rendered);
        $this->assertStringContainsString(
            'Your Statement of Account (SOA) is attached as a PDF.',
            $rendered
        );

        $attachment = $mail->attachments()[0];
        $pdf = $attachment->attachWith(
            fn () => null,
            fn ($data) => $data()
        );

        $this->assertSame('SOA-JBG-2026-0001.pdf', $attachment->as);
        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    public function test_booking_soa_uses_the_saved_vehicle_hourly_rate_and_rounds_up(): void
    {
        $vehicle = Resource::create([
            'name' => 'Backhoe',
            'type' => 'vehicle',
            'status' => 'available',
            'price_per_hour' => 200,
        ]);
        $booking = $this->createBooking('confirmed', '2026-11-02', '2026-11-02', '08:00', '09:01');
        $booking->update([
            'resource_id' => $vehicle->resource_id,
            'price_per_hour' => 200,
            'reference_id' => 'JBG-2026-0002',
        ]);

        $soa = app(BookingStatementOfAccount::class)->build($booking);

        $this->assertSame('2 billable hours', $soa['quantity_label']);
        $this->assertSame(400.0, $soa['amount']);
    }

    public function test_vehicle_soa_totals_all_selected_vehicles_using_saved_rates(): void
    {
        $navara = Resource::create([
            'name' => 'Nissan Navara',
            'type' => 'vehicle',
            'status' => 'available',
            'price_per_hour' => 1000,
        ]);
        $van = Resource::create([
            'name' => 'Toyota HiAce Van',
            'type' => 'vehicle',
            'status' => 'available',
            'price_per_hour' => 1500,
        ]);
        $booking = $this->createBooking('confirmed', '2026-11-02', '2026-11-02', '08:00', '11:00');
        $booking->update([
            'resource_id' => $navara->resource_id,
            'price_per_hour' => 1000,
            'reference_id' => 'JBG-2026-0003',
        ]);
        $booking->vehicles()->sync([
            $navara->resource_id => ['price_per_hour' => 1000],
            $van->resource_id => ['price_per_hour' => 1500],
        ]);

        $soa = app(BookingStatementOfAccount::class)->build($booking);

        $this->assertSame(['Nissan Navara', 'Toyota HiAce Van'], $soa['resource_names']);
        $this->assertSame(7500.0, $soa['amount']);
        $this->assertSame([3000.0, 4500.0], array_column($soa['charges'], 'amount'));

        $mail = new BookingApproved($booking, $this->user);
        $this->assertStringContainsString('Nissan Navara', $mail->render());
        $this->assertStringContainsString('Toyota HiAce Van', $mail->render());
        $this->assertStringContainsString('₱7,500.00', $mail->render());
    }

    public function test_rejection_email_renders_the_reason_provided(): void
    {
        $booking = $this->createBooking('rejected', '2026-11-02', '2026-11-02', '08:00', '10:00');
        $mail = new BookingRejected($booking, $this->user, 'Resource unavailable for maintenance.');

        $rendered = $mail->render();
        $this->assertStringContainsString('Booking request update', $rendered);
        $this->assertStringContainsString('Hello Existing Requester,', $rendered);
        $this->assertStringNotContainsString('Hello Booking Test User,', $rendered);
        $this->assertStringContainsString('Resource unavailable for maintenance.', $rendered);
    }

    public function test_approval_email_is_sent_to_the_email_entered_for_the_booking(): void
    {
        $booking = $this->createBooking('pending', '2026-11-02', '2026-11-02', '08:00', '10:00');
        $booking->update(['email' => 'requestor@gmail.com']);
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);
        config(['mail.default' => 'brevo']);
        Mail::fake();

        $this->patchJson("/api/bookings/{$booking->booking_id}/status", [
            'status' => 'approved',
        ])->assertOk()->assertJsonPath('email_notification_sent', true);

        Mail::assertSent(BookingApproved::class, fn (BookingApproved $mail) => $mail->hasTo('requestor@gmail.com'));
    }

    public function test_rejection_email_is_sent_to_the_email_entered_for_the_booking(): void
    {
        $booking = $this->createBooking('pending', '2026-11-02', '2026-11-02', '08:00', '10:00');
        $booking->update(['email' => 'requestor@gmail.com']);
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);
        config(['mail.default' => 'brevo']);
        Mail::fake();

        $this->patchJson("/api/bookings/{$booking->booking_id}/status", [
            'status' => 'rejected',
        ])->assertOk()->assertJsonPath('email_notification_sent', true);

        Mail::assertSent(BookingRejected::class, fn (BookingRejected $mail) => $mail->hasTo('requestor@gmail.com'));
    }

    public function test_booking_status_email_falls_back_to_the_account_email(): void
    {
        $booking = $this->createBooking('pending', '2026-11-02', '2026-11-02', '08:00', '10:00');
        $booking->update(['email' => null]);
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);
        config(['mail.default' => 'brevo']);
        Mail::fake();

        $this->patchJson("/api/bookings/{$booking->booking_id}/status", [
            'status' => 'approved',
        ])->assertOk()->assertJsonPath('email_notification_sent', true);

        Mail::assertSent(BookingApproved::class, fn (BookingApproved $mail) => $mail->hasTo($this->user->email));
    }

    public function test_missing_brevo_key_reports_that_status_email_was_not_sent(): void
    {
        $booking = $this->createBooking('pending', '2026-11-02', '2026-11-02', '08:00', '10:00');
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);
        config(['services.brevo.key' => null]);
        Mail::purge('brevo');

        $this->patchJson("/api/bookings/{$booking->booking_id}/status", [
            'status' => 'approved',
        ])
            ->assertOk()
            ->assertJsonPath('email_notification_sent', false)
            ->assertJsonPath(
                'email_notification_message',
                'The booking status changed, but its email notification could not be sent. Check the backend mail configuration.'
            );
    }

    public function test_conflicting_full_day_booking_returns_next_day_suggestion(): void
    {
        $this->createBooking('confirmed', '2026-11-02', '2026-11-02', '08:00', '17:00');

        $response = $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '17:00'
        ));

        $response
            ->assertStatus(409)
            ->assertJsonPath('conflict', true)
            ->assertJsonPath(
                'message',
                'The requested time slot conflicts with an existing confirmed booking.'
            )
            ->assertJsonPath('suggestions.0.start_time', '2026-11-03 08:00:00')
            ->assertJsonPath('suggestions.0.end_time', '2026-11-03 17:00:00')
            ->assertJsonPath('suggestions.0.label', 'Next available day, same time slot');
    }

    public function test_pending_booking_overlap_does_not_block_automatic_confirmation(): void
    {
        $this->createBooking('pending', '2026-11-02', '2026-11-02', '08:00', '12:00');

        $payload = $this->bookingPayload(
            '2026-11-02',
            '2026-11-02',
            '12:15',
            '12:45'
        );

        $this->postJson('/api/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('status', 'confirmed');

        $this->assertDatabaseCount('booking_request', 2);
    }

    public function test_confirmed_booking_overlap_cannot_be_overridden(): void
    {
        $this->createBooking('confirmed', '2026-11-02', '2026-11-02', '08:00', '12:00');

        $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '09:00'
        ))
            ->assertStatus(409)
            ->assertJsonPath('conflict_type', 'confirmed')
            ->assertJsonPath('suggestions.0.start_time', '2026-11-02 12:30:00');

        $this->assertDatabaseCount('booking_request', 1);
    }

    public function test_booking_creation_rejects_pending_conflict_override_payloads(): void
    {
        $this->createBooking('pending', '2026-11-02', '2026-11-02', '08:00', '12:00');

        $this->postJson('/api/bookings', array_merge(
            $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '09:00'),
            ['accept_pending_conflicts' => true]
        ))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['accept_pending_conflicts']);

        $this->assertDatabaseCount('booking_request', 1);
    }

    public function test_non_admins_cannot_set_booking_status_during_creation(): void
    {
        foreach (['user', 'staff', 'barangay_admin'] as $role) {
            $user = User::create([
                'full_name' => ucfirst($role).' User',
                'email' => $role.'-booking@example.test',
                'password_hash' => 'not-a-real-password',
                'role' => $role,
                'barangay' => 'Santo Nino',
            ]);

            Sanctum::actingAs($user);

            foreach (['approved', 'rejected'] as $status) {
                $this->postJson('/api/bookings', array_merge(
                    $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '09:00'),
                    ['status' => $status]
                ))
                    ->assertUnprocessable()
                    ->assertJsonValidationErrors(['status']);
            }
        }

        $this->assertDatabaseCount('booking_request', 0);
    }

    public function test_system_admin_cannot_set_booking_status_during_creation(): void
    {
        Sanctum::actingAs($this->createAdmin());

        $this->postJson('/api/bookings', array_merge(
            $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '09:00'),
            ['status' => 'approved']
        ))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->assertDatabaseCount('booking_request', 0);
    }

    public function test_barangay_admin_cannot_approve_or_reject_bookings_even_in_their_barangay(): void
    {
        $this->user->update(['barangay' => 'Santo Nino']);
        $approvedBooking = $this->createBooking('pending', '2026-11-02', '2026-11-02', '08:00', '09:00');
        $rejectedBooking = $this->createBooking('pending', '2026-11-02', '2026-11-02', '10:00', '11:00');
        $barangayAdmin = User::create([
            'full_name' => 'Santo Nino Admin',
            'email' => 'santo-nino-reviewer@example.test',
            'password_hash' => 'not-a-real-password',
            'role' => 'barangay_admin',
            'barangay' => 'Santo Nino',
        ]);
        Sanctum::actingAs($barangayAdmin);

        $this->patchJson("/api/bookings/{$approvedBooking->booking_id}/status", [
            'status' => 'approved',
        ])->assertForbidden();
        $this->patchJson("/api/bookings/{$rejectedBooking->booking_id}/status", [
            'status' => 'rejected',
        ])->assertForbidden();

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $approvedBooking->booking_id,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $rejectedBooking->booking_id,
            'status' => 'pending',
        ]);
    }

    public function test_regular_users_and_staff_cannot_review_booking_status(): void
    {
        foreach (['user', 'staff'] as $role) {
            $user = User::create([
                'full_name' => ucfirst($role).' User',
                'email' => $role.'-reviewer@example.test',
                'password_hash' => 'not-a-real-password',
                'role' => $role,
                'barangay' => 'Santo Nino',
            ]);
            $booking = $this->createBooking('pending', '2026-11-02', '2026-11-02', '08:00', '09:00');
            Sanctum::actingAs($user);

            $this->patchJson("/api/bookings/{$booking->booking_id}/status", [
                'status' => 'approved',
            ])->assertForbidden();

            $this->assertSame('pending', $booking->fresh()->status);
        }
    }

    public function test_manual_confirmation_does_not_get_blocked_by_another_pending_booking(): void
    {
        $request = $this->createBooking('pending', '2026-11-02', '2026-11-02', '08:00', '12:00');
        $this->createBooking('pending', '2026-11-02', '2026-11-02', '09:00', '11:00');
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $this->patchJson("/api/bookings/{$request->booking_id}/status", [
            'status' => 'approved',
        ])->assertOk()->assertJsonPath('status', 'confirmed');

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $request->booking_id,
            'status' => 'confirmed',
        ]);
    }

    public function test_buffer_before_an_existing_booking_is_enforced(): void
    {
        $this->createBooking('confirmed', '2026-11-02', '2026-11-02', '12:00', '13:00');

        $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-02',
            '2026-11-02',
            '11:15',
            '11:45'
        ))->assertStatus(409)->assertJsonPath('conflict', true);
    }

    public function test_approving_a_booking_rechecks_conflicts_and_returns_suggestions(): void
    {
        $this->createBooking('confirmed', '2026-11-02', '2026-11-02', '08:00', '12:00');
        $request = $this->createBooking(
            'pending',
            '2026-11-02',
            '2026-11-02',
            '11:00',
            '13:00'
        );
        $admin = User::create([
            'full_name' => 'Booking Test Admin',
            'email' => 'booking-admin@example.test',
            'password_hash' => 'not-a-real-password',
            'role' => 'admin',
        ]);
        Sanctum::actingAs($admin);

        $this->patchJson("/api/bookings/{$request->booking_id}/status", [
            'status' => 'approved',
        ])
            ->assertStatus(422)
            ->assertJsonPath('conflict', true)
            ->assertJsonStructure(['suggestions']);
    }

    public function test_request_starting_at_the_end_of_the_buffer_is_allowed(): void
    {
        $this->createBooking('confirmed', '2026-11-02', '2026-11-02', '08:00', '12:00');

        $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-02',
            '2026-11-02',
            '12:30',
            '13:30'
        ))->assertCreated();
    }

    private function createBooking(
        string $status,
        string $startDate,
        string $endDate,
        string $startTime,
        string $endTime
    ): BookingRequest {
        return BookingRequest::create([
            'user_id' => $this->user->user_id,
            'resource_id' => $this->resource->resource_id,
            'full_name' => 'Existing Requester',
            'purpose' => 'Test reservation',
            'start_date' => $startDate,
            'end_date' => $endDate,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'status' => $status,
        ]);
    }

    private function createAdmin(): User
    {
        return User::create([
            'full_name' => 'Booking Test Admin',
            'email' => 'booking-admin@example.test',
            'password_hash' => 'not-a-real-password',
            'role' => 'admin',
        ]);
    }

    private function bookingPayload(
        string $startDate,
        string $endDate,
        string $startTime,
        string $endTime
    ): array {
        return [
            'resource_id' => $this->resource->resource_id,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'purpose' => 'Test reservation',
            'priority_category_id' => 1,
        ];
    }
}
