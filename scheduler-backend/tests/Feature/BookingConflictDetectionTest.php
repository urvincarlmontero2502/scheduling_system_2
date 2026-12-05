<?php

namespace Tests\Feature;

use App\Mail\BookingApproved;
use App\Mail\BookingPriorityEventUpdate;
use App\Mail\BookingRejected;
use App\Models\BookingRequest;
use App\Models\Resource;
use App\Models\ResourceBlockedPeriod;
use App\Models\SpecialEventTemplate;
use App\Models\User;
use App\Services\BookingDecisionService;
use App\Services\BookingPriorityService;
use App\Services\BookingStatementOfAccount;
use App\Services\PriorityEventPlanner;
use App\Services\SpecialEventReservationSeeder;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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

        if (getenv('REQUIRE_POSTGRES_TESTS') === '1') {
            $this->assertSame('pgsql', DB::connection()->getDriverName());
        }

        Carbon::setTestNow(Carbon::parse('2026-11-01 12:00:00', 'Asia/Manila'));

        Schema::dropIfExists('booking_facilities');
        Schema::dropIfExists('booking_vehicles');
        Schema::dropIfExists('booking_priority_audits');
        Schema::dropIfExists('special_event_moves');
        Schema::dropIfExists('priority_event_batches');
        Schema::dropIfExists('special_event_templates');
        Schema::dropIfExists('booking_request');
        Schema::dropIfExists('priority_categories');
        Schema::dropIfExists('resource_blocked_periods');
        Schema::dropIfExists('approval');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('activity_logs');
        Schema::dropIfExists('system_settings');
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
            $table->enum('applies_to', ['facility', 'vehicle'])->default('facility');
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
                'applies_to' => 'facility',
                'safety_score' => 0,
                'mandated_score' => 0,
                'time_sensitivity_score' => 1,
                'people_affected_score' => 0,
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
                'applies_to' => 'facility',
                'safety_score' => 5,
                'mandated_score' => 5,
                'time_sensitivity_score' => 5,
                'people_affected_score' => 4,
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
                'applies_to' => 'facility',
                'safety_score' => 4,
                'mandated_score' => 2,
                'time_sensitivity_score' => 2,
                'people_affected_score' => 4,
                'is_active' => true,
                'sort_order' => 3,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::table('priority_categories')->insert([
            [
                'id' => 4,
                'slug' => 'vehicle-delegate-participant-transport',
                'name' => 'Delegate / participant transport',
                'description' => 'Transportation for delegates or participants attending an organized program.',
                'tier' => 3,
                'applies_to' => 'vehicle',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 5,
                'slug' => 'official-event',
                'name' => 'Official event',
                'description' => 'An official LGU, barangay, or institutional event.',
                'tier' => 3,
                'applies_to' => 'facility',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::table('priority_categories')->insert([
            [
                'id' => 6,
                'slug' => 'personal-other-vehicle-use',
                'name' => 'Personal / other vehicle use',
                'description' => 'Personal or other vehicle purpose.',
                'tier' => 4,
                'safety_score' => 0,
                'mandated_score' => 0,
                'time_sensitivity_score' => 1,
                'people_affected_score' => 0,
                'applies_to' => 'vehicle',
                'is_active' => true,
                'sort_order' => 24,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 7,
                'slug' => 'emergency-response-transport',
                'name' => 'Emergency response transport',
                'description' => 'Emergency response vehicle transport.',
                'tier' => 1,
                'safety_score' => 5,
                'mandated_score' => 5,
                'time_sensitivity_score' => 5,
                'people_affected_score' => 5,
                'applies_to' => 'vehicle',
                'is_active' => true,
                'sort_order' => 20,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::table('priority_categories')->insert([
            [
                'id' => 8,
                'slug' => 'emergency-safety-training',
                'name' => 'Emergency/safety training',
                'description' => 'Preparedness and safety training.',
                'tier' => 1,
                'applies_to' => 'facility',
                'sort_order' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 9,
                'slug' => 'gad-activity',
                'name' => 'GAD activity',
                'description' => 'A Gender and Development program or activity.',
                'tier' => 2,
                'applies_to' => 'facility',
                'sort_order' => 3,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 10,
                'slug' => 'government-mandated-activity',
                'name' => 'Government/institutional mandated activity',
                'description' => 'An activity required by an official directive.',
                'tier' => 2,
                'applies_to' => 'facility',
                'sort_order' => 5,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 11,
                'slug' => 'class-academic',
                'name' => 'Class/academic',
                'description' => 'A class, school, or academic activity.',
                'tier' => 3,
                'applies_to' => 'facility',
                'sort_order' => 7,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 12,
                'slug' => 'meeting-conference',
                'name' => 'Meeting/conference',
                'description' => 'An official meeting or conference.',
                'tier' => 3,
                'applies_to' => 'facility',
                'sort_order' => 8,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 13,
                'slug' => 'community-event',
                'name' => 'Community event',
                'description' => 'A community gathering or local activity.',
                'tier' => 4,
                'applies_to' => 'facility',
                'sort_order' => 9,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 14,
                'slug' => 'sports-recreation',
                'name' => 'Sports/recreation',
                'description' => 'A sports, recreation, or leisure activity.',
                'tier' => 4,
                'applies_to' => 'facility',
                'sort_order' => 10,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 15,
                'slug' => 'vehicle-emergency-medical-transport',
                'name' => 'Emergency medical transport',
                'description' => 'Urgent transport of patients or medical teams.',
                'tier' => 1,
                'applies_to' => 'vehicle',
                'sort_order' => 12,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 16,
                'slug' => 'vehicle-relief-goods-cargo-delivery',
                'name' => 'Relief goods / cargo delivery',
                'description' => 'Delivery of relief supplies or essential cargo.',
                'tier' => 2,
                'applies_to' => 'vehicle',
                'sort_order' => 13,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 17,
                'slug' => 'vehicle-official-government-travel',
                'name' => 'Official government travel',
                'description' => 'Official travel by government personnel.',
                'tier' => 2,
                'applies_to' => 'vehicle',
                'sort_order' => 14,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 18,
                'slug' => 'vehicle-school-academic-trip',
                'name' => 'School or academic trip',
                'description' => 'Transportation for an educational or academic trip.',
                'tier' => 3,
                'applies_to' => 'vehicle',
                'sort_order' => 16,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 19,
                'slug' => 'vehicle-cargo-hauling-non-emergency',
                'name' => 'Cargo / hauling (non-emergency)',
                'description' => 'Non-emergency movement of equipment, supplies, or cargo.',
                'tier' => 3,
                'applies_to' => 'vehicle',
                'sort_order' => 17,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 20,
                'slug' => 'vehicle-community-event-transport',
                'name' => 'Community event transport',
                'description' => 'Transportation for a community event.',
                'tier' => 4,
                'applies_to' => 'vehicle',
                'sort_order' => 18,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 21,
                'slug' => 'vehicle-sports-team-transport',
                'name' => 'Sports team transport',
                'description' => 'Transportation for athletes, coaches, or a team.',
                'tier' => 4,
                'applies_to' => 'vehicle',
                'sort_order' => 19,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 22,
                'slug' => 'gad-activity-transport',
                'name' => 'GAD activity transport',
                'description' => 'Vehicle transport for a Gender and Development activity.',
                'tier' => 2,
                'applies_to' => 'vehicle',
                'sort_order' => 21,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 23,
                'slug' => 'health-welfare-outreach-transport',
                'name' => 'Health and welfare outreach transport',
                'description' => 'Transport for health services or community welfare programs.',
                'tier' => 2,
                'applies_to' => 'vehicle',
                'sort_order' => 22,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 24,
                'slug' => 'official-event-transport',
                'name' => 'Official event transport',
                'description' => 'Vehicle use for an official municipal or institutional event.',
                'tier' => 3,
                'applies_to' => 'vehicle',
                'sort_order' => 23,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::table('priority_categories')
            ->where('id', 8)
            ->update([
                'safety_score' => 5,
                'mandated_score' => 4,
                'time_sensitivity_score' => 4,
                'people_affected_score' => 5,
            ]);
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(
                "SELECT setval(pg_get_serial_sequence('priority_categories', 'id'), (SELECT MAX(id) FROM priority_categories))"
            );
        }
        $vehicleFallbackMigration = require database_path(
            'migrations/2026_12_04_104500_add_vehicle_personal_other_priority_category.php'
        );
        $vehicleFallbackMigration->up();

        Schema::create('resources', function (Blueprint $table) {
            $table->id('resource_id');
            $table->string('name');
            $table->string('type');
            $table->string('resource_type')->default('general');
            $table->string('image')->nullable();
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
            $table->unsignedBigInteger('special_event_template_id')->nullable();
            $table->unsignedBigInteger('priority_category_id')->nullable();
            $table->string('activity_title')->nullable();
            $table->unsignedTinyInteger('priority_score')->default(1);
            $table->unsignedTinyInteger('priority_tier')->default(4);
            $table->string('priority_decision', 48)->default('regular_priority');
            $table->uuid('priority_event_batch_id')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('decision_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->json('resolution_suggestions')->nullable();
            $table->timestamp('reminder_sent_at')->nullable();
            $table->timestamp('reminder_sms_sent_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('system_settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('value');
            $table->timestamps();
        });
        DB::table('system_settings')->insert([
            'key' => 'booking_decision_window_seconds',
            'value' => '0',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Schema::create('booking_priority_audits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('booking_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('priority_category_id');
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('decision', 48);
            $table->json('details')->nullable();
            $table->timestamp('created_at')->nullable();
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
        Schema::create('priority_event_batches', function (Blueprint $table) {
            $table->uuid('batch_id')->primary();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('reason', 500);
            $table->string('mode', 16);
            $table->json('resource_ids');
            $table->date('start_date');
            $table->date('end_date');
            $table->time('start_time');
            $table->time('end_time');
            $table->string('status', 20)->default('applied');
            $table->json('moves');
            $table->timestamps();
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
            $table->timestamp('deleted_at')->nullable();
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

    public function test_priority_category_endpoint_returns_only_categories_for_the_requested_resource_type(): void
    {
        $facilityCategories = $this->getJson('/api/priority-categories?resource_type=facility')
            ->assertOk()
            ->json();
        $vehicleCategories = $this->getJson('/api/priority-categories?resource_type=vehicle')
            ->assertOk()
            ->json();
        $facilitySlugs = array_column($facilityCategories, 'slug');
        $vehicleSlugs = array_column($vehicleCategories, 'slug');
        $vehicleNames = array_column($vehicleCategories, 'name');
        $publicFields = [
            'id',
            'slug',
            'name',
            'description',
            'applies_to',
        ];

        sort($facilitySlugs);
        sort($vehicleSlugs);

        foreach ([$facilityCategories, $vehicleCategories] as $categories) {
            foreach ($categories as $category) {
                $fields = array_keys($category);
                sort($fields);
                $expectedFields = $publicFields;
                sort($expectedFields);

                $this->assertSame($expectedFields, $fields);
            }
        }

        $this->assertCount(11, $facilityCategories);
        $this->assertCount(14, $vehicleCategories);
        $this->assertSame([
            'class-academic',
            'community-event',
            'emergency-response',
            'emergency-safety-training',
            'gad-activity',
            'government-mandated-activity',
            'health-welfare-program',
            'meeting-conference',
            'official-event',
            'personal-other',
            'sports-recreation',
        ], $facilitySlugs);
        $this->assertSame([
            'emergency-response-transport',
            'gad-activity-transport',
            'health-welfare-outreach-transport',
            'official-event-transport',
            'personal-other-vehicle',
            'personal-other-vehicle-use',
            'vehicle-cargo-hauling-non-emergency',
            'vehicle-community-event-transport',
            'vehicle-delegate-participant-transport',
            'vehicle-emergency-medical-transport',
            'vehicle-official-government-travel',
            'vehicle-relief-goods-cargo-delivery',
            'vehicle-school-academic-trip',
            'vehicle-sports-team-transport',
        ], $vehicleSlugs);
        $this->assertSame([
            'Cargo / hauling (non-emergency)',
            'Community event transport',
            'Delegate / participant transport',
            'Emergency medical transport',
            'Emergency response transport',
            'GAD activity transport',
            'Health and welfare outreach transport',
            'Official event transport',
            'Official government travel',
            'Personal / other vehicle use',
            'Relief goods / cargo delivery',
            'School or academic trip',
            'Sports team transport',
            'Personal / other vehicle use',
        ], $vehicleNames);
        $this->assertSame(
            'personal-other-vehicle',
            $vehicleCategories[array_key_last($vehicleCategories)]['slug']
        );
        $this->assertSame(
            ['facility'],
            array_values(array_unique(array_column($facilityCategories, 'applies_to')))
        );
        $this->assertSame(
            ['vehicle'],
            array_values(array_unique(array_column($vehicleCategories, 'applies_to')))
        );
        $emergencyResponse = collect($facilityCategories)->firstWhere(
            'slug',
            'emergency-response',
        );
        $this->assertNotNull($emergencyResponse);
        $this->assertSame(2, $emergencyResponse['id']);
        $this->assertSame('facility', $emergencyResponse['applies_to']);
        $this->assertNull(collect($vehicleCategories)->firstWhere('slug', 'emergency-response'));
        $this->assertSame([], array_intersect($facilitySlugs, $vehicleSlugs));
    }

    public function test_vehicle_fallback_migration_is_idempotent_and_preserves_existing_categories(): void
    {
        Schema::table('priority_categories', function (Blueprint $table) {
            $table->boolean('allows_document')->default(false);
            $table->boolean('requires_document')->default(false);
        });
        $existingCategories = DB::table('priority_categories')
            ->where('slug', '!=', 'personal-other-vehicle')
            ->orderBy('id')
            ->get()
            ->map(fn (object $category): array => (array) $category)
            ->all();
        $maximumVehicleSortOrder = (int) DB::table('priority_categories')
            ->where('slug', '!=', 'personal-other-vehicle')
            ->max('sort_order');
        DB::table('priority_categories')
            ->where('slug', 'personal-other-vehicle')
            ->delete();

        $migration = require database_path(
            'migrations/2026_12_04_104500_add_vehicle_personal_other_priority_category.php'
        );
        $migration->up();
        $migration->up();

        $vehicleFallback = DB::table('priority_categories')
            ->where('slug', 'personal-other-vehicle')
            ->first();
        $this->assertNotNull($vehicleFallback);
        $this->assertSame('Personal / other vehicle use', $vehicleFallback->name);
        $this->assertSame('vehicle', $vehicleFallback->applies_to);
        $this->assertSame(4, (int) $vehicleFallback->tier);
        $this->assertSame(1, (int) $vehicleFallback->is_active);
        $this->assertSame($maximumVehicleSortOrder + 1, (int) $vehicleFallback->sort_order);
        $this->assertSame(
            'Any vehicle or equipment use that does not fit another category.',
            $vehicleFallback->description
        );
        $this->assertSame(0, (int) $vehicleFallback->safety_score);
        $this->assertSame(0, (int) $vehicleFallback->mandated_score);
        $this->assertSame(0, (int) $vehicleFallback->time_sensitivity_score);
        $this->assertSame(0, (int) $vehicleFallback->people_affected_score);
        $this->assertSame(0, (int) $vehicleFallback->allows_document);
        $this->assertSame(0, (int) $vehicleFallback->requires_document);
        $currentExistingCategories = DB::table('priority_categories')
            ->where('slug', '!=', 'personal-other-vehicle')
            ->orderBy('id')
            ->get()
            ->map(fn (object $category): array => (array) $category)
            ->all();
        $this->assertSame($existingCategories, $currentExistingCategories);
        $this->assertSame(25, DB::table('priority_categories')->count());
        $this->assertFalse(
            Schema::hasIndex('priority_categories', 'priority_categories_name_unique', 'unique')
        );
    }

    public function test_vehicle_category_backfill_is_idempotent_and_restores_emergency_response_to_facility(): void
    {
        $backfilledSlugs = [
            'emergency-response-transport',
            'gad-activity-transport',
            'health-welfare-outreach-transport',
            'official-event-transport',
            'personal-other-vehicle-use',
            'personal-other-vehicle',
        ];
        $expectedScores = [
            'emergency-response-transport' => [
                'tier' => 1,
                'safety_score' => 5,
                'mandated_score' => 5,
                'time_sensitivity_score' => 5,
                'people_affected_score' => 4,
            ],
            'gad-activity-transport' => [
                'tier' => 2,
                'safety_score' => 1,
                'mandated_score' => 5,
                'time_sensitivity_score' => 2,
                'people_affected_score' => 4,
            ],
            'health-welfare-outreach-transport' => [
                'tier' => 2,
                'safety_score' => 4,
                'mandated_score' => 2,
                'time_sensitivity_score' => 2,
                'people_affected_score' => 4,
            ],
            'official-event-transport' => [
                'tier' => 3,
                'safety_score' => 1,
                'mandated_score' => 2,
                'time_sensitivity_score' => 2,
                'people_affected_score' => 3,
            ],
            'personal-other-vehicle-use' => [
                'tier' => 4,
                'safety_score' => 0,
                'mandated_score' => 0,
                'time_sensitivity_score' => 0,
                'people_affected_score' => 0,
            ],
        ];

        DB::table('priority_categories')
            ->where('slug', 'emergency-response')
            ->update(['applies_to' => 'vehicle']);
        DB::table('priority_categories')->whereIn('slug', $backfilledSlugs)->delete();
        $maximumExistingVehicleSortOrder = (int) DB::table('priority_categories')
            ->where('applies_to', 'vehicle')
            ->max('sort_order');
        $migration = require database_path(
            'migrations/2026_12_04_021511_backfill_vehicle_priority_categories_and_restore_emergency_response_facility.php'
        );

        $migration->up();
        $migration->up();

        $this->assertSame(24, DB::table('priority_categories')->count());
        $this->assertSame(11, DB::table('priority_categories')->where('applies_to', 'facility')->count());
        $this->assertSame(13, DB::table('priority_categories')->where('applies_to', 'vehicle')->count());
        $this->assertSame(
            1,
            DB::table('priority_categories')->where('slug', 'emergency-response')->count()
        );
        $this->assertDatabaseHas('priority_categories', [
            'id' => 2,
            'slug' => 'emergency-response',
            'name' => 'Emergency response',
            'applies_to' => 'facility',
        ]);

        foreach (DB::table('priority_categories')->whereIn('slug', $backfilledSlugs)->get() as $category) {
            $this->assertSame('vehicle', $category->applies_to);
            $this->assertSame(1, $category->is_active);
            $this->assertGreaterThan($maximumExistingVehicleSortOrder, $category->sort_order);
        }

        foreach ($expectedScores as $slug => $scores) {
            $this->assertDatabaseHas('priority_categories', [
                'slug' => $slug,
                'applies_to' => 'vehicle',
                'is_active' => true,
                ...$scores,
            ]);
        }
    }

    public function test_admin_priority_category_endpoint_returns_facility_and_vehicle_categories_with_resource_type(): void
    {
        Sanctum::actingAs(User::create([
            'full_name' => 'Priority Category Admin',
            'email' => 'priority-admin@example.test',
            'password_hash' => 'not-a-real-password',
            'role' => 'admin',
        ]));

        $categories = $this->getJson('/api/admin/priority-categories')
            ->assertOk()
            ->json();
        $resourceTypes = array_column($categories, 'applies_to');
        sort($resourceTypes);

        $this->assertCount(25, $categories);
        $this->assertSame(
            array_merge(array_fill(0, 11, 'facility'), array_fill(0, 14, 'vehicle')),
            $resourceTypes
        );

        foreach ($categories as $category) {
            $this->assertArrayHasKey('applies_to', $category);
            $this->assertArrayNotHasKey('allows_document', $category);
            $this->assertArrayNotHasKey('requires_document', $category);
            $this->assertArrayHasKey('tier', $category);
            $this->assertArrayNotHasKey('safety_score', $category);
            $this->assertArrayNotHasKey('mandated_score', $category);
            $this->assertArrayNotHasKey('time_sensitivity_score', $category);
            $this->assertArrayNotHasKey('people_affected_score', $category);
            $this->assertArrayNotHasKey('weight', $category);
            $this->assertArrayHasKey('sort_order', $category);
        }
    }

    public function test_admin_bulk_priority_category_update_changes_tiers_and_preserves_booking_snapshots(): void
    {
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);
        $booking = $this->createBooking(
            'pending',
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '09:00',
        );
        DB::table('booking_request')
            ->where('booking_id', $booking->booking_id)
            ->update([
                'priority_category_id' => 2,
                'priority_tier' => 1,
            ]);

        $this->putJson('/api/admin/priority-categories', [
            'categories' => [
                ['id' => 2, 'tier' => 2],
                ['id' => 3, 'tier' => 3],
            ],
        ])
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.tier', 2)
            ->assertJsonPath('1.tier', 3)
            ->assertJsonMissingPath('0.safety_score')
            ->assertJsonMissingPath('0.weight');

        $this->assertDatabaseHas('priority_categories', [
            'id' => 2,
            'tier' => 2,
        ]);
        $this->assertDatabaseHas('priority_categories', [
            'id' => 3,
            'tier' => 3,
        ]);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $booking->booking_id,
            'priority_tier' => 1,
            'priority_score' => 1,
        ]);

        Sanctum::actingAs($this->user);
        $newBookingPayload = $this->bookingPayload(
            '2026-11-05',
            '2026-11-05',
            '08:00',
            '09:00',
        );
        $newBookingPayload['priority_category_id'] = 2;
        $this->postJson('/api/bookings', $newBookingPayload)
            ->assertCreated()
            ->assertJsonMissingPath('priority_tier')
            ->assertJsonMissingPath('priority_score');
        $this->assertDatabaseHas('booking_request', [
            'priority_category_id' => 2,
            'priority_tier' => 2,
        ]);

        Sanctum::actingAs($this->createAdmin());
        $this->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonPath('0.priority_tier', 2)
            ->assertJsonPath('1.priority_tier', 1)
            ->assertJsonMissingPath('0.priority_category.tier')
            ->assertJsonMissingPath('0.priority_score');

        $activityLog = DB::table('activity_logs')
            ->where('action', 'priority_category.bulk_updated')
            ->first();
        $this->assertNotNull($activityLog);
        $properties = json_decode($activityLog->properties, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([
            'category_id' => 2,
            'name' => 'Emergency response',
            'old' => ['tier' => 1],
            'new' => ['tier' => 2],
        ], $properties['categories'][0]);
    }

    public function test_invalid_bulk_priority_category_tier_changes_nothing(): void
    {
        Sanctum::actingAs($this->createAdmin());

        $this->putJson('/api/admin/priority-categories', [
            'categories' => [
                ['id' => 2, 'tier' => 2],
                ['id' => 3, 'tier' => 5],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['categories.1.tier']);

        $this->assertDatabaseHas('priority_categories', [
            'id' => 2,
            'tier' => 1,
        ]);
        $this->assertDatabaseHas('priority_categories', [
            'id' => 3,
            'tier' => 2,
        ]);
        $this->assertDatabaseMissing('activity_logs', [
            'action' => 'priority_category.bulk_updated',
        ]);
    }

    public function test_fallback_tier_change_is_rejected_atomically(): void
    {
        Sanctum::actingAs($this->createAdmin());

        $this->putJson('/api/admin/priority-categories', [
            'categories' => [
                ['id' => 2, 'tier' => 2],
                ['id' => 1, 'tier' => 3],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['categories']);

        $this->assertDatabaseHas('priority_categories', ['id' => 1, 'tier' => 4]);
        $this->assertDatabaseHas('priority_categories', ['id' => 2, 'tier' => 1]);
        $this->assertDatabaseMissing('activity_logs', [
            'action' => 'priority_category.bulk_updated',
        ]);

        $vehicleFallbackId = (int) DB::table('priority_categories')
            ->where('slug', 'personal-other-vehicle')
            ->value('id');
        $this->putJson('/api/admin/priority-categories', [
            'categories' => [['id' => $vehicleFallbackId, 'tier' => 3]],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['categories']);
        $this->assertDatabaseHas('priority_categories', ['id' => $vehicleFallbackId, 'tier' => 4]);
    }

    public function test_single_category_tier_update_remains_available_to_super_admins(): void
    {
        Sanctum::actingAs($this->createAdmin());

        $this->putJson('/api/admin/priority-categories/3', ['tier' => 4])
            ->assertOk()
            ->assertJsonPath('id', 3)
            ->assertJsonPath('tier', 4)
            ->assertJsonMissingPath('safety_score');

        $this->assertDatabaseHas('priority_categories', ['id' => 3, 'tier' => 4]);
    }

    public function test_priority_tier_migration_backfills_bookings_from_their_current_category(): void
    {
        $categorizedBooking = $this->createBooking(
            'pending',
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '09:00',
        );
        DB::table('booking_request')
            ->where('booking_id', $categorizedBooking->booking_id)
            ->update([
                'priority_category_id' => 2,
                'priority_score' => 18,
            ]);
        $uncategorizedBooking = $this->createBooking(
            'pending',
            '2026-11-03',
            '2026-11-03',
            '08:00',
            '09:00',
        );

        Schema::table('booking_request', function (Blueprint $table) {
            $table->dropColumn('priority_tier');
        });

        $migration = require database_path(
            'migrations/2026_12_04_031000_add_priority_tier_to_booking_request_table.php'
        );
        $migration->up();

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $categorizedBooking->booking_id,
            'priority_tier' => 1,
            'priority_score' => 18,
        ]);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $uncategorizedBooking->booking_id,
            'priority_tier' => 4,
        ]);
    }

    public function test_only_super_admin_can_bulk_update_priority_categories(): void
    {
        Sanctum::actingAs($this->user);

        $this->putJson('/api/admin/priority-categories', [
            'categories' => [['id' => 2, 'tier' => 2]],
        ])->assertForbidden();

        $this->assertDatabaseHas('priority_categories', [
            'id' => 2,
            'tier' => 1,
        ]);

        Sanctum::actingAs(User::create([
            'full_name' => 'Barangay Admin',
            'email' => 'barangay-admin@example.test',
            'password_hash' => 'not-a-real-password',
            'role' => 'barangay_admin',
            'barangay' => 'Poblacion',
        ]));
        $this->putJson('/api/admin/priority-categories', [
            'categories' => [['id' => 2, 'tier' => 2]],
        ])->assertForbidden();
    }

    public function test_categories_endpoint_returns_422_when_resource_type_is_missing(): void
    {
        $this->getJson('/api/priority-categories')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['resource_type']);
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

    public function test_each_resource_type_accepts_its_own_fallback_category(): void
    {
        $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '11:00'
        ))
            ->assertCreated()
            ->assertJsonPath('priority_category_id', 1)
            ->assertJsonMissingPath('priority_tier')
            ->assertJsonMissingPath('priority_score');

        $vehicle = Resource::create([
            'name' => 'Fallback Transport Van',
            'type' => 'vehicle',
            'status' => 'available',
        ]);
        $vehiclePayload = $this->bookingPayload(
            '2026-11-03',
            '2026-11-03',
            '08:00',
            '11:00'
        );
        $vehiclePayload['resource_id'] = $vehicle->resource_id;
        $vehiclePayload['priority_category_id'] = $this->vehicleFallbackId();

        $this->postJson('/api/bookings', $vehiclePayload)
            ->assertCreated()
            ->assertJsonPath('priority_category_id', $this->vehicleFallbackId())
            ->assertJsonMissingPath('priority_tier')
            ->assertJsonMissingPath('priority_score');
    }

    public function test_facility_booking_returns_422_for_vehicle_only_category(): void
    {
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['priority_category_id'] = 4;

        $this->postJson('/api/bookings', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['priority_category_id']);

        $this->assertDatabaseCount('booking_request', 0);
    }

    public function test_vehicle_booking_returns_422_for_facility_only_category(): void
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

    public function test_multi_vehicle_booking_returns_422_for_facility_category(): void
    {
        $vehicles = collect([
            ['name' => 'First Transport Van'],
            ['name' => 'Second Transport Van'],
        ])->map(fn (array $attributes) => Resource::create([
            ...$attributes,
            'type' => 'vehicle',
            'status' => 'available',
        ]));
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['resource_id'] = $vehicles[0]->resource_id;
        $payload['resource_ids'] = $vehicles->pluck('resource_id')->all();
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

    public function test_legacy_vehicle_bookings_use_the_vehicle_fallback_for_display(): void
    {
        $vehicle = Resource::create([
            'name' => 'Legacy Category Van',
            'type' => 'vehicle',
            'status' => 'available',
        ]);
        $bookingId = DB::table('booking_request')->insertGetId([
            'user_id' => $this->user->user_id,
            'resource_id' => $vehicle->resource_id,
            'priority_category_id' => 1,
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'status' => 'pending',
        ]);

        $this->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonPath('0.id', $bookingId)
            ->assertJsonPath('0.resource_type', 'vehicle')
            ->assertJsonPath('0.priority_category.id', $this->vehicleFallbackId())
            ->assertJsonPath('0.priority_category.name', 'Personal / other vehicle use');
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $bookingId,
            'priority_category_id' => 1,
        ]);
    }

    public function test_priority_audit_fallback_uses_the_booking_resource_type(): void
    {
        $facilityBooking = $this->createBooking(
            'pending',
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '11:00'
        );
        $vehicle = Resource::create([
            'name' => 'Audit Transport Van',
            'type' => 'vehicle',
            'status' => 'available',
        ]);
        $vehicleBooking = BookingRequest::create([
            'user_id' => $this->user->user_id,
            'resource_id' => $vehicle->resource_id,
            'priority_category_id' => 1,
            'full_name' => 'Existing Requester',
            'purpose' => 'Vehicle request',
            'start_date' => '2026-11-03',
            'end_date' => '2026-11-03',
            'start_time' => '08:00',
            'end_time' => '11:00',
            'status' => 'pending',
        ]);
        $priorityService = app(BookingPriorityService::class);

        $facilityAudit = $priorityService->recordDecision($facilityBooking, 'test_fallback');
        $vehicleAudit = $priorityService->recordDecision($vehicleBooking, 'test_fallback');

        $this->assertSame(1, $facilityAudit->priority_category_id);
        $this->assertSame($this->vehicleFallbackId(), $vehicleAudit->priority_category_id);
    }

    public function test_booking_endpoints_serialize_vehicle_images(): void
    {
        $vehicle = Resource::create([
            'name' => 'Community Transport Van',
            'type' => 'vehicle',
            'status' => 'available',
            'image' => 'vehicles/community-van.png',
        ]);
        DB::table('booking_request')->insert([
            'user_id' => $this->user->user_id,
            'resource_id' => $vehicle->resource_id,
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'status' => 'pending',
        ]);
        $imageUrl = Storage::disk('assets')->url('vehicles/community-van.png');

        $this->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonPath('0.resource_image', $imageUrl)
            ->assertJsonPath('0.vehicles.0.image_url', $imageUrl);

        $this->getJson('/api/bookings/calendar')
            ->assertOk()
            ->assertJsonPath('0.vehicles.0.image_url', $imageUrl);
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
                'priority_tier' => 1,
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
            ->assertJsonMissingPath('priority_tier')
            ->assertJsonMissingPath('priority_score');

        $this->assertDatabaseHas('booking_request', [
            'destination' => 'Barangay Hall',
            'purpose' => 'Personal/other',
            'attendees' => 25,
            'priority' => 'normal',
            'activity_title' => 'Material delivery',
            'priority_tier' => 4,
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
            ->assertJsonMissingPath('0.priority_tier')
            ->assertJsonMissingPath('0.priority_score')
            ->assertJsonMissingPath('0.priority_category.tier');
    }

    public function test_new_booking_snapshots_its_category_tier_without_exposing_it_to_the_requester(): void
    {
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['priority_category_id'] = 8;

        $this->postJson('/api/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('status', 'confirmed')
            ->assertJsonMissingPath('priority_tier')
            ->assertJsonMissingPath('priority_score');

        $booking = DB::table('booking_request')->first();
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $booking->booking_id,
            'priority_tier' => 1,
        ]);
    }

    public function test_priority_document_upload_is_rejected(): void
    {
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['priority_category_id'] = 8;
        $payload['priority_document'] = UploadedFile::fake()->create(
            'emergency.pdf',
            20,
            'application/pdf'
        );

        $this->withHeaders(['Accept' => 'application/json'])
            ->post('/api/bookings', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['priority_document']);

        $this->assertDatabaseCount('booking_request', 0);
    }

    public function test_higher_tier_request_cannot_displace_a_confirmed_booking(): void
    {
        $existingBooking = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '11:00'
        );
        $existingBooking->update([
            'priority_category_id' => 5,
            'priority_tier' => 3,
        ]);
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['priority_category_id'] = 8;

        $this->postJson('/api/bookings', $payload)
            ->assertConflict()
            ->assertJsonPath('conflict', true);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $existingBooking->booking_id,
            'status' => 'confirmed',
            'priority_tier' => 3,
        ]);
        $this->assertDatabaseCount('booking_request', 1);
    }

    public function test_lower_tier_conflict_returns_409_without_creating_a_booking(): void
    {
        $existingBooking = $this->createBooking(
            'confirmed',
            '2026-11-03',
            '2026-11-03',
            '08:00',
            '11:00'
        );
        $existingBooking->update([
            'priority_category_id' => 8,
            'priority_tier' => 1,
        ]);
        $payload = $this->bookingPayload('2026-11-03', '2026-11-03', '08:00', '11:00');
        $payload['priority_category_id'] = 5;

        $this->postJson('/api/bookings', $payload)
            ->assertConflict()
            ->assertJsonPath('conflict', true);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $existingBooking->booking_id,
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseCount('booking_request', 1);
    }

    public function test_equal_tier_conflict_returns_409_without_creating_a_booking(): void
    {
        $existingBooking = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '11:00'
        );
        $existingBooking->update([
            'priority_category_id' => 2,
            'priority_tier' => 3,
        ]);
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['priority_category_id'] = 5;

        $this->postJson('/api/bookings', $payload)
            ->assertConflict()
            ->assertJsonPath('conflict', true);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $existingBooking->booking_id,
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseCount('booking_request', 1);
    }

    public function test_super_admin_gets_grouped_relocation_candidates_without_a_server_default(): void
    {
        $this->resource->update([
            'buffer_minutes' => 1440,
            'operating_hours' => ['monday' => ['open' => '08:00', 'close' => '18:00']],
        ]);
        $specialEvent = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '07:00',
            '17:00',
        );
        $specialEvent->update([
            'is_special_event' => true,
            'activity_title' => 'Community Festival',
        ]);
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '09:00');
        $payload['special_event_override_reason'] = 'Urgent public safety briefing';
        $response = $this->postJson('/api/bookings', $payload)
            ->assertStatus(409)
            ->assertJsonPath('reason', 'needs_reallocation')
            ->assertJsonPath('needs_reallocation', true)
            ->assertJsonPath('can_proceed', true)
            ->assertJsonPath('affected_special_events.0.booking_id', $specialEvent->booking_id)
            ->assertJsonPath('affected_special_events.0.name', 'Community Festival')
            ->assertJsonPath('affected_special_events.0.affected_dates.0', '2026-11-02')
            ->assertJsonPath('relocation_month', '2026-11')
            ->assertJsonPath('affected_special_events.0.can_relocate', true);

        $candidates = $response->json('affected_special_events.0.candidates');
        $this->assertNotEmpty($candidates);
        $nextMonthCandidate = collect($candidates)->firstWhere('group', 'same_date_next_month');
        $this->assertSame([$this->resource->resource_id], $nextMonthCandidate['resource_ids']);
        $this->assertSame('2026-12-02', $nextMonthCandidate['start_date']);
        $this->assertSame('2026-12-02', $nextMonthCandidate['end_date']);
        $this->assertFalse($nextMonthCandidate['date_adjusted']);
        $this->assertSame(30, $nextMonthCandidate['days_moved']);
        $this->assertArrayNotHasKey('is_default', $nextMonthCandidate);
        $this->assertSame(
            'Barangay Conference Room',
            $nextMonthCandidate['resource_name'],
            'Special-event candidates do not use the resource operating-hours restriction.',
        );
        $this->assertSame('07:00', $nextMonthCandidate['start_time']);
        $this->assertSame('17:00', $nextMonthCandidate['end_time']);
        $this->assertSame([
            'same_month',
            'same_month',
            'same_month',
            'same_month',
            'same_month',
            'same_date_next_month',
        ], array_column($candidates, 'group'));
        $this->assertDatabaseCount('booking_request', 1);
    }

    public function test_same_month_candidates_offer_december_twentieth_and_twenty_second_nearest_first(): void
    {
        $event = $this->createBooking('confirmed', '2026-12-21', '2026-12-21', '07:00', '17:00');
        $event->update(['is_special_event' => true]);
        Sanctum::actingAs($this->createAdmin());

        $response = $this->postJson('/api/bookings', [
            ...$this->bookingPayload('2026-12-21', '2026-12-21', '08:00', '09:00'),
            'special_event_override_reason' => 'Urgent community event',
        ])->assertStatus(409)
            ->assertJsonPath('reason', 'needs_reallocation');

        $sameMonthCandidates = collect(
            $response->json('affected_special_events.0.candidates'),
        )->where('group', 'same_month')->values();
        $this->assertSame(
            ['2026-12-20', '2026-12-22'],
            array_column($sameMonthCandidates->take(2)->all(), 'start_date'),
        );
        foreach ($sameMonthCandidates->take(2) as $candidate) {
            $this->assertSame('07:00', $candidate['start_time']);
            $this->assertSame('17:00', $candidate['end_time']);
            $this->assertSame('Same month, other dates', $candidate['group_label']);
        }
    }

    public function test_same_month_candidates_exclude_past_blocked_and_confirmed_dates(): void
    {
        $this->travelTo(Carbon::parse('2026-11-10 12:00:00', 'Asia/Manila'));
        $this->resource->update(['buffer_minutes' => 0]);
        $event = $this->createBooking('confirmed', '2026-11-12', '2026-11-12', '07:00', '17:00');
        $event->update(['is_special_event' => true]);
        ResourceBlockedPeriod::create([
            'resource_id' => $this->resource->resource_id,
            'start_date' => '2026-11-13',
            'end_date' => '2026-11-13',
            'reason' => 'Maintenance',
        ]);
        BookingRequest::create([
            'user_id' => $this->user->user_id,
            'resource_id' => $this->resource->resource_id,
            'full_name' => 'Another Requester',
            'purpose' => 'Existing reservation',
            'start_date' => '2026-11-14',
            'end_date' => '2026-11-14',
            'start_time' => '07:00',
            'end_time' => '17:00',
            'status' => 'confirmed',
        ]);
        Sanctum::actingAs($this->createAdmin());

        $response = $this->postJson('/api/bookings', [
            ...$this->bookingPayload('2026-11-12', '2026-11-12', '08:00', '09:00'),
            'special_event_override_reason' => 'Urgent community event',
        ])->assertStatus(409);

        $sameMonthDates = collect(
            $response->json('affected_special_events.0.candidates'),
        )->where('group', 'same_month')->pluck('start_date')->all();
        $this->assertNotContains('2026-11-09', $sameMonthDates);
        $this->assertNotContains('2026-11-10', $sameMonthDates);
        $this->assertNotContains('2026-11-12', $sameMonthDates);
        $this->assertNotContains('2026-11-13', $sameMonthDates);
        $this->assertNotContains('2026-11-14', $sameMonthDates);
        $this->assertSame('2026-11-11', $sameMonthDates[0]);
    }

    public function test_next_month_group_adjusts_month_end_for_a_single_day_event(): void
    {
        $event = $this->createBooking('confirmed', '2027-01-31', '2027-01-31', '07:00', '17:00');
        $event->update(['is_special_event' => true]);
        Sanctum::actingAs($this->createAdmin());

        $response = $this->postJson('/api/bookings', [
            ...$this->bookingPayload('2027-01-31', '2027-01-31', '08:00', '09:00'),
            'special_event_override_reason' => 'Urgent community event',
        ])->assertStatus(409)
            ->assertJsonPath('relocation_month', '2027-01');

        $nextMonthCandidate = collect(
            $response->json('affected_special_events.0.candidates'),
        )->firstWhere('group', 'same_date_next_month');
        $this->assertSame('2027-02-28', $nextMonthCandidate['start_date']);
        $this->assertSame('2027-02-28', $nextMonthCandidate['end_date']);
        $this->assertTrue($nextMonthCandidate['date_adjusted']);
        $this->assertSame('07:00', $nextMonthCandidate['start_time']);
        $this->assertSame('17:00', $nextMonthCandidate['end_time']);
    }

    public function test_multiday_candidates_shift_the_entire_span_and_omit_spans_that_do_not_fit_a_month(): void
    {
        Sanctum::actingAs($this->createAdmin());
        $event = $this->createBooking(
            'confirmed',
            '2027-01-31',
            '2027-02-02',
            '07:00',
            '17:00',
        );
        $event->update(['is_special_event' => true, 'activity_title' => 'Winter Festival']);
        $payload = $this->bookingPayload('2027-01-31', '2027-02-02', '08:00', '09:00');
        $payload['special_event_override_reason'] = 'Urgent community event';

        $response = $this->postJson('/api/bookings', $payload)
            ->assertStatus(409)
            ->assertJsonPath('affected_special_events.0.spans_multiple_days', true)
            ->assertJsonPath('affected_special_events.0.candidates.0.group', 'same_month')
            ->assertJsonPath('affected_special_events.0.candidates.0.start_date', '2027-01-28')
            ->assertJsonPath('affected_special_events.0.candidates.0.end_date', '2027-01-30')
            ->assertJsonPath('affected_special_events.0.candidates.0.days_moved', -3);

        $this->assertNotContains(
            'same_date_next_month',
            array_column($response->json('affected_special_events.0.candidates'), 'group'),
        );

        $this->assertDatabaseCount('booking_request', 1);
    }

    public function test_taken_next_month_slot_suggests_nearby_date_and_same_type_resource_at_original_times(): void
    {
        $alternateResource = Resource::create([
            'name' => 'Alternate Conference Room',
            'type' => 'facility',
            'status' => 'available',
            'buffer_minutes' => 0,
        ]);
        $this->resource->update(['buffer_minutes' => 0]);
        $event = $this->createBooking('confirmed', '2026-11-02', '2026-11-02', '07:00', '17:00');
        $event->update(['is_special_event' => true]);
        BookingRequest::create([
            'user_id' => $this->user->user_id,
            'resource_id' => $this->resource->resource_id,
            'full_name' => 'Another Requester',
            'purpose' => 'Existing reservation',
            'start_date' => '2026-12-02',
            'end_date' => '2026-12-02',
            'start_time' => '07:00',
            'end_time' => '17:00',
            'status' => 'confirmed',
        ]);
        Sanctum::actingAs($this->createAdmin());
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '09:00');
        $payload['special_event_override_reason'] = 'Urgent community event';

        $response = $this->postJson('/api/bookings', $payload)
            ->assertStatus(409)
            ->assertJsonPath('needs_reallocation', true);
        $candidates = $response->json('affected_special_events.0.candidates');

        $this->assertNotEmpty($candidates);
        $sameMonthCandidates = collect($candidates)->where('group', 'same_month')->values();
        $this->assertSame('2026-11-03', $sameMonthCandidates[0]['start_date']);
        $this->assertSame('same_month', $sameMonthCandidates[0]['group']);
        $nextMonthCandidates = collect($candidates)
            ->where('group', 'same_date_next_month')
            ->values();
        $this->assertCount(0, $nextMonthCandidates);
        $this->assertNotContains(
            '2026-12-02',
            array_column($candidates, 'start_date'),
            'The occupied next-month date must not be suggested.',
        );
        $otherResourceCandidates = collect($candidates)->where('group', 'other_resources');
        $this->assertContains(
            $alternateResource->resource_id,
            array_merge(...array_column($otherResourceCandidates->all(), 'resource_ids')),
        );
        foreach ($candidates as $candidate) {
            $this->assertSame('07:00', $candidate['start_time']);
            $this->assertSame('17:00', $candidate['end_time']);
        }
    }

    public function test_relocation_month_preview_supports_same_month_alternate_dates_and_rejects_past_months(): void
    {
        $event = $this->createBooking('confirmed', '2026-11-02', '2026-11-02', '07:00', '17:00');
        $event->update(['is_special_event' => true]);
        Sanctum::actingAs($this->createAdmin());
        $payload = [
            ...$this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '09:00'),
            'special_event_override_reason' => 'Urgent community event',
            'special_event_relocation_month' => '2027-01',
        ];

        $futureMonthResponse = $this->postJson('/api/bookings/special-event-reallocation-preview', $payload)
            ->assertStatus(409)
            ->assertJsonPath('relocation_month', '2027-01');
        $futureCandidates = collect(
            $futureMonthResponse->json('affected_special_events.0.candidates'),
        );
        $this->assertSame(
            '2027-01-01',
            $futureCandidates->firstWhere('group', 'same_month')['start_date'],
        );
        $this->assertSame(
            '2027-02-02',
            $futureCandidates->firstWhere('group', 'same_date_next_month')['start_date'],
        );

        $sameMonthResponse = $this->postJson('/api/bookings/special-event-reallocation-preview', [
            ...$payload,
            'special_event_relocation_month' => '2026-11',
        ])
            ->assertStatus(409)
            ->assertJsonPath('relocation_month', '2026-11')
            ->assertJsonPath('affected_special_events.0.candidates.0.start_date', '2026-11-03')
            ->assertJsonPath('affected_special_events.0.candidates.0.start_time', '07:00');
        $sameMonthCandidateDates = array_column(
            collect($sameMonthResponse->json('affected_special_events.0.candidates'))
                ->where('group', 'same_month')
                ->all(),
            'start_date',
        );
        $this->assertNotContains('2026-11-02', $sameMonthCandidateDates);

        $this->postJson('/api/bookings/special-event-reallocation-preview', [
            ...$payload,
            'special_event_relocation_month' => '2026-10',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['special_event_relocation_month']);

        $payload['special_event_relocation_month'] = '2026-11';
        $payload['special_event_relocations'] = [
            [
                'booking_id' => $event->booking_id,
                ...$sameMonthResponse->json('affected_special_events.0.candidates.0'),
            ],
        ];
        $this->postJson('/api/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('status', 'confirmed');
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $event->booking_id,
            'start_date' => '2026-11-03 00:00:00',
            'start_time' => '07:00',
            'end_time' => '17:00',
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseCount('booking_request', 2);
    }

    public function test_special_event_candidates_never_include_a_time_window_crossing_midnight(): void
    {
        $event = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '23:00',
            '01:00',
        );
        $event->update(['is_special_event' => true]);
        $candidates = app(PriorityEventPlanner::class)
            ->specialEventCandidates(
                $event,
                [
                    'resource_ids' => [$this->resource->resource_id],
                    'start_date' => '2026-11-02',
                    'end_date' => '2026-11-02',
                    'start_time' => '08:00:00',
                    'end_time' => '09:00:00',
                ],
                [$event->booking_id],
            );

        $this->assertSame([], $candidates);
    }

    public function test_super_admin_must_provide_a_reason_before_receiving_reallocation_suggestions(): void
    {
        $specialEvent = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '09:00',
        );
        $specialEvent->update(['is_special_event' => true]);
        Sanctum::actingAs($this->createAdmin());

        $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '09:00',
        ))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['special_event_override_reason']);

        $this->assertDatabaseCount('booking_request', 1);
    }

    public function test_super_admin_reallocation_response_blocks_proceeding_when_no_candidate_exists(): void
    {
        ResourceBlockedPeriod::create([
            'resource_id' => $this->resource->resource_id,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'reason' => 'Unavailable for the target month',
        ]);
        ResourceBlockedPeriod::create([
            'resource_id' => $this->resource->resource_id,
            'start_date' => '2027-01-01',
            'end_date' => '2027-01-31',
            'reason' => 'Unavailable for the next month',
        ]);
        $specialEvent = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '09:00',
        );
        $specialEvent->update(['is_special_event' => true]);
        Sanctum::actingAs($this->createAdmin());
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '09:00');
        $payload['special_event_override_reason'] = 'Urgent public safety briefing';
        $payload['special_event_relocation_month'] = '2026-12';

        $this->postJson('/api/bookings', $payload)
            ->assertStatus(409)
            ->assertJsonPath('reason', 'needs_reallocation')
            ->assertJsonPath('can_proceed', false)
            ->assertJsonPath('affected_special_events.0.can_relocate', false)
            ->assertJsonCount(0, 'affected_special_events.0.candidates');

        $this->assertDatabaseCount('booking_request', 1);
    }

    public function test_super_admin_reallocation_returns_request_id_and_structured_log_on_apply_failure(): void
    {
        $specialEvent = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '07:00',
            '17:00',
        );
        $specialEvent->update(['is_special_event' => true]);
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '09:00');
        $payload['special_event_override_reason'] = 'Urgent public safety briefing';

        $preview = $this->postJson('/api/bookings', $payload)
            ->assertStatus(409)
            ->assertJsonPath('reason', 'needs_reallocation');
        $payload['special_event_relocations'] = [
            $this->firstSpecialEventRelocationChoice($preview->json()),
        ];

        Schema::dropIfExists('priority_event_batches');
        Log::spy();

        $response = $this->postJson('/api/bookings', $payload)
            ->assertStatus(500)
            ->assertJsonStructure(['request_id']);
        $requestId = $response->json('request_id');
        $this->assertSame($requestId, $response->headers->get('X-Request-ID'));

        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(function (string $message, array $context) use ($requestId, $specialEvent): bool {
                return $message === 'Special-event booking override failed.'
                    && $context['request_id'] === $requestId
                    && $context['exception_class'] !== ''
                    && $context['exception_message'] !== ''
                    && is_string($context['sqlstate'])
                    && strlen($context['sqlstate']) === 5
                    && $context['booking_id'] === (int) $specialEvent->booking_id
                    && in_array((int) $specialEvent->booking_id, $context['booking_ids'], true)
                    && is_string($context['batch_id'])
                    && $context['step'] === 'insert_priority_event_batch';
            });
    }

    public function test_super_admin_reallocation_moves_annual_event_and_confirms_booking_atomically(): void
    {
        Mail::fake();
        $alternateResource = Resource::create([
            'name' => 'Alternate Conference Room',
            'type' => 'facility',
            'status' => 'available',
        ]);
        $specialEvent = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '07:00',
            '17:00',
        );
        $specialEvent->update([
            'full_name' => 'Annual Festival',
            'is_special_event' => true,
            'special_event_template_id' => 1,
        ]);
        DB::table('special_event_templates')->insert([
            'id' => 1,
            'name' => 'Annual Festival',
            'start_year' => 2026,
            'start_month' => 11,
            'start_day' => 2,
            'end_month' => 11,
            'end_day' => 2,
            'resource_ids' => json_encode([$this->resource->resource_id], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(SpecialEventReservationSeeder::class)->syncTemplate(
            SpecialEventTemplate::findOrFail(1),
            userId: (int) $this->user->user_id,
        );
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '09:00');
        $payload['special_event_override_reason'] = 'Urgent public safety briefing';

        $preview = $this->postJson('/api/bookings', $payload)
            ->assertStatus(409)
            ->assertJsonPath('reason', 'needs_reallocation');
        $choice = $this->firstSpecialEventRelocationChoice($preview->json(), 'other_resources');
        $payload['special_event_relocations'] = [$choice];

        $response = $this->postJson('/api/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('status', 'confirmed');
        $newBookingId = (int) $response->json('booking_id');
        $batchId = DB::table('priority_event_batches')->value('batch_id');

        $adminBookings = $this->getJson('/api/bookings')->assertOk()->json();
        $this->assertSame(
            $batchId,
            collect($adminBookings)->firstWhere('id', $newBookingId)['priority_event_batch_id'],
        );
        Sanctum::actingAs($this->user);
        $this->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonMissingPath('0.priority_event_batch_id');
        Sanctum::actingAs($admin);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $specialEvent->booking_id,
            'resource_id' => $alternateResource->resource_id,
            'start_time' => '07:00',
            'end_time' => '17:00',
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $newBookingId,
            'resource_id' => $this->resource->resource_id,
            'status' => 'confirmed',
            'priority_decision' => 'special_event_override_confirmed',
        ]);
        $this->assertDatabaseHas('priority_event_batches', [
            'batch_id' => $batchId,
            'reason' => 'Urgent public safety briefing',
            'mode' => 'booking_override',
            'status' => 'applied',
        ]);
        $this->assertDatabaseHas('special_event_moves', [
            'batch_id' => $batchId,
            'booking_id' => $specialEvent->booking_id,
            'template_id' => 1,
            'original_resource_id' => $this->resource->resource_id,
            'original_date' => '2026-11-02',
            'new_resource_id' => $alternateResource->resource_id,
            'new_date' => '2026-11-02',
        ]);
        $this->assertDatabaseHas('special_event_templates', [
            'id' => 1,
            'start_year' => 2026,
            'start_month' => 11,
            'start_day' => 2,
            'end_month' => 11,
            'end_day' => 2,
        ]);
        $this->assertDatabaseHas('notifications', [
            'booking_id' => $specialEvent->booking_id,
            'user_id' => $this->user->user_id,
            'type' => 'SPECIAL_EVENT_RELOCATED',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'booking.special_event_override.applied',
            'subject_id' => $batchId,
        ]);
        $audit = DB::table('booking_priority_audits')
            ->where('booking_id', $newBookingId)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('special_event_override_confirmed', $audit->decision);
        $this->assertSame($admin->user_id, (int) $audit->actor_user_id);
        $this->assertSame(
            'Urgent public safety briefing',
            json_decode($audit->details, true, flags: JSON_THROW_ON_ERROR)['reason'],
        );
        Mail::assertSent(
            BookingPriorityEventUpdate::class,
            fn (BookingPriorityEventUpdate $mail): bool => $mail->hasTo($this->user->email),
        );

        app(SpecialEventReservationSeeder::class)->run();
        $this->assertDatabaseMissing('booking_request', [
            'resource_id' => $this->resource->resource_id,
            'start_date' => '2026-11-02',
            'is_special_event' => true,
        ]);
        $this->assertDatabaseMissing('booking_request', [
            'resource_id' => $this->resource->resource_id,
            'start_date' => '2027-11-02',
            'is_special_event' => true,
        ]);
        $this->assertDatabaseHas('booking_request', [
            'resource_id' => $alternateResource->resource_id,
            'start_date' => '2027-11-02',
            'special_event_template_id' => 1,
            'is_special_event' => true,
        ]);

        $this->postJson("/api/admin/priority-events/{$batchId}/undo")
            ->assertOk()
            ->assertJsonPath('undone', true)
            ->assertJsonPath('status', 'undone');
        $this->assertDatabaseHas('special_event_templates', [
            'id' => 1,
            'start_year' => 2026,
            'start_month' => 11,
            'start_day' => 2,
            'end_month' => 11,
            'end_day' => 2,
        ]);
        $this->assertDatabaseHas('booking_request', [
            'resource_id' => $this->resource->resource_id,
            'start_date' => '2027-11-02',
            'special_event_template_id' => 1,
            'is_special_event' => true,
        ]);
        $this->assertDatabaseMissing('booking_request', [
            'resource_id' => $alternateResource->resource_id,
            'start_date' => '2027-11-02',
            'is_special_event' => true,
        ]);
    }

    public function test_stale_special_event_choice_saves_nothing_and_returns_fresh_suggestions(): void
    {
        $alternateResource = Resource::create([
            'name' => 'Alternate Conference Room',
            'type' => 'facility',
            'status' => 'available',
        ]);
        $freshResource = Resource::create([
            'name' => 'Fresh Alternate Room',
            'type' => 'facility',
            'status' => 'available',
        ]);
        $this->resource->update(['buffer_minutes' => 1440]);
        $specialEvent = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '07:00',
            '17:00',
        );
        $specialEvent->update(['is_special_event' => true]);
        ResourceBlockedPeriod::create([
            'resource_id' => $this->resource->resource_id,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'reason' => 'Unavailable for the target month',
        ]);
        Sanctum::actingAs($this->createAdmin());
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '09:00');
        $payload['special_event_override_reason'] = 'Urgent public safety briefing';

        $preview = $this->postJson('/api/bookings', $payload)
            ->assertStatus(409)
            ->assertJsonPath('reason', 'needs_reallocation');
        $choice = $this->firstSpecialEventRelocationChoice($preview->json(), 'other_resources');
        $this->assertSame([$alternateResource->resource_id], $choice['resource_ids']);
        $blocker = BookingRequest::create([
            'user_id' => $this->user->user_id,
            'resource_id' => $alternateResource->resource_id,
            'full_name' => 'New competing reservation',
            'purpose' => 'Test reservation',
            'start_date' => $choice['start_date'],
            'end_date' => $choice['end_date'],
            'start_time' => $choice['start_time'],
            'end_time' => $choice['end_time'],
            'status' => 'confirmed',
        ]);

        $payload['special_event_relocations'] = [$choice];
        $refreshed = $this->postJson('/api/bookings', $payload)
            ->assertStatus(409)
            ->assertJsonPath('reason', 'needs_reallocation')
            ->assertJsonPath('message', 'That place is no longer available. Please choose again.')
            ->assertJsonPath('affected_special_events.0.booking_id', $specialEvent->booking_id);
        $freshChoices = $refreshed->json('affected_special_events.0.candidates');
        $this->assertContains(
            $freshResource->resource_id,
            array_merge(...array_column($freshChoices, 'resource_ids')),
        );

        $this->assertNotContains(
            $choice,
            array_map(
                fn (array $candidate): array => $this->firstSpecialEventRelocationChoice([
                    'affected_special_events' => [[
                        'booking_id' => $specialEvent->booking_id,
                        'candidates' => [$candidate],
                    ]],
                ]),
                $freshChoices,
            ),
        );
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $specialEvent->booking_id,
            'resource_id' => $this->resource->resource_id,
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $blocker->booking_id,
            'resource_id' => $alternateResource->resource_id,
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseCount('booking_request', 2);
        $this->assertDatabaseCount('priority_event_batches', 0);
    }

    public function test_super_admin_can_reallocate_a_vehicle_event_while_booking_multiple_vehicles(): void
    {
        $firstVehicle = Resource::create([
            'name' => 'Nissan Navara',
            'type' => 'vehicle',
            'resource_type' => 'utility_vehicle',
            'status' => 'available',
            'price_per_hour' => 1000,
        ]);
        $secondVehicle = Resource::create([
            'name' => 'Toyota HiAce',
            'type' => 'vehicle',
            'resource_type' => 'utility_vehicle',
            'status' => 'available',
            'price_per_hour' => 1200,
        ]);
        $specialEvent = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '09:00',
        );
        $specialEvent->update(['resource_id' => $secondVehicle->resource_id, 'is_special_event' => true]);
        Sanctum::actingAs($this->createAdmin());
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '09:00');
        $payload['resource_id'] = $firstVehicle->resource_id;
        $payload['resource_ids'] = [$firstVehicle->resource_id, $secondVehicle->resource_id];
        $payload['priority_category_id'] = $this->vehicleFallbackId();
        $payload['special_event_override_reason'] = 'Urgent public safety briefing';

        $preview = $this->postJson('/api/bookings', $payload)
            ->assertStatus(409)
            ->assertJsonPath('reason', 'needs_reallocation');
        $payload['special_event_relocations'] = [
            $this->firstSpecialEventRelocationChoice($preview->json()),
        ];

        $response = $this->postJson('/api/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('status', 'confirmed');
        $newBookingId = (int) $response->json('booking_id');

        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $newBookingId,
            'resource_id' => $firstVehicle->resource_id,
        ]);
        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $newBookingId,
            'resource_id' => $secondVehicle->resource_id,
        ]);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $newBookingId,
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $specialEvent->booking_id,
            'status' => 'confirmed',
        ]);
    }

    public function test_booking_override_undo_restores_the_event_and_cancels_the_admin_booking(): void
    {
        $alternateResource = Resource::create([
            'name' => 'Alternate Conference Room',
            'type' => 'facility',
            'status' => 'available',
        ]);
        $specialEvent = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '07:00',
            '17:00',
        );
        $specialEvent->update(['is_special_event' => true, 'activity_title' => 'Annual Festival']);
        $override = $this->applyBookingOverrideForUndo($specialEvent);

        $this->assertSame($override['batch_id'], $override['booking_response']['priority_event_batch_id']);

        $this->postJson("/api/admin/priority-events/{$override['batch_id']}/undo")
            ->assertOk()
            ->assertJsonPath('undone', true)
            ->assertJsonPath('status', 'undone')
            ->assertJsonPath('restored_booking_ids.0', $specialEvent->booking_id)
            ->assertJsonPath('cancelled_reservation_ids.0', $override['booking_id']);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $specialEvent->booking_id,
            'resource_id' => $this->resource->resource_id,
            'status' => 'confirmed',
        ]);
        $restoredEvent = DB::table('booking_request')
            ->where('booking_id', $specialEvent->booking_id)
            ->first();
        $this->assertSame('2026-11-02', Carbon::parse($restoredEvent->start_date)->toDateString());
        $this->assertSame('07:00', $restoredEvent->start_time);
        $this->assertSame('17:00', $restoredEvent->end_time);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $override['booking_id'],
            'priority_event_batch_id' => $override['batch_id'],
            'status' => 'cancelled',
            'priority_decision' => 'priority_event_undone',
        ]);
        $this->assertDatabaseHas('priority_event_batches', [
            'batch_id' => $override['batch_id'],
            'status' => 'undone',
        ]);
        $this->assertDatabaseHas('notifications', [
            'booking_id' => $specialEvent->booking_id,
            'user_id' => $this->user->user_id,
            'type' => 'BOOKING_RESTORED',
        ]);
    }

    public function test_booking_override_undo_is_blocked_if_the_original_slot_has_been_taken(): void
    {
        $alternateResource = Resource::create([
            'name' => 'Alternate Conference Room',
            'type' => 'facility',
            'status' => 'available',
        ]);
        $specialEvent = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '07:00',
            '17:00',
        );
        $specialEvent->update(['is_special_event' => true]);
        $override = $this->applyBookingOverrideForUndo($specialEvent);
        $blocker = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '07:00',
            '17:00',
        );

        $this->postJson("/api/admin/priority-events/{$override['batch_id']}/undo")
            ->assertConflict()
            ->assertJsonPath('undone', false)
            ->assertJsonPath('status', 'blocked')
            ->assertJsonPath('blockers.0.booking_id', $specialEvent->booking_id)
            ->assertJsonPath('blockers.0.conflicting_booking_ids.0', $blocker->booking_id)
            ->assertJsonPath('can_restore_available_only', false);

        $this->postJson("/api/admin/priority-events/{$override['batch_id']}/undo", [
            'restore_available_only' => true,
        ])
            ->assertConflict()
            ->assertJsonPath('undone', false)
            ->assertJsonPath('status', 'blocked')
            ->assertJsonPath('message', 'A booking override must be undone as a whole; partial restoration is not supported.');

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $specialEvent->booking_id,
            'resource_id' => $alternateResource->resource_id,
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $override['booking_id'],
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseHas('priority_event_batches', [
            'batch_id' => $override['batch_id'],
            'status' => 'applied',
        ]);
    }

    public function test_multi_day_special_event_moves_as_one_span_and_undo_restores_it(): void
    {
        $this->resource->update(['buffer_minutes' => 0]);
        $specialEvent = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-04',
            '07:00',
            '17:00',
        );
        $specialEvent->update([
            'full_name' => 'Annual Festival',
            'is_special_event' => true,
            'special_event_template_id' => 1,
            'activity_title' => 'Annual Festival',
        ]);
        ResourceBlockedPeriod::create([
            'resource_id' => $this->resource->resource_id,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'reason' => 'Unavailable for the target month',
        ]);
        DB::table('special_event_templates')->insert([
            'id' => 1,
            'name' => 'Annual Festival',
            'start_year' => 2026,
            'start_month' => 11,
            'start_day' => 2,
            'end_month' => 11,
            'end_day' => 4,
            'resource_ids' => json_encode([$this->resource->resource_id], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $payload = $this->bookingPayload('2026-11-03', '2026-11-03', '08:00', '09:00');
        $payload['special_event_override_reason'] = 'Urgent public safety briefing';
        $preview = $this->postJson('/api/bookings', $payload)
            ->assertStatus(409)
            ->assertJsonPath('reason', 'needs_reallocation')
            ->assertJsonPath('affected_special_events.0.affected_dates.0', '2026-11-03')
            ->assertJsonPath('affected_special_events.0.candidates.0.group', 'same_month')
            ->assertJsonPath('affected_special_events.0.candidates.0.start_date', '2026-11-04')
            ->assertJsonPath('affected_special_events.0.candidates.0.end_date', '2026-11-06');
        $payload['special_event_relocations'] = [
            $this->firstSpecialEventRelocationChoice($preview->json(), 'same_month'),
        ];

        $response = $this->postJson('/api/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('status', 'confirmed');
        $newBookingId = (int) $response->json('booking_id');
        $batchId = $response->json('priority_event_batch_id');

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $specialEvent->booking_id,
            'resource_id' => $this->resource->resource_id,
            'start_date' => '2026-11-04 00:00:00',
            'end_date' => '2026-11-06 00:00:00',
            'status' => 'confirmed',
        ]);
        $sourceEventDates = DB::table('booking_request')
            ->where('is_special_event', true)
            ->where('resource_id', $this->resource->resource_id)
            ->where('status', 'confirmed')
            ->orderBy('start_date')
            ->pluck('start_date')
            ->map(fn (string $date): string => Carbon::parse($date)->toDateString())
            ->all();
        $this->assertSame(['2026-11-04'], $sourceEventDates);
        $this->assertDatabaseHas('special_event_moves', [
            'batch_id' => $batchId,
            'booking_id' => $specialEvent->booking_id,
            'template_id' => 1,
            'original_resource_id' => $this->resource->resource_id,
            'original_date' => '2026-11-03',
            'new_resource_id' => $this->resource->resource_id,
            'new_date' => '2026-11-05',
        ]);
        $this->assertDatabaseCount('special_event_moves', 3);
        $this->assertDatabaseHas('special_event_templates', [
            'id' => 1,
            'start_year' => 2026,
            'start_month' => 11,
            'start_day' => 2,
            'end_month' => 11,
            'end_day' => 4,
        ]);
        app(SpecialEventReservationSeeder::class)->run();
        $this->assertDatabaseMissing('booking_request', [
            'resource_id' => $this->resource->resource_id,
            'start_date' => '2026-11-02 00:00:00',
            'special_event_template_id' => 1,
            'is_special_event' => true,
        ]);
        $this->assertSame(
            ['2026-11-04'],
            DB::table('booking_request')
                ->where('is_special_event', true)
                ->where('resource_id', $this->resource->resource_id)
                ->where('status', 'confirmed')
                ->whereBetween('start_date', ['2026-11-01', '2026-11-30'])
                ->orderBy('start_date')
                ->pluck('start_date')
                ->map(fn (string $date): string => Carbon::parse($date)->toDateString())
                ->all(),
        );

        $batchMoves = json_decode(
            DB::table('priority_event_batches')->where('batch_id', $batchId)->value('moves'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $this->assertNotContains('booking_override_event_fragment', array_column($batchMoves, 'type'));

        $this->postJson("/api/admin/priority-events/{$batchId}/undo")
            ->assertOk()
            ->assertJsonPath('undone', true)
            ->assertJsonPath('status', 'undone')
            ->assertJsonPath('restored_booking_ids.0', $specialEvent->booking_id);

        $restoredEvent = DB::table('booking_request')
            ->where('booking_id', $specialEvent->booking_id)
            ->first();
        $this->assertSame($this->resource->resource_id, (int) $restoredEvent->resource_id);
        $this->assertSame('2026-11-02', Carbon::parse($restoredEvent->start_date)->toDateString());
        $this->assertSame('2026-11-04', Carbon::parse($restoredEvent->end_date)->toDateString());
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $newBookingId,
            'status' => 'cancelled',
        ]);
    }

    public function test_regular_users_and_barangay_admins_receive_normal_conflicts_for_special_events(): void
    {
        $specialEvent = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '09:00',
        );
        $specialEvent->update(['is_special_event' => true]);
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '09:00');

        foreach (['user', 'barangay_admin'] as $role) {
            $requester = User::create([
                'full_name' => "Booking Test {$role}",
                'email' => "{$role}@example.test",
                'password_hash' => 'not-a-real-password',
                'role' => $role,
            ]);
            Sanctum::actingAs($requester);

            $this->postJson('/api/bookings', $payload)
                ->assertStatus(409)
                ->assertJsonPath('conflict', true)
                ->assertJsonMissingPath('needs_reallocation')
                ->assertJsonMissingPath('affected_special_events');
        }

        $this->assertDatabaseCount('booking_request', 1);
    }

    public function test_super_admin_gets_normal_conflict_when_any_conflicting_booking_is_not_special(): void
    {
        $specialEvent = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '09:00',
        );
        $specialEvent->update(['is_special_event' => true]);
        $regularBooking = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '09:00',
        );
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '09:00',
        ))
            ->assertStatus(409)
            ->assertJsonPath('conflict', true)
            ->assertJsonMissingPath('needs_reallocation')
            ->assertJsonMissingPath('affected_special_events');

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $regularBooking->booking_id,
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseCount('booking_request', 2);
    }

    public function test_only_tier_one_can_displace_a_booking_starting_within_24_hours(): void
    {
        $existingBooking = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '11:00'
        );
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['priority_category_id'] = 3;

        $this->postJson('/api/bookings', $payload)
            ->assertConflict()
            ->assertJsonPath('conflict', true);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $existingBooking->booking_id,
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseCount('booking_request', 1);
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
        $payload['priority_category_id'] = $this->vehicleFallbackId();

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
        $payload['priority_category_id'] = $this->vehicleFallbackId();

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

    public function test_facility_booking_can_include_a_vehicle_in_one_request(): void
    {
        $this->resource->update(['price_per_day' => 200]);
        $vehicle = Resource::create([
            'name' => 'Ambulance #1',
            'type' => 'vehicle',
            'status' => 'available',
            'price_per_hour' => 250,
        ]);
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['resource_ids'] = [$this->resource->resource_id, $vehicle->resource_id];
        $payload['vehicle_durations'] = [[
            'resource_id' => $vehicle->resource_id,
            'duration_minutes' => 90,
        ]];
        $payload['destination'] = 'Municipal health center';

        $response = $this->postJson('/api/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('resource_id', $this->resource->resource_id)
            ->assertJsonPath('facilities.0.name', 'Barangay Conference Room')
            ->assertJsonPath('vehicles.0.name', 'Ambulance #1');
        $bookingId = (int) $response->json('booking_id');

        $this->assertDatabaseHas('booking_facilities', [
            'booking_id' => $bookingId,
            'resource_id' => $this->resource->resource_id,
            'price_per_day' => 200,
        ]);
        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $bookingId,
            'resource_id' => $vehicle->resource_id,
            'price_per_hour' => 250,
            'duration_minutes' => 90,
        ]);

        $this->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonPath('0.resource_ids', [
                $this->resource->resource_id,
                $vehicle->resource_id,
            ])
            ->assertJsonPath('0.resource_names', [
                'Barangay Conference Room',
                'Ambulance #1',
            ]);

        $soa = app(BookingStatementOfAccount::class)->build(
            BookingRequest::with(['resource', 'vehicles', 'facilities'])->findOrFail($bookingId)
        );
        $this->assertSame('Mixed', $soa['resource_type']);
        $this->assertSame(700.0, $soa['amount']);
        $this->assertSame(
            ['Barangay Conference Room', 'Ambulance #1'],
            $soa['resource_names']
        );
        $this->assertSame('1h 30m', $soa['charges'][1]['duration_label']);
    }

    public function test_vehicle_rental_duration_cannot_exceed_the_booking_time_range(): void
    {
        $vehicle = Resource::create([
            'name' => 'Ambulance #3',
            'type' => 'vehicle',
            'status' => 'available',
        ]);
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['resource_ids'] = [$this->resource->resource_id, $vehicle->resource_id];
        $payload['vehicle_durations'] = [[
            'resource_id' => $vehicle->resource_id,
            'duration_minutes' => 181,
        ]];

        $this->postJson('/api/bookings', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['vehicle_durations']);

        $this->assertDatabaseCount('booking_request', 0);
    }

    public function test_mixed_booking_is_rejected_when_the_vehicle_is_unavailable(): void
    {
        $vehicle = Resource::create([
            'name' => 'Ambulance #2',
            'type' => 'vehicle',
            'status' => 'available',
        ]);
        $existingBooking = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '11:00',
        );
        $existingBooking->update(['resource_id' => $vehicle->resource_id]);
        $existingBooking->vehicles()->sync([
            $vehicle->resource_id => ['price_per_hour' => null],
        ]);

        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '11:00');
        $payload['resource_ids'] = [
            $this->resource->resource_id,
            $vehicle->resource_id,
        ];

        $this->postJson('/api/bookings', $payload)
            ->assertConflict()
            ->assertJsonPath('conflict', true);

        $this->assertDatabaseCount('booking_request', 1);
    }

    public function test_facility_booking_can_include_multiple_facilities_in_one_request(): void
    {
        $this->resource->update(['price_per_day' => 200]);
        $additionalFacility = Resource::create([
            'name' => 'Community Hall',
            'type' => 'facility',
            'status' => 'available',
            'price_per_day' => 300,
        ]);
        $payload = $this->bookingPayload('2026-11-02', '2026-11-03', '08:00', '17:00');
        $payload['resource_ids'] = [
            $this->resource->resource_id,
            $additionalFacility->resource_id,
        ];

        $response = $this->postJson('/api/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('facilities.0.resource_id', $this->resource->resource_id)
            ->assertJsonPath('facilities.1.resource_id', $additionalFacility->resource_id);
        $bookingId = (int) $response->json('booking_id');

        $this->assertDatabaseHas('booking_facilities', [
            'booking_id' => $bookingId,
            'resource_id' => $this->resource->resource_id,
            'price_per_day' => 200,
        ]);
        $this->assertDatabaseHas('booking_facilities', [
            'booking_id' => $bookingId,
            'resource_id' => $additionalFacility->resource_id,
            'price_per_day' => 300,
        ]);

        $this->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonPath('0.resource_ids', [
                $this->resource->resource_id,
                $additionalFacility->resource_id,
            ])
            ->assertJsonPath('0.resource_names', [
                'Barangay Conference Room',
                'Community Hall',
            ]);

        $soa = app(BookingStatementOfAccount::class)->build(
            BookingRequest::with(['resource', 'facilities'])->findOrFail($bookingId)
        );
        $this->assertSame(1000.0, $soa['amount']);
        $this->assertSame(
            ['Barangay Conference Room', 'Community Hall'],
            $soa['resource_names']
        );
    }

    public function test_facility_booking_is_rejected_when_a_secondary_facility_is_unavailable(): void
    {
        $additionalFacility = Resource::create([
            'name' => 'Community Hall',
            'type' => 'facility',
            'status' => 'available',
        ]);
        $existingBooking = $this->createBooking(
            'confirmed',
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '17:00',
        );
        $existingBooking->update(['resource_id' => $additionalFacility->resource_id]);
        $existingBooking->facilities()->sync([
            $additionalFacility->resource_id => ['price_per_day' => null],
        ]);
        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '17:00');
        $payload['resource_ids'] = [
            $this->resource->resource_id,
            $additionalFacility->resource_id,
        ];

        $this->postJson('/api/bookings', $payload)
            ->assertConflict()
            ->assertJsonPath('conflict', true);

        $this->assertDatabaseCount('booking_request', 1);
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
        $payload['priority_category_id'] = $this->vehicleFallbackId();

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

    public function test_decision_window_higher_tier_request_wins_and_loser_gets_suggestions(): void
    {
        DB::table('system_settings')
            ->where('key', 'booking_decision_window_seconds')
            ->update(['value' => '30', 'updated_at' => now()]);

        $lowerPayload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '10:00');
        $lowerPayload['priority_category_id'] = 5;
        $lower = $this->postJson('/api/bookings', $lowerPayload)->assertStatus(202)->json();

        $higherPayload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '10:00');
        $higherPayload['priority_category_id'] = 8;
        $higher = $this->postJson('/api/bookings', $higherPayload)->assertStatus(202)->json();

        Carbon::setTestNow(now()->addSeconds(31));
        app(BookingDecisionService::class)->resolveDueGroups();

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $higher['booking_id'],
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $lower['booking_id'],
            'status' => 'cancelled',
            'priority_decision' => 'lost_slot',
            'cancellation_reason' => 'Lost to a higher-tier request in the same decision window.',
        ]);
    }

    public function test_decision_window_equal_tiers_keep_the_earlier_request(): void
    {
        DB::table('system_settings')
            ->where('key', 'booking_decision_window_seconds')
            ->update(['value' => '30', 'updated_at' => now()]);

        $firstPayload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '10:00');
        $firstPayload['priority_category_id'] = 5;
        $first = $this->postJson('/api/bookings', $firstPayload)->assertStatus(202)->json();

        $secondPayload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '10:00');
        $secondPayload['priority_category_id'] = 5;
        $second = $this->postJson('/api/bookings', $secondPayload)->assertStatus(202)->json();

        Carbon::setTestNow(now()->addSeconds(31));
        app(BookingDecisionService::class)->resolveDueGroups();

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $first['booking_id'],
            'status' => 'confirmed',
        ]);
        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $second['booking_id'],
            'status' => 'cancelled',
            'priority_decision' => 'lost_slot',
        ]);
    }

    public function test_request_after_decision_window_resolution_conflicts_with_confirmed_booking(): void
    {
        DB::table('system_settings')
            ->where('key', 'booking_decision_window_seconds')
            ->update(['value' => '30', 'updated_at' => now()]);

        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '10:00');
        $booking = $this->postJson('/api/bookings', $payload)->assertStatus(202)->json();

        Carbon::setTestNow(now()->addSeconds(31));
        app(BookingDecisionService::class)->resolveDueGroups();

        $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '10:00'
        ))->assertConflict()->assertJsonPath('conflict', true);

        $this->assertDatabaseHas('booking_request', [
            'booking_id' => $booking['booking_id'],
            'status' => 'confirmed',
        ]);
    }

    public function test_non_overlapping_decision_window_requests_are_all_confirmed(): void
    {
        DB::table('system_settings')
            ->where('key', 'booking_decision_window_seconds')
            ->update(['value' => '30', 'updated_at' => now()]);

        $first = $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '09:00'
        ))->assertStatus(202)->json();
        $second = $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-02',
            '2026-11-02',
            '10:00',
            '11:00'
        ))->assertStatus(202)->json();

        Carbon::setTestNow(now()->addSeconds(31));
        app(BookingDecisionService::class)->resolveDueGroups();

        $this->assertDatabaseHas('booking_request', ['booking_id' => $first['booking_id'], 'status' => 'confirmed']);
        $this->assertDatabaseHas('booking_request', ['booking_id' => $second['booking_id'], 'status' => 'confirmed']);
    }

    public function test_zero_window_confirms_instantly(): void
    {
        DB::table('system_settings')
            ->where('key', 'booking_decision_window_seconds')
            ->update(['value' => '0', 'updated_at' => now()]);

        $this->postJson('/api/bookings', $this->bookingPayload(
            '2026-11-02',
            '2026-11-02',
            '08:00',
            '09:00'
        ))->assertCreated()->assertJsonPath('status', 'confirmed');
    }

    public function test_racing_requests_resolve_once(): void
    {
        DB::table('system_settings')
            ->where('key', 'booking_decision_window_seconds')
            ->update(['value' => '30', 'updated_at' => now()]);

        $firstPayload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '10:00');
        $firstPayload['priority_category_id'] = 5;
        $first = $this->postJson('/api/bookings', $firstPayload)->assertStatus(202)->json();
        $secondPayload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '10:00');
        $secondPayload['priority_category_id'] = 5;
        $second = $this->postJson('/api/bookings', $secondPayload)->assertStatus(202)->json();

        Carbon::setTestNow(now()->addSeconds(31));
        $decisionService = app(BookingDecisionService::class);
        $decisionService->resolveDueGroups();
        $decisionService->resolveDueGroups();

        $this->assertDatabaseHas('booking_request', ['booking_id' => $first['booking_id'], 'status' => 'confirmed']);
        $this->assertDatabaseHas('booking_request', ['booking_id' => $second['booking_id'], 'status' => 'cancelled']);
    }

    private function vehicleFallbackId(): int
    {
        return (int) DB::table('priority_categories')
            ->where('slug', 'personal-other-vehicle')
            ->value('id');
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

    /**
     * @param  array<string, mixed>  $preview
     * @return array<string, mixed>
     */
    private function firstSpecialEventRelocationChoice(
        array $preview,
        string $group = 'same_date_next_month',
    ): array {
        $event = $preview['affected_special_events'][0];
        $candidate = collect($event['candidates'])
            ->firstWhere('group', $group)
            ?? $event['candidates'][0];

        return [
            'booking_id' => (int) $event['booking_id'],
            'resource_ids' => $candidate['resource_ids'],
            'start_date' => $candidate['start_date'],
            'end_date' => $candidate['end_date'],
            'start_time' => $candidate['start_time'],
            'end_time' => $candidate['end_time'],
            'relocation_month' => $candidate['relocation_month'],
        ];
    }

    /**
     * @return array{batch_id: string, booking_id: int, booking_response: array<string, mixed>}
     */
    private function applyBookingOverrideForUndo(BookingRequest $specialEvent): array
    {
        Mail::fake();
        $this->resource->update(['buffer_minutes' => 1440]);
        ResourceBlockedPeriod::create([
            'resource_id' => $this->resource->resource_id,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'reason' => 'Unavailable for the target month',
        ]);
        Sanctum::actingAs($this->createAdmin());

        $payload = $this->bookingPayload('2026-11-02', '2026-11-02', '08:00', '09:00');
        $payload['special_event_override_reason'] = 'Urgent public safety briefing';
        $preview = $this->postJson('/api/bookings', $payload)
            ->assertStatus(409)
            ->assertJsonPath('reason', 'needs_reallocation')
            ->assertJsonPath('affected_special_events.0.booking_id', $specialEvent->booking_id);
        $payload['special_event_relocations'] = [
            $this->firstSpecialEventRelocationChoice($preview->json(), 'other_resources'),
        ];
        $bookingResponse = $this->postJson('/api/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('status', 'confirmed')
            ->json();

        return [
            'batch_id' => $bookingResponse['priority_event_batch_id'],
            'booking_id' => (int) $bookingResponse['booking_id'],
            'booking_response' => $bookingResponse,
        ];
    }
}
