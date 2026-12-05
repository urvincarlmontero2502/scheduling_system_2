<?php

namespace Tests\Feature;

use App\Mail\BookingPriorityEventUpdate;
use App\Models\User;
use App\Services\BrevoSmsSender;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\TestCase;

class PriorityEventPlannerTest extends TestCase
{
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::disableForeignKeyConstraints();
        foreach ([
            'booking_vehicles',
            'booking_facilities',
            'resource_blocked_periods',
            'activity_logs',
            'notifications',
            'system_settings',
            'priority_event_batches',
            'special_event_templates',
            'booking_request',
            'resources',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();
        $this->createSchema();
        $this->travelTo(Carbon::parse('2026-03-01 12:00:00', 'Asia/Manila'));

        $this->admin = User::create([
            'full_name' => 'System Admin',
            'email' => 'admin@example.test',
            'password_hash' => 'not-a-real-password',
            'role' => 'admin',
        ]);
        Sanctum::actingAs($this->admin);

        DB::table('resources')->insert([
            ['resource_id' => 1, 'name' => 'Hall A', 'type' => 'facility', 'resource_type' => 'hall', 'status' => 'available', 'buffer_minutes' => 0],
            ['resource_id' => 2, 'name' => 'Hall B', 'type' => 'facility', 'resource_type' => 'hall', 'status' => 'available', 'buffer_minutes' => 0],
            ['resource_id' => 3, 'name' => 'Truck A', 'type' => 'vehicle', 'resource_type' => 'truck', 'status' => 'available', 'buffer_minutes' => 0],
        ]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_preview_orders_conflicts_by_tier_then_creation_time_and_plans_without_saving(): void
    {
        $first = $this->createBooking(resourceId: 1, tier: 1, createdAt: '2026-03-01 09:00:00');
        $second = $this->createBooking(resourceId: 1, tier: 1, createdAt: '2026-03-01 09:00:00');
        $lowerPriority = $this->createBooking(resourceId: 1, tier: 2, createdAt: '2026-03-01 07:00:00');

        $this->postJson('/api/admin/priority-events/preview', $this->payload())
            ->assertOk()
            ->assertJsonPath('mode', 'auto')
            ->assertJsonPath('summary.affected', 3)
            ->assertJsonPath('items.0.booking_id', $first)
            ->assertJsonPath('items.0.status', 'planned')
            ->assertJsonPath('items.0.proposed.start_time', '08:00:00')
            ->assertJsonPath('items.1.booking_id', $second)
            ->assertJsonPath('items.2.booking_id', $lowerPriority)
            ->assertJsonPath('items.2.status', 'planned');

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $first,
            'start_date' => '2026-03-10',
            'start_time' => '09:00:00',
        ]);
    }

    public function test_candidate_ranking_prefers_the_same_day_alternative_resource_when_the_original_resource_is_blocked(): void
    {
        $bookingId = $this->createBooking(resourceId: 1);
        DB::table('resource_blocked_periods')->insert([
            'resource_id' => 1,
            'start_date' => '2026-03-10',
            'end_date' => '2026-03-10',
            'reason' => 'Unavailable',
        ]);

        $response = $this->postJson('/api/admin/priority-events/preview', $this->payload())->assertOk();
        $proposal = $response->json('items.0.proposed');

        $this->assertSame($bookingId, $response->json('items.0.booking_id'));
        $this->assertSame(2, $proposal['resource_ids'][0], json_encode($proposal));
        $this->assertSame('09:00:00', $proposal['start_time'], json_encode($proposal));
        $this->assertTrue($proposal['resource_changed'], json_encode($proposal));
    }

    public function test_all_day_booking_can_use_an_alternative_resource_on_the_same_day(): void
    {
        $bookingId = $this->createBooking(resourceId: 1, startTime: null, endTime: null);

        $response = $this->postJson('/api/admin/priority-events/preview', $this->payload())
            ->assertOk()
            ->assertJsonPath('items.0.booking_id', $bookingId)
            ->assertJsonPath('items.0.status', 'planned')
            ->assertJsonPath('items.0.proposed.start_date', '2026-03-10')
            ->assertJsonPath('items.0.proposed.resource_ids.0', 2)
            ->assertJsonPath('items.0.proposed.start_time', null)
            ->assertJsonPath('items.0.proposed.end_time', null);

        $this->assertSame(0, $response->json('items.0.proposed.days_moved'));
    }

    #[DataProvider('candidateSearchBoundaryCases')]
    public function test_candidate_search_reaches_each_day_boundary(string $expectedDate, array $blockedRanges): void
    {
        $this->createBooking(resourceId: 1);

        foreach ([1, 2] as $resourceId) {
            foreach ($blockedRanges as [$startDate, $endDate]) {
                DB::table('resource_blocked_periods')->insert([
                    'resource_id' => $resourceId,
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'reason' => 'Outside the candidate boundary under test',
                ]);
            }
        }

        $this->postJson('/api/admin/priority-events/preview', $this->payload())
            ->assertOk()
            ->assertJsonPath('items.0.proposed.start_date', $expectedDate);
    }

    public static function candidateSearchBoundaryCases(): array
    {
        return [
            'seven days before' => [
                '2026-03-03',
                [['2026-03-04', '2026-03-17']],
            ],
            'day before' => [
                '2026-03-09',
                [['2026-03-03', '2026-03-08'], ['2026-03-10', '2026-03-17']],
            ],
            'day after' => [
                '2026-03-11',
                [['2026-03-03', '2026-03-10'], ['2026-03-12', '2026-03-17']],
            ],
            'seven days after' => [
                '2026-03-17',
                [['2026-03-03', '2026-03-16']],
            ],
        ];
    }

    public function test_review_preview_returns_the_top_five_valid_candidates(): void
    {
        $this->createBooking(resourceId: 1);

        $this->postJson('/api/admin/priority-events/preview', $this->payload(mode: 'review'))
            ->assertOk()
            ->assertJsonPath('items.0.status', 'needs_review')
            ->assertJsonPath('items.0.proposed', null)
            ->assertJsonCount(5, 'items.0.candidates')
            ->assertJsonPath('items.0.candidates.0.start_time', '08:00:00');
    }

    public function test_buffer_conflicts_are_detected_and_one_time_special_events_require_a_decision(): void
    {
        DB::table('resources')->where('resource_id', 1)->update(['buffer_minutes' => 30]);
        $this->createBooking(
            resourceId: 1,
            startTime: '10:15:00',
            endTime: '11:00:00',
            specialEvent: true,
        );

        $this->postJson('/api/admin/priority-events/preview', $this->payload())
            ->assertOk()
            ->assertJsonPath('can_apply', false)
            ->assertJsonPath('summary.blockers', 0)
            ->assertJsonPath('summary.needs_decision', 1)
            ->assertJsonPath('items.0.status', 'needs_decision')
            ->assertJsonPath('items.0.available_actions.0', 'relocate');
    }

    public function test_template_backed_annual_special_events_are_relocatable_but_unplaceable_bookings_are_reported(): void
    {
        $annual = $this->createBooking(
            resourceId: 1,
            specialEvent: true,
            templateId: 7,
        );
        DB::table('resource_blocked_periods')->insert([
            'resource_id' => 1,
            'start_date' => '2026-03-03',
            'end_date' => '2026-03-20',
            'reason' => 'Unavailable',
        ]);
        DB::table('resource_blocked_periods')->insert([
            'resource_id' => 2,
            'start_date' => '2026-03-03',
            'end_date' => '2026-03-20',
            'reason' => 'Unavailable',
        ]);

        $this->postJson('/api/admin/priority-events/preview', $this->payload())
            ->assertOk()
            ->assertJsonPath('can_apply', true)
            ->assertJsonPath('summary.planned', 0)
            ->assertJsonPath('summary.unplaced', 1)
            ->assertJsonPath('items.0.booking_id', $annual)
            ->assertJsonPath('items.0.status', 'unplaced');
    }

    #[DataProvider('augustGymPreviewFixtures')]
    public function test_august_preview_matches_the_reusable_gym_fixtures(
        string $scenarioFixture,
        string $expectedFixture,
        bool $withoutThirdGymSlot,
    ): void {
        $fixture = $this->jsonFixture($scenarioFixture);
        $this->createAugustGymScenario($fixture, $withoutThirdGymSlot);

        $response = $this->postJson('/api/admin/priority-events/preview', $fixture['request'])
            ->assertOk();

        $this->assertSame($this->jsonFixture($expectedFixture), $response->json());
    }

    public function test_limited_capacity_fixture_gives_the_only_fitting_slot_to_tier_one(): void
    {
        $fixture = $this->jsonFixture('priority-event-august-gym-limited-capacity-scenario.json');
        $this->createAugustLimitedCapacityScenario($fixture);

        $response = $this->postJson('/api/admin/priority-events/preview', $fixture['request'])
            ->assertOk();

        $this->assertSame(
            $this->jsonFixture('priority-event-august-gym-limited-capacity-preview.json'),
            $response->json(),
        );
        $this->assertSame(1, $response->json('summary.planned'));
        $this->assertSame(1, $response->json('summary.unplaced'));
        $this->assertSame(1, $response->json('items.0.priority_tier'));
        $this->assertSame(2, $response->json('items.0.proposed.resource_ids.0'));
        $this->assertSame('unplaced', $response->json('items.1.status'));
    }

    public function test_review_preview_matches_the_reusable_top_five_candidate_fixture(): void
    {
        $fixture = $this->jsonFixture('priority-event-review-top-five-scenario.json');
        $this->createAugustGymScenario($fixture, withoutThirdGymSlot: false);

        $response = $this->postJson('/api/admin/priority-events/preview', $fixture['request'])
            ->assertOk();

        $this->assertSame(
            $this->jsonFixture('priority-event-review-top-five-preview.json'),
            $response->json(),
        );
        foreach ($response->json('items') as $item) {
            $this->assertCount(5, $item['candidates']);
            foreach ($item['candidates'] as $candidate) {
                $this->assertArrayHasKey('days_moved', $candidate);
                $this->assertArrayHasKey('resource_changed', $candidate);
                $this->assertArrayHasKey('minutes_moved', $candidate);
            }
        }
    }

    public static function augustGymPreviewFixtures(): array
    {
        return [
            'second gym available' => [
                'priority-event-august-gym-scenario.json',
                'priority-event-august-gym-preview.json',
                false,
            ],
            'sports session has no available candidate' => [
                'priority-event-august-gym-scenario.json',
                'priority-event-august-gym-no-candidate-preview.json',
                true,
            ],
        ];
    }

    public function test_apply_requires_an_explicit_decision_for_every_one_time_special_event(): void
    {
        $bookingId = $this->createBooking(resourceId: 1, specialEvent: true);

        $this->postJson('/api/admin/priority-events', $this->payload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('special_event_decisions')
            ->assertJsonPath(
                'errors.special_event_decisions.0',
                'Choose relocate, keep, or cancel for every one-time special event in the plan.',
            );

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'status' => 'confirmed',
            'start_time' => '09:00:00',
        ]);
        $this->assertDatabaseCount('priority_event_batches', 0);
    }

