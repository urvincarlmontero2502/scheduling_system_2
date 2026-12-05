<?php

namespace Tests\Feature;

use App\Models\SpecialEventTemplate;
use App\Models\User;
use App\Services\SpecialEventReservationSeeder;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SpecialEventMoveTest extends TestCase
{
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::disableForeignKeyConstraints();
        foreach ([
            'special_event_moves',
            'booking_vehicles',
            'resource_blocked_periods',
            'activity_logs',
            'booking_request',
            'special_event_templates',
            'resources',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();

        $this->createSchema();
        Carbon::setTestNow(Carbon::parse('2026-01-15 12:00:00', 'Asia/Manila'));

        $this->admin = User::create([
            'full_name' => 'System Admin',
            'email' => 'admin@example.test',
            'password_hash' => 'not-a-real-password',
            'role' => 'admin',
        ]);
        Sanctum::actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_sources_lists_upcoming_months_events_and_reservation_counts(): void
    {
        $templateId = $this->createTemplate(10, 11);
        $this->createSpecialEventBooking('2027-08-10', 1, $templateId);
        $this->createSpecialEventBooking('2027-08-11', 1, $templateId);

        $this->getJson('/api/admin/special-events/move/sources')
            ->assertOk()
            ->assertJsonPath('months.0.value', '2027-08')
            ->assertJsonPath('months.0.reservation_count', 2)
            ->assertJsonPath('months.0.events.0.template_id', $templateId)
            ->assertJsonPath('months.0.events.0.reservation_count', 2)
            ->assertJsonPath('months.0.events.0.dates.0.date', '2027-08-10')
            ->assertJsonPath('months.0.events.0.dates.1.date', '2027-08-11');
    }

    public function test_preview_preserves_the_day_and_time_and_can_select_only_specific_days(): void
    {
        $templateId = $this->createTemplate(10, 11);
        $this->createSpecialEventBooking('2027-08-10', 1, $templateId);
        $selectedBookingId = $this->createSpecialEventBooking('2027-08-11', 1, $templateId);

        $this->postJson('/api/admin/special-events/move/preview', $this->movePayload(
            $templateId,
            dates: ['2027-08-11'],
        ))
            ->assertOk()
            ->assertJsonPath('source_label', 'August 2027')
            ->assertJsonPath('target_label', 'September 2027')
            ->assertJsonPath('summary.total', 1)
            ->assertJsonPath('items.0.booking_id', $selectedBookingId)
            ->assertJsonPath('items.0.proposed.dates.start_date', '2027-09-11')
            ->assertJsonPath('items.0.proposed.dates.end_date', '2027-09-11')
            ->assertJsonPath('items.0.proposed.times.start_time', '07:00:00')
            ->assertJsonPath('items.0.proposed.times.end_time', '17:00:00')
            ->assertJsonPath('items.0.status', 'ready');
    }

    public function test_apply_moves_a_free_reservation_to_the_same_day_and_time(): void
    {
        $templateId = $this->createTemplate(10);
        $bookingId = $this->createSpecialEventBooking('2027-08-10', 1, $templateId);

        $this->postJson('/api/admin/special-events/move', $this->movePayload($templateId))
            ->assertOk()
            ->assertJsonPath('applied', true)
            ->assertJsonPath('items.0.status', 'ready')
            ->assertJsonPath('items.0.proposed.dates.start_date', '2027-09-10')
            ->assertJsonPath('items.0.proposed.times.start_time', '07:00:00')
            ->assertJsonPath('items.0.proposed.times.end_time', '17:00:00');

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'resource_id' => 1,
            'start_date' => '2027-09-10',
            'end_date' => '2027-09-10',
            'start_time' => '07:00:00',
            'end_time' => '17:00:00',
        ]);
    }

    public function test_moving_a_full_annual_occurrence_updates_its_future_schedule(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 12:00:00', 'Asia/Manila'));
        $template = SpecialEventTemplate::create([
            'name' => 'Community Festival',
            'start_year' => 2026,
            'start_month' => 12,
            'start_day' => 21,
            'end_month' => 12,
            'end_day' => 21,
            'resource_ids' => [1],
        ]);
        $bookingId = $this->createSpecialEventBooking('2026-12-21', 1, (int) $template->id);
        $this->createSpecialEventBooking('2027-12-21', 1, (int) $template->id);
        $this->createSpecialEventBooking('2028-12-21', 1, (int) $template->id);

        $this->postJson('/api/admin/special-events/move', [
            'source_year' => 2026,
            'source_month' => 12,
            'target_year' => 2027,
            'target_month' => 1,
            'template_ids' => [(int) $template->id],
            'dates' => [],
            'resolutions' => [],
        ])
            ->assertOk()
            ->assertJsonPath('applied', true)
            ->assertJsonPath('recurring_schedule_updated', true);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'start_date' => '2027-01-21',
        ]);
        $this->assertDatabaseMissing('booking_request', [
            'special_event_template_id' => $template->id,
            'start_date' => '2027-12-21',
        ]);
        $this->assertDatabaseMissing('booking_request', [
            'special_event_template_id' => $template->id,
            'start_date' => '2028-12-21',
        ]);

        $template->refresh();
        $this->assertSame(2027, (int) $template->start_year);
        $this->assertSame(1, (int) $template->start_month);
        $this->assertSame(21, (int) $template->start_day);
        $this->assertSame([1], $template->resource_ids);

        Carbon::setTestNow(Carbon::parse('2027-12-01 12:00:00', 'Asia/Manila'));
        app(SpecialEventReservationSeeder::class)->run();

        $this->assertDatabaseHas('booking_request', [
            'special_event_template_id' => $template->id,
            'resource_id' => 1,
            'start_date' => '2028-01-21',
        ]);
        $this->assertDatabaseMissing('booking_request', [
            'special_event_template_id' => $template->id,
            'start_date' => '2028-12-21',
        ]);
    }

    public function test_moving_only_part_of_an_annual_occurrence_keeps_its_schedule_unchanged(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 12:00:00', 'Asia/Manila'));
        $template = SpecialEventTemplate::create([
            'name' => 'Community Festival',
            'start_year' => 2026,
            'start_month' => 12,
            'start_day' => 21,
            'end_month' => 12,
            'end_day' => 22,
            'resource_ids' => [1],
        ]);
        $bookingId = $this->createSpecialEventBooking('2026-12-21', 1, (int) $template->id);
        $this->createSpecialEventBooking('2026-12-22', 1, (int) $template->id);

        $this->postJson('/api/admin/special-events/move', [
            'source_year' => 2026,
            'source_month' => 12,
            'target_year' => 2027,
            'target_month' => 1,
            'template_ids' => [(int) $template->id],
            'dates' => ['2026-12-21'],
            'resolutions' => [],
        ])
            ->assertOk()
            ->assertJsonPath('applied', true)
            ->assertJsonPath('recurring_schedule_updated', false);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'start_date' => '2027-01-21',
        ]);
        $this->assertDatabaseHas('special_event_templates', [
            'id' => $template->id,
            'start_month' => 12,
            'start_day' => 21,
            'end_day' => 22,
        ]);
    }

    public function test_conflict_suggestions_are_nearest_first_and_avoid_other_default_slots(): void
    {
        $templateId = $this->createTemplate(10, 12);
        $conflictedBookingId = $this->createSpecialEventBooking('2027-08-10', 1, $templateId);
        $this->createSpecialEventBooking('2027-08-12', 1, $templateId);
        $this->createConfirmedBooking('2027-09-10', 1, 'External booking');

        $response = $this->postJson('/api/admin/special-events/move/preview', $this->movePayload($templateId))
            ->assertOk()
            ->assertJsonPath('items.0.booking_id', $conflictedBookingId)
            ->assertJsonPath('items.0.status', 'needs_review')
            ->assertJsonPath('items.0.reason', 'conflict')
            ->assertJsonPath('items.0.conflicts.0.name', 'External booking')
            ->assertJsonPath('items.0.conflicts.0.priority_tier', 4);

        $sameResourceDates = collect($response->json('items.0.suggestions'))
            ->where('resource_id', 1)
            ->pluck('date')
            ->values()
            ->all();

        $this->assertSame(['2027-09-09', '2027-09-11'], array_slice($sameResourceDates, 0, 2));
        $this->assertNotContains('2027-09-12', $sameResourceDates);
    }

    public function test_apply_accepts_a_same_type_resource_and_logs_the_move(): void
    {
        $templateId = $this->createTemplate(10);
        $bookingId = $this->createSpecialEventBooking('2027-08-10', 1, $templateId);
        $this->createConfirmedBooking('2027-09-10', 1, 'External booking');

        $response = $this->postJson('/api/admin/special-events/move', $this->movePayload(
            $templateId,
            resolutions: [[
                'booking_id' => $bookingId,
                'resource_id' => 2,
                'date' => '2027-09-10',
            ]],
        ))
            ->assertOk()
            ->assertJsonPath('applied', true)
            ->assertJsonPath('items.0.status', 'resolved')
            ->assertJsonPath('items.0.proposed.resource.resource_id', 2)
            ->assertJsonPath('items.0.proposed.dates.start_date', '2027-09-10');

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'resource_id' => 2,
            'start_date' => '2027-09-10',
            'end_date' => '2027-09-10',
        ]);
        $this->assertDatabaseHas('special_event_moves', [
            'batch_id' => $response->json('batch_id'),
            'booking_id' => $bookingId,
            'original_resource_id' => 1,
            'original_date' => '2027-08-10',
            'new_resource_id' => 2,
            'new_date' => '2027-09-10',
            'moved_by' => $this->admin->user_id,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'special_event.moved',
            'subject_id' => $response->json('batch_id'),
        ]);
    }

    public function test_apply_accepts_the_same_resource_on_an_alternate_date(): void
    {
        $templateId = $this->createTemplate(10);
        $bookingId = $this->createSpecialEventBooking('2027-08-10', 1, $templateId);
        $this->createConfirmedBooking('2027-09-10', 1, 'External booking');

        $this->postJson('/api/admin/special-events/move', $this->movePayload(
            $templateId,
            resolutions: [[
                'booking_id' => $bookingId,
                'resource_id' => 1,
                'date' => '2027-09-11',
            ]],
        ))
            ->assertOk()
            ->assertJsonPath('items.0.status', 'resolved')
            ->assertJsonPath('items.0.proposed.dates.start_date', '2027-09-11');

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'resource_id' => 1,
            'start_date' => '2027-09-11',
        ]);
    }

    public function test_unresolved_conflicts_return_a_fresh_plan_without_writing(): void
    {
        $templateId = $this->createTemplate(10);
        $bookingId = $this->createSpecialEventBooking('2027-08-10', 1, $templateId);
        $this->createConfirmedBooking('2027-09-10', 1, 'External booking');

        $this->postJson('/api/admin/special-events/move', $this->movePayload($templateId))
            ->assertUnprocessable()
            ->assertJsonPath('applied', false)
            ->assertJsonPath('items.0.status', 'needs_review')
            ->assertJsonPath('items.0.reason', 'conflict');

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'resource_id' => 1,
            'start_date' => '2027-08-10',
        ]);
        $this->assertDatabaseCount('special_event_moves', 0);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_apply_rejects_a_resolution_for_a_different_resource_type(): void
    {
        $templateId = $this->createTemplate(10);
        $bookingId = $this->createSpecialEventBooking('2027-08-10', 1, $templateId);
        $this->createConfirmedBooking('2027-09-10', 1, 'External booking');

        $this->postJson('/api/admin/special-events/move', $this->movePayload(
            $templateId,
            resolutions: [[
                'booking_id' => $bookingId,
                'resource_id' => 3,
                'date' => '2027-09-10',
            ]],
        ))
            ->assertUnprocessable()
            ->assertJsonPath('applied', false)
            ->assertJsonPath('items.0.status', 'needs_review')
            ->assertJsonPath('items.0.reason', 'invalid_choice');

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'resource_id' => 1,
            'start_date' => '2027-08-10',
        ]);
        $this->assertDatabaseCount('special_event_moves', 0);
    }

    public function test_apply_rejects_a_resolution_outside_the_target_month(): void
    {
        $templateId = $this->createTemplate(10);
        $bookingId = $this->createSpecialEventBooking('2027-08-10', 1, $templateId);
        $this->createConfirmedBooking('2027-09-10', 1, 'External booking');

        $this->postJson('/api/admin/special-events/move', $this->movePayload(
            $templateId,
            resolutions: [[
                'booking_id' => $bookingId,
                'resource_id' => 2,
                'date' => '2027-10-10',
            ]],
        ))
            ->assertUnprocessable()
            ->assertJsonPath('items.0.reason', 'invalid_choice');

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'resource_id' => 1,
            'start_date' => '2027-08-10',
        ]);
        $this->assertDatabaseCount('special_event_moves', 0);
    }

    public function test_blocked_dates_are_flagged_during_preview(): void
    {
        $templateId = $this->createTemplate(10);
        $this->createSpecialEventBooking('2027-08-10', 1, $templateId);
        DB::table('resource_blocked_periods')->insert([
            'resource_id' => 1,
            'start_date' => '2027-09-10',
            'end_date' => '2027-09-10',
            'reason' => 'Maintenance',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/admin/special-events/move/preview', $this->movePayload($templateId))
            ->assertOk()
            ->assertJsonPath('items.0.status', 'needs_review')
            ->assertJsonPath('items.0.reason', 'blocked_date');
    }

    public function test_august_31_is_clamped_to_september_30(): void
    {
        $templateId = $this->createTemplate(31);
        $this->createSpecialEventBooking('2027-08-31', 1, $templateId);

        $this->postJson('/api/admin/special-events/move/preview', $this->movePayload($templateId))
            ->assertOk()
            ->assertJsonPath('items.0.proposed.dates.start_date', '2027-09-30')
            ->assertJsonPath('items.0.proposed.date_adjusted', true);
    }

    public function test_preview_does_not_fail_when_blocked_period_table_is_not_available(): void
    {
        $templateId = $this->createTemplate(10);
        $this->createSpecialEventBooking('2027-08-10', 1, $templateId);
        Schema::dropIfExists('resource_blocked_periods');

        $this->postJson('/api/admin/special-events/move/preview', $this->movePayload($templateId))
            ->assertOk()
            ->assertJsonPath('summary.total', 1);
    }

    public function test_preview_handles_many_reservations_moved_to_another_month(): void
    {
        $templateId = $this->createTemplate(...range(1, 31));
        for ($day = 1; $day <= 15; $day++) {
            $this->createSpecialEventBooking(
                sprintf('2027-08-%02d', $day),
                1,
                $templateId,
            );
        }

        $this->postJson('/api/admin/special-events/move/preview', [
            'source_year' => 2027,
            'source_month' => 8,
            'target_year' => 2027,
            'target_month' => 12,
            'template_ids' => [$templateId],
            'dates' => array_map(
                fn (int $day): string => sprintf('2027-08-%02d', $day),
                range(1, 15),
            ),
        ])
            ->assertOk()
            ->assertJsonCount(15, 'items')
            ->assertJsonPath('summary.total', 15)
            ->assertJsonPath('source_label', 'August 2027')
            ->assertJsonPath('target_label', 'December 2027');
    }

    public function test_target_month_must_differ_from_source_and_cannot_be_in_the_past(): void
    {
        $templateId = $this->createTemplate(10);
        $this->createSpecialEventBooking('2027-08-10', 1, $templateId);

        $this->postJson('/api/admin/special-events/move/preview', [
            ...$this->movePayload($templateId),
            'target_month' => 8,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('target_month');

        $this->postJson('/api/admin/special-events/move/preview', [
            ...$this->movePayload($templateId),
            'target_year' => 2025,
            'target_month' => 12,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('target_month');
    }

    public function test_non_admin_users_cannot_use_move_endpoints(): void
    {
        $staff = User::create([
            'full_name' => 'Staff User',
            'email' => 'staff@example.test',
            'password_hash' => 'not-a-real-password',
            'role' => 'staff',
        ]);
        Sanctum::actingAs($staff);

        $this->getJson('/api/admin/special-events/move/sources')
            ->assertForbidden();
    }

    public function test_annual_seeder_does_not_recreate_a_moved_occurrence(): void
    {
        $templateId = $this->createTemplate(10);
        $bookingId = $this->createSpecialEventBooking('2027-08-10', 1, $templateId);

        $this->postJson('/api/admin/special-events/move', $this->movePayload($templateId))
            ->assertOk();

        app(SpecialEventReservationSeeder::class)->run();

        $this->assertDatabaseMissing('booking_request', [
            'resource_id' => 1,
            'start_date' => '2027-08-10',
            'special_event_template_id' => $templateId,
        ]);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'resource_id' => 1,
            'start_date' => '2027-09-10',
        ]);
    }

    public function test_moving_back_to_the_original_template_slot_removes_the_stale_move_record(): void
    {
        $templateId = $this->createTemplate(10);
        $bookingId = $this->createSpecialEventBooking('2027-09-10', 1, $templateId);
        $this->insertMoveHistory($bookingId, $templateId, '2027-08-10', '2027-09-10');

        $response = $this->postJson('/api/admin/special-events/move', $this->movePayload(
            $templateId,
            sourceMonth: 9,
            targetMonth: 8,
        ))->assertOk();

        $this->assertDatabaseMissing('special_event_moves', [
            'booking_id' => $bookingId,
            'original_resource_id' => 1,
            'original_date' => '2027-08-10',
            'new_date' => '2027-09-10',
        ]);
        $this->assertDatabaseHas('special_event_moves', [
            'batch_id' => $response->json('batch_id'),
            'booking_id' => $bookingId,
            'original_date' => '2027-09-10',
            'new_date' => '2027-08-10',
        ]);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'resource_id' => 1,
            'start_date' => '2027-08-10',
        ]);
    }

    public function test_deleting_a_template_removes_its_move_history(): void
    {
        $templateId = $this->createTemplate(10);
        $bookingId = $this->createSpecialEventBooking('2027-09-10', 1, $templateId);
        $this->insertMoveHistory($bookingId, $templateId, '2027-08-10', '2027-09-10');

        $this->deleteJson("/api/special-events/{$templateId}")
            ->assertOk();

        $this->assertDatabaseMissing('special_event_moves', [
            'template_id' => $templateId,
        ]);
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id('user_id');
            $table->string('full_name');
            $table->string('email');
            $table->string('password_hash');
            $table->string('role');
            $table->timestamp('deleted_at')->nullable();
        });

        Schema::create('resources', function (Blueprint $table) {
            $table->id('resource_id');
            $table->string('name');
            $table->string('type');
            $table->string('resource_type');
            $table->string('status');
            $table->unsignedInteger('buffer_minutes')->default(30);
            $table->timestamp('deleted_at')->nullable();
        });

        Schema::create('special_event_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedSmallInteger('start_year');
            $table->unsignedTinyInteger('start_month');
            $table->unsignedTinyInteger('start_day');
            $table->unsignedTinyInteger('end_month');
            $table->unsignedTinyInteger('end_day');
            $table->json('resource_ids');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('booking_request', function (Blueprint $table) {
            $table->id('booking_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('resource_id');
            $table->string('full_name');
            $table->string('purpose')->nullable();
            $table->string('destination')->nullable();
            $table->date('start_date');
            $table->date('end_date');
            $table->string('start_time')->nullable();
            $table->string('end_time')->nullable();
            $table->string('status');
            $table->boolean('is_special_event');
            $table->unsignedBigInteger('special_event_template_id')->nullable();
            $table->integer('priority_score')->nullable();
            $table->unsignedTinyInteger('priority_tier')->default(4);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });

        Schema::create('booking_vehicles', function (Blueprint $table) {
            $table->unsignedBigInteger('booking_id');
            $table->unsignedBigInteger('resource_id');
            $table->decimal('price_per_hour', 10, 2)->nullable();
            $table->unsignedInteger('duration_minutes')->nullable();
            $table->primary(['booking_id', 'resource_id']);
        });
        Schema::create('booking_facilities', function (Blueprint $table) {
            $table->unsignedBigInteger('booking_id');
            $table->unsignedBigInteger('resource_id');
            $table->decimal('price_per_day', 10, 2)->nullable();
            $table->primary(['booking_id', 'resource_id']);
        });

        Schema::create('resource_blocked_periods', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resource_id');
            $table->date('start_date');
            $table->date('end_date');
            $table->string('reason')->nullable();
            $table->timestamps();
        });

        Schema::create('special_event_moves', function (Blueprint $table) {
            $table->id();
            $table->uuid('batch_id');
            $table->unsignedBigInteger('booking_id');
            $table->unsignedBigInteger('template_id')->nullable();
            $table->unsignedBigInteger('original_resource_id');
            $table->date('original_date');
            $table->unsignedBigInteger('new_resource_id');
            $table->date('new_date');
            $table->unsignedBigInteger('moved_by')->nullable();
            $table->timestamps();
            $table->index(['template_id', 'original_resource_id', 'original_date']);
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

        DB::table('resources')->insert([
            ['resource_id' => 1, 'name' => 'Gym A', 'type' => 'facility', 'resource_type' => 'gym', 'status' => 'available'],
            ['resource_id' => 2, 'name' => 'Gym B', 'type' => 'facility', 'resource_type' => 'gym', 'status' => 'available'],
            ['resource_id' => 3, 'name' => 'Truck', 'type' => 'vehicle', 'resource_type' => 'truck', 'status' => 'available'],
        ]);
    }

    private function createTemplate(int $startDay, ?int $endDay = null): int
    {
        $template = SpecialEventTemplate::create([
            'name' => 'Community Festival',
            'start_year' => 2027,
            'start_month' => 8,
            'start_day' => $startDay,
            'end_month' => 8,
            'end_day' => $endDay ?? $startDay,
            'resource_ids' => [1],
        ]);

        return (int) $template->id;
    }

    private function createSpecialEventBooking(string $date, int $resourceId, int $templateId): int
    {
        return $this->createBooking($date, $resourceId, true, $templateId, 'Community Festival');
    }

    private function createConfirmedBooking(string $date, int $resourceId, string $name): int
    {
        return $this->createBooking($date, $resourceId, false, null, $name);
    }

    private function createBooking(
        string $date,
        int $resourceId,
        bool $specialEvent,
        ?int $templateId,
        string $name,
    ): int {
        return (int) DB::table('booking_request')->insertGetId([
            'user_id' => $this->admin->user_id,
            'resource_id' => $resourceId,
            'full_name' => $name,
            'purpose' => 'Official event',
            'start_date' => $date,
            'end_date' => $date,
            'start_time' => '07:00:00',
            'end_time' => '17:00:00',
            'status' => 'confirmed',
            'is_special_event' => $specialEvent,
            'special_event_template_id' => $templateId,
            'priority_score' => 4,
            'priority_tier' => 4,
            'created_at' => now(),
        ], 'booking_id');
    }

    private function movePayload(
        int $templateId,
        int $sourceMonth = 8,
        int $targetMonth = 9,
        array $dates = [],
        array $resolutions = [],
    ): array {
        return [
            'source_year' => 2027,
            'source_month' => $sourceMonth,
            'target_year' => 2027,
            'target_month' => $targetMonth,
            'template_ids' => [$templateId],
            'dates' => $dates,
            'resolutions' => $resolutions,
        ];
    }

    private function insertMoveHistory(
        int $bookingId,
        int $templateId,
        string $originalDate,
        string $newDate,
    ): void {
        DB::table('special_event_moves')->insert([
            'batch_id' => (string) str()->uuid(),
            'booking_id' => $bookingId,
            'template_id' => $templateId,
            'original_resource_id' => 1,
            'original_date' => $originalDate,
            'new_resource_id' => 1,
            'new_date' => $newDate,
            'moved_by' => $this->admin->user_id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