    public function test_keep_decision_rejects_that_resource_but_applies_the_event_to_other_resources(): void
    {
        $bookingId = $this->createBooking(resourceId: 1, specialEvent: true);

        $this->postJson('/api/admin/priority-events', [
            ...$this->payload(resourceIds: [1, 2]),
            'special_event_decisions' => [
                ['booking_id' => $bookingId, 'action' => 'keep'],
            ],
        ])->assertOk()
            ->assertJsonPath('applied', true)
            ->assertJsonPath('priority_event.resource_ids.0', 2)
            ->assertJsonPath('priority_event.rejected_resource_ids.0', 1)
            ->assertJsonPath('summary.kept_special_events', 1);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'resource_id' => 1,
            'status' => 'confirmed',
            'start_time' => '09:00:00',
        ]);
        $this->assertDatabaseHas('booking_request', [
            'priority_event_batch_id' => DB::table('priority_event_batches')->value('batch_id'),
            'resource_id' => 2,
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseMissing('booking_request', [
            'priority_event_batch_id' => DB::table('priority_event_batches')->value('batch_id'),
            'resource_id' => 1,
        ]);
    }

    public function test_cancel_decision_notifies_the_requester_and_undo_restores_the_one_time_event(): void
    {
        Mail::fake();
        $requester = $this->createRequester();
        $bookingId = $this->createBooking(resourceId: 1, specialEvent: true, userId: $requester->user_id);

        $batchId = $this->postJson('/api/admin/priority-events', [
            ...$this->payload(),
            'special_event_decisions' => [
                ['booking_id' => $bookingId, 'action' => 'cancel'],
            ],
        ])->assertOk()
            ->assertJsonPath('applied', true)
            ->assertJsonPath('summary.cancelled_special_events', 1)
            ->json('batch_id');

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'status' => 'cancelled',
            'priority_decision' => 'priority_event_cancelled',
            'cancellation_reason' => "Your one-time special event booking #{$bookingId} was cancelled to accommodate the priority event: Priority visit.",
        ]);
        $this->assertDatabaseHas('notifications', [
            'booking_id' => $bookingId,
            'user_id' => $requester->user_id,
            'type' => 'SPECIAL_EVENT_CANCELLED',
        ]);
        $this->assertDatabaseHas('priority_event_batches', [
            'batch_id' => $batchId,
            'status' => 'applied',
        ]);

        $this->postJson("/api/admin/priority-events/{$batchId}/undo")
            ->assertOk()
            ->assertJsonPath('undone', true);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'status' => 'confirmed',
            'priority_decision' => 'regular_priority',
        ]);
    }

    public function test_review_mode_relocates_a_one_time_special_event_only_to_a_server_suggested_placement(): void
    {
        $bookingId = $this->createBooking(resourceId: 1, specialEvent: true);
        $reviewPayload = $this->payload(mode: 'review');
        $suggestion = $this->postJson('/api/admin/priority-events/preview', $reviewPayload)
            ->assertOk()
            ->assertJsonPath('items.0.status', 'needs_decision')
            ->json('items.0.candidates.0');

        $this->postJson('/api/admin/priority-events', [
            ...$reviewPayload,
            'special_event_decisions' => [
                ['booking_id' => $bookingId, 'action' => 'relocate'],
            ],
            'resolutions' => [$this->resolution($bookingId, $suggestion)],
        ])->assertOk()
            ->assertJsonPath('applied', true)
            ->assertJsonPath('summary.relocated', 1);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'resource_id' => $suggestion['resource_ids'][0],
            'status' => 'confirmed',
            'priority_decision' => 'priority_event_relocated',
        ]);
    }

    public function test_only_super_admins_can_preview_priority_events(): void
    {
        $staff = User::create([
            'full_name' => 'Barangay Admin',
            'email' => 'barangay@example.test',
            'password_hash' => 'not-a-real-password',
            'role' => 'barangay_admin',
        ]);
        Sanctum::actingAs($staff);

        $this->postJson('/api/admin/priority-events/preview', $this->payload())
            ->assertForbidden();
    }

    public function test_unavailable_priority_event_resources_prevent_the_plan(): void
    {
        DB::table('resources')->where('resource_id', 1)->update(['status' => 'maintenance']);

        $this->postJson('/api/admin/priority-events/preview', $this->payload())
            ->assertOk()
            ->assertJsonPath('can_apply', false)
            ->assertJsonPath('blockers.0.reason', 'priority_resource_unavailable');
    }

    public function test_an_existing_priority_event_reservation_cannot_be_replaced(): void
    {
        $this->applyPriorityEvent();

        $this->postJson('/api/admin/priority-events/preview', $this->payload())
            ->assertOk()
            ->assertJsonPath('can_apply', false)
            ->assertJsonPath('summary.blockers', 1)
            ->assertJsonPath('blockers.0.reason', 'existing_priority_event_reservation')
            ->assertJsonCount(0, 'items');
    }

    public function test_auto_apply_moves_bookings_reserves_the_priority_event_and_notifies_requesters(): void
    {
        Mail::fake();
        $requester = $this->createRequester();
        $bookingId = $this->createBooking(resourceId: 1, userId: $requester->user_id);

        $response = $this->postJson('/api/admin/priority-events', $this->payload())
            ->assertOk()
            ->assertJsonPath('applied', true)
            ->assertJsonPath('summary.relocated', 1)
            ->assertJsonPath('summary.reservations', 1);
        $batchId = $response->json('batch_id');

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'resource_id' => 1,
            'status' => 'confirmed',
            'start_time' => '08:00:00',
            'priority_decision' => 'priority_event_relocated',
        ]);
        $this->assertDatabaseHas('booking_request', [
            'priority_event_batch_id' => $batchId,
            'resource_id' => 1,
            'status' => 'confirmed',
        ]);
        $reservation = DB::table('booking_request')
            ->where('priority_event_batch_id', $batchId)
            ->first();
        $this->assertSame('2026-03-10', Carbon::parse($reservation->start_date)->toDateString());
        $this->assertSame('09:00', $reservation->start_time);
        $this->assertDatabaseHas('priority_event_batches', [
            'batch_id' => $batchId,
            'reason' => 'Priority visit',
            'mode' => 'auto',
            'status' => 'applied',
        ]);
        $this->assertDatabaseHas('notifications', [
            'booking_id' => $bookingId,
            'user_id' => $requester->user_id,
            'type' => 'BOOKING_RELOCATED',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'priority_event.applied',
            'subject_id' => $batchId,
        ]);
        Mail::assertSent(
            BookingPriorityEventUpdate::class,
            fn (BookingPriorityEventUpdate $mail): bool => $mail->hasTo($requester->email),
        );

        $batch = DB::table('priority_event_batches')->where('batch_id', $batchId)->first();
        $moves = json_decode($batch->moves, true);
        $this->assertSame('moved', $moves[0]['status']);
        $this->assertSame('priority_event_reservation', $moves[1]['type']);
    }

    public function test_apply_relocates_annual_special_event_preserves_its_tier_and_resets_future_reminders(): void
    {
        $annualBookingId = $this->createBooking(
            resourceId: 1,
            tier: 3,
            specialEvent: true,
            templateId: 7,
        );
        DB::table('booking_request')->where('booking_id', $annualBookingId)->update([
            'reminder_sent_at' => '2026-03-01 10:00:00',
            'reminder_sms_sent_at' => '2026-03-01 10:30:00',
        ]);

        $batchId = $this->postJson('/api/admin/priority-events', $this->payload())
            ->assertOk()
            ->assertJsonPath('applied', true)
            ->json('batch_id');

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $annualBookingId,
            'special_event_template_id' => 7,
            'priority_tier' => 3,
            'priority_decision' => 'priority_event_relocated',
            'reminder_sent_at' => null,
            'reminder_sms_sent_at' => null,
        ]);
        $moves = json_decode(
            DB::table('priority_event_batches')->where('batch_id', $batchId)->value('moves'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $this->assertSame(3, $moves[0]['before']['priority_tier']);
        $this->assertSame('2026-03-01 10:00:00', $moves[0]['before']['reminder_sent_at']);
        $this->assertSame('2026-03-01 10:30:00', $moves[0]['before']['reminder_sms_sent_at']);
    }

    public function test_relocation_sends_sms_update_when_system_sms_is_enabled(): void
    {
        Mail::fake();
        config([
            'services.brevo.key' => 'test-api-key',
            'services.brevo.sms_sender' => 'Jabonga',
        ]);
        DB::table('system_settings')->insert([
            'key' => 'booking_reminder_sms_enabled',
            'value' => '1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $requester = $this->createRequester();
        $bookingId = $this->createBooking(resourceId: 1, userId: $requester->user_id);
        DB::table('booking_request')->where('booking_id', $bookingId)->update([
            'cell_number' => '09171234567',
        ]);
        $requests = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$method, $url, $options];

            return new MockResponse('{"messageId":123,"reference":"test"}', ['http_code' => 201]);
        });
        app()->instance(BrevoSmsSender::class, new BrevoSmsSender($client));

        $this->postJson('/api/admin/priority-events', $this->payload())
            ->assertOk()
            ->assertJsonPath('summary.relocated', 1);

        $this->assertCount(1, $requests);
        $this->assertSame('POST', $requests[0][0]);
        $this->assertSame('https://api.brevo.com/v3/transactionalSMS/sms', $requests[0][1]);
        $smsPayload = json_decode($requests[0][2]['body'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('+639171234567', $smsPayload['recipient']);
        $this->assertSame('booking-update', $smsPayload['tag']);
        $this->assertStringContainsString('moved to', $smsPayload['content']);
    }

    public function test_returns_409_when_review_picks_overlap_and_leaves_everything_unchanged(): void
    {
        $firstBookingId = $this->createBooking(resourceId: 1);
        $secondBookingId = $this->createBooking(resourceId: 1);
        $plan = $this->postJson('/api/admin/priority-events/preview', $this->payload(mode: 'review'))
            ->assertOk()
            ->json('items');
        $firstSuggestion = $plan[0]['candidates'][1];
        $secondSuggestion = $plan[1]['candidates'][0];

        $response = $this->postJson('/api/admin/priority-events', [
            ...$this->payload(mode: 'review'),
            'resolutions' => [
                $this->resolution($firstBookingId, $firstSuggestion),
                $this->resolution($secondBookingId, $secondSuggestion),
            ],
        ])->assertConflict()
            ->assertJsonPath('applied', false);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $firstBookingId,
            'start_time' => '09:00:00',
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $secondBookingId,
            'start_time' => '09:00:00',
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseCount('priority_event_batches', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame('The selected relocations overlap. Choose a different set of suggestions.', $response->json('message'));
    }

    public function test_review_apply_updates_all_selected_bookings_in_one_batch(): void
    {
        Mail::fake();
        $firstBookingId = $this->createBooking(resourceId: 1);
        $secondBookingId = $this->createBooking(resourceId: 1);
        $plan = $this->postJson('/api/admin/priority-events/preview', $this->payload(mode: 'review'))
            ->assertOk()
            ->json('items');
        $firstSuggestion = $plan[0]['candidates'][0];
        $secondSuggestion = $plan[1]['candidates'][0];

        $this->postJson('/api/admin/priority-events', [
            ...$this->payload(mode: 'review'),
            'resolutions' => [
                $this->resolution($firstBookingId, $firstSuggestion),
                $this->resolution($secondBookingId, $secondSuggestion),
            ],
        ])->assertOk()
            ->assertJsonPath('applied', true)
            ->assertJsonPath('summary.relocated', 2);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $firstBookingId,
            'start_time' => '08:00:00',
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $secondBookingId,
            'resource_id' => 1,
            'start_time' => '10:00:00',
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseCount('priority_event_batches', 1);
        $this->assertDatabaseCount('booking_request', 3);
    }

    public function test_returns_409_with_refreshed_plan_when_a_preview_pick_is_no_longer_available(): void
    {
        $bookingId = $this->createBooking(resourceId: 1);
        $plan = $this->postJson('/api/admin/priority-events/preview', $this->payload(mode: 'review'))
            ->assertOk()
            ->json('items');
        $candidate = $plan[0]['candidates'][0];
        $this->createBooking(
            resourceId: 1,
            startTime: '08:00:00',
            endTime: '09:00:00',
        );

        $response = $this->postJson('/api/admin/priority-events', [
            ...$this->payload(mode: 'review'),
            'resolutions' => [$this->resolution($bookingId, $candidate)],
        ])->assertConflict()
            ->assertJsonPath('applied', false)
            ->assertJsonPath('message', 'One or more selected suggestions are no longer available. Review the refreshed plan before applying.')
            ->assertJsonPath('plan.items.0.candidates.0.start_time', '10:00:00');

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'start_date' => '2026-03-10',
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseCount('priority_event_batches', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_bookings_without_any_destination_become_unplaced_and_notify_requester_and_admin(): void
    {
        Mail::fake();
        $requester = $this->createRequester();
        $bookingId = $this->createBooking(resourceId: 1, userId: $requester->user_id);
        DB::table('resources')->where('resource_id', 1)->update([
            'operating_hours' => json_encode(['tuesday' => ['open' => '09:00', 'close' => '10:00']]),
        ]);
        DB::table('resource_blocked_periods')->insert([
            ['resource_id' => 1, 'start_date' => '2026-03-03', 'end_date' => '2026-03-09', 'reason' => 'Unavailable'],
            ['resource_id' => 1, 'start_date' => '2026-03-11', 'end_date' => '2026-03-17', 'reason' => 'Unavailable'],
            ['resource_id' => 2, 'start_date' => '2026-03-03', 'end_date' => '2026-03-17', 'reason' => 'Unavailable'],
        ]);

        $this->postJson('/api/admin/priority-events', $this->payload())
            ->assertOk()
            ->assertJsonPath('applied', true)
            ->assertJsonPath('summary.unplaced', 1);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'status' => 'unplaced',
            'priority_decision' => 'priority_event_unplaced',
        ]);
        $this->assertDatabaseHas('notifications', [
            'booking_id' => $bookingId,
            'user_id' => $requester->user_id,
            'type' => 'BOOKING_UNPLACED',
        ]);
        $this->assertDatabaseHas('notifications', [
            'booking_id' => $bookingId,
            'user_id' => $this->admin->user_id,
            'type' => 'BOOKING_UNPLACED',
        ]);
        Mail::assertSent(
            BookingPriorityEventUpdate::class,
            fn (BookingPriorityEventUpdate $mail): bool => $mail->hasTo($requester->email) && $mail->unplaced,
        );
    }

    #[DataProvider('nonAdminRoles')]
    public function test_returns_403_when_role_is_not_admin(string $role): void
    {
        $user = User::create([
            'full_name' => 'Unauthorized User',
            'email' => "{$role}@example.test",
            'password_hash' => 'not-a-real-password',
            'role' => $role,
        ]);
        Sanctum::actingAs($user);

        $this->postJson('/api/admin/priority-events', $this->payload())
            ->assertForbidden();
    }

    public static function nonAdminRoles(): array
    {
        return [
            'barangay admin' => ['barangay_admin'],
            'staff' => ['staff'],
        ];
    }

    public function test_returns_422_when_priority_event_ends_before_it_starts(): void
    {
        $this->postJson('/api/admin/priority-events', [
            ...$this->payload(),
            'end_time' => '08:00',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('end_time')
            ->assertJsonPath('errors.end_time.0', 'The priority event must end after it starts.');

        $this->assertDatabaseCount('priority_event_batches', 0);
    }

    public function test_returns_401_when_apply_request_is_unauthenticated(): void
    {
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/admin/priority-events', $this->payload())
            ->assertUnauthorized();

        $this->assertDatabaseCount('priority_event_batches', 0);
    }

    public function test_undo_restores_bookings_cancels_only_batch_reservations_and_notifies_requesters(): void
    {
        Mail::fake();
        $requester = $this->createRequester();
        $bookingId = $this->createBooking(resourceId: 1, userId: $requester->user_id);
        $unrelatedBookingId = $this->createBooking(resourceId: 3);
        $batchId = $this->applyPriorityEvent();

        $this->postJson("/api/admin/priority-events/{$batchId}/undo")
            ->assertOk()
            ->assertJsonPath('undone', true)
            ->assertJsonPath('status', 'undone')
            ->assertJsonPath('restored_booking_ids.0', $bookingId)
            ->assertJsonCount(1, 'cancelled_reservation_ids');

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'resource_id' => 1,
            'status' => 'confirmed',
            'start_time' => '09:00:00',
            'priority_decision' => 'regular_priority',
        ]);
        $restoredBooking = DB::table('booking_request')->where('booking_id', $bookingId)->first();
        $this->assertSame('2026-03-10', Carbon::parse($restoredBooking->start_date)->toDateString());
        $this->assertSame('2026-03-10', Carbon::parse($restoredBooking->end_date)->toDateString());
        $this->assertSame('09:00:00', $restoredBooking->start_time);
        $this->assertSame('10:00:00', $restoredBooking->end_time);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $unrelatedBookingId,
            'resource_id' => 3,
            'status' => 'confirmed',
            'start_time' => '09:00:00',
        ]);
        $this->assertDatabaseHas('booking_request', [
            'priority_event_batch_id' => $batchId,
            'status' => 'cancelled',
            'priority_decision' => 'priority_event_undone',
        ]);
        $this->assertDatabaseHas('notifications', [
            'booking_id' => $bookingId,
            'user_id' => $requester->user_id,
            'type' => 'BOOKING_RESTORED',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'priority_event.undone',
            'subject_id' => $batchId,
        ]);
        Mail::assertSent(
            BookingPriorityEventUpdate::class,
            fn (BookingPriorityEventUpdate $mail): bool => $mail->hasTo($requester->email)
                && str_contains($mail->updateMessage, 'restored to'),
        );
    }

    public function test_undo_returns_409_without_partial_changes_when_an_original_slot_is_taken(): void
    {
        Mail::fake();
        $bookingId = $this->createBooking(resourceId: 1);
        $batchId = $this->applyPriorityEvent();
        $conflictingBookingId = $this->createBooking(resourceId: 1);

        $this->postJson("/api/admin/priority-events/{$batchId}/undo")
            ->assertConflict()
            ->assertJsonPath('undone', false)
            ->assertJsonPath('status', 'blocked')
            ->assertJsonPath('blockers.0.booking_id', $bookingId)
            ->assertJsonPath('blockers.0.conflicting_booking_ids.0', $conflictingBookingId)
            ->assertJsonPath('can_restore_available_only', false);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'start_time' => '08:00:00',
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseHas('booking_request', [
            'priority_event_batch_id' => $batchId,
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseHas('priority_event_batches', [
            'batch_id' => $batchId,
            'status' => 'applied',
        ]);
        $this->assertDatabaseMissing('notifications', [
            'booking_id' => $bookingId,
            'type' => 'BOOKING_RESTORED',
        ]);
    }

    public function test_partial_undo_restores_only_available_bookings_when_explicitly_requested(): void
    {
        Mail::fake();
        $firstBookingId = $this->createBooking(resourceId: 1);
        $secondBookingId = $this->createBooking(resourceId: 2);
        $batchId = $this->applyPriorityEvent(resourceIds: [1, 2]);
        $this->createBooking(resourceId: 1);

        $this->postJson("/api/admin/priority-events/{$batchId}/undo")
            ->assertConflict()
            ->assertJsonPath('restorable_booking_ids.0', $secondBookingId)
            ->assertJsonPath('can_restore_available_only', true);

        $this->postJson("/api/admin/priority-events/{$batchId}/undo", [
            'restore_available_only' => true,
        ])->assertOk()
            ->assertJsonPath('undone', true)
            ->assertJsonPath('status', 'partially_undone')
            ->assertJsonPath('restored_booking_ids.0', $secondBookingId);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $firstBookingId,
            'resource_id' => 1,
            'start_time' => '08:00:00',
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $secondBookingId,
            'resource_id' => 2,
            'start_time' => '09:00:00',
            'status' => 'confirmed',
            'priority_decision' => 'regular_priority',
        ]);
        $this->assertDatabaseHas('priority_event_batches', [
            'batch_id' => $batchId,
            'status' => 'partially_undone',
        ]);

        $this->getJson('/api/admin/priority-events')
            ->assertOk()
            ->assertJsonPath('batches.0.batch_id', $batchId)
            ->assertJsonPath('batches.0.status', 'partially_undone')
            ->assertJsonPath('batches.0.remaining_bookings.0.booking_id', $firstBookingId)
            ->assertJsonPath('batches.0.remaining_bookings.0.undo_status', 'not_restored');
    }

    public function test_returns_409_when_a_batch_is_undone_a_second_time(): void
    {
        Mail::fake();
        $bookingId = $this->createBooking(resourceId: 1);
        $batchId = $this->applyPriorityEvent();
        $this->postJson("/api/admin/priority-events/{$batchId}/undo")->assertOk();

        $this->postJson("/api/admin/priority-events/{$batchId}/undo")
            ->assertConflict()
            ->assertJsonPath('undone', false)
            ->assertJsonPath('message', 'This priority-event batch has already been undone and cannot be undone again.');

        $this->assertDatabaseCount('activity_logs', 2);
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'start_time' => '09:00:00',
            'status' => 'confirmed',
        ]);
    }

    public function test_returns_403_when_a_non_admin_attempts_to_undo_a_batch(): void
    {
        Mail::fake();
        $bookingId = $this->createBooking(resourceId: 1);
        $batchId = $this->applyPriorityEvent();
        $user = User::create([
            'full_name' => 'Staff User',
            'email' => 'staff-undo@example.test',
            'password_hash' => 'not-a-real-password',
            'role' => 'staff',
        ]);
        Sanctum::actingAs($user);

        $this->postJson("/api/admin/priority-events/{$batchId}/undo")
            ->assertForbidden();

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'start_time' => '08:00:00',
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseHas('priority_event_batches', [
            'batch_id' => $batchId,
            'status' => 'applied',
        ]);
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function createAugustGymScenario(array $fixture, bool $withoutThirdGymSlot): void
    {
        DB::table('resources')->whereIn('resource_id', [1, 2])->update([
            'name' => DB::raw("CASE resource_id WHEN 1 THEN 'Gym A' ELSE 'Gym B' END"),
            'resource_type' => 'gym',
            'operating_hours' => json_encode([
                'thursday' => ['open' => '08:00', 'close' => '17:00'],
            ], JSON_THROW_ON_ERROR),
        ]);

        foreach ($fixture['bookings'] as $booking) {
            $this->createBooking(
                resourceId: 1,
                tier: $booking['priority_tier'],
                createdAt: $booking['created_at'],
                startTime: $booking['start_time'],
                endTime: $booking['end_time'],
                startDate: $booking['start_date'],
                endDate: $booking['end_date'],
                purpose: $booking['purpose'],
            );
        }

        if (! $withoutThirdGymSlot) {
            return;
        }

        foreach ([1, 2] as $resourceId) {
            foreach ($fixture['no_candidate_variant']['blocked_date_ranges'] as $period) {
                DB::table('resource_blocked_periods')->insert([
                    'resource_id' => $resourceId,
                    'start_date' => $period['start_date'],
                    'end_date' => $period['end_date'],
                    'reason' => 'Unavailable during the fixture window',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        foreach ($fixture['no_candidate_variant']['gym_b_occupied_slots'] as $slot) {
            $this->createBooking(
                resourceId: 2,
                tier: 4,
                startTime: $slot['start_time'],
                endTime: $slot['end_time'],
                startDate: $fixture['request']['start_date'],
                endDate: $fixture['request']['end_date'],
                purpose: 'Gym B availability fixture',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function createAugustLimitedCapacityScenario(array $fixture): void
    {
        DB::table('resources')->whereIn('resource_id', [1, 2])->update([
            'name' => DB::raw("CASE resource_id WHEN 1 THEN 'Gym A' ELSE 'Gym B' END"),
            'resource_type' => 'gym',
            'buffer_minutes' => 0,
            'operating_hours' => DB::raw(
                "CASE resource_id WHEN 1 THEN '".json_encode([
                    'thursday' => ['open' => '08:00', 'close' => '17:00'],
                ], JSON_THROW_ON_ERROR)."' ELSE '".json_encode([
                    'thursday' => ['open' => '09:00', 'close' => '11:00'],
                ], JSON_THROW_ON_ERROR)."' END",
            ),
        ]);

        foreach ($fixture['bookings'] as $booking) {
            $this->createBooking(
                resourceId: 1,
                tier: $booking['priority_tier'],
                createdAt: $booking['created_at'],
                startTime: $booking['start_time'],
                endTime: $booking['end_time'],
                startDate: $booking['start_date'],
                endDate: $booking['end_date'],
                purpose: $booking['purpose'],
            );
        }

        foreach ([1, 2] as $resourceId) {
            foreach ($fixture['no_candidate_variant']['blocked_date_ranges'] as $period) {
                DB::table('resource_blocked_periods')->insert([
                    'resource_id' => $resourceId,
                    'start_date' => $period['start_date'],
                    'end_date' => $period['end_date'],
                    'reason' => 'Unavailable outside the single fitting date',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonFixture(string $name): array
    {
        return json_decode(
            file_get_contents(base_path('tests/Fixtures/'.$name)),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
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
            $table->json('operating_hours')->nullable();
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
            $table->string('activity_title')->nullable();
            $table->string('email')->nullable();
            $table->string('cell_number')->nullable();
            $table->date('start_date');
            $table->date('end_date');
            $table->string('start_time')->nullable();
            $table->string('end_time')->nullable();
            $table->string('status');
            $table->boolean('is_special_event')->default(false);
            $table->unsignedBigInteger('special_event_template_id')->nullable();
            $table->unsignedTinyInteger('priority_tier')->default(4);
            $table->string('priority_decision')->nullable();
            $table->string('priority_event_batch_id')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamp('reminder_sent_at')->nullable();
            $table->timestamp('reminder_sms_sent_at')->nullable();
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

        Schema::create('priority_event_batches', function (Blueprint $table) {
            $table->string('batch_id')->primary();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('reason');
            $table->string('mode');
            $table->json('resource_ids');
            $table->date('start_date');
            $table->date('end_date');
            $table->time('start_time');
            $table->time('end_time');
            $table->string('status');
            $table->json('moves');
            $table->timestamps();
        });

        Schema::create('system_settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->id('notif_id');
            $table->unsignedBigInteger('booking_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->string('type')->nullable();
            $table->string('title')->nullable();
            $table->text('message');
            $table->boolean('is_read')->default(false);
            $table->timestamp('read_at')->nullable();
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
    }

    private function createBooking(
        int $resourceId,
        int $tier = 1,
        string $createdAt = '2026-03-01 08:00:00',
        ?string $startTime = '09:00:00',
        ?string $endTime = '10:00:00',
        bool $specialEvent = false,
        ?int $templateId = null,
        ?int $userId = null,
        string $startDate = '2026-03-10',
        ?string $endDate = null,
        ?string $purpose = null,
    ): int {
        return (int) DB::table('booking_request')->insertGetId([
            'user_id' => $userId ?? $this->admin->user_id,
            'resource_id' => $resourceId,
            'full_name' => 'Existing booking',
            'purpose' => $purpose ?? 'Community meeting',
            'start_date' => $startDate,
            'end_date' => $endDate ?? $startDate,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'status' => 'confirmed',
            'is_special_event' => $specialEvent,
            'special_event_template_id' => $templateId,
            'priority_tier' => $tier,
            'priority_decision' => 'regular_priority',
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function createRequester(): User
    {
        return User::create([
            'full_name' => 'Booking Requester',
            'email' => 'requester@example.test',
            'password_hash' => 'not-a-real-password',
            'role' => 'staff',
        ]);
    }

    private function resolution(int $bookingId, array $candidate): array
    {
        return [
            'booking_id' => $bookingId,
            'resource_ids' => $candidate['resource_ids'],
            'start_date' => $candidate['start_date'],
            'end_date' => $candidate['end_date'],
            'start_time' => $candidate['start_time'],
            'end_time' => $candidate['end_time'],
        ];
    }

    private function applyPriorityEvent(array $resourceIds = [1]): string
    {
        return $this->postJson('/api/admin/priority-events', $this->payload(resourceIds: $resourceIds))
            ->assertOk()
            ->json('batch_id');
    }

    private function payload(string $mode = 'auto', array $resourceIds = [1]): array
    {
        return [
            'resource_ids' => $resourceIds,
            'start_date' => '2026-03-10',
            'end_date' => '2026-03-10',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'reason' => 'Priority visit',
            'mode' => $mode,
        ];
    }
}
