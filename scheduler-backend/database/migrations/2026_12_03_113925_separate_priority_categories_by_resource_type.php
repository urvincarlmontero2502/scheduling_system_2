<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('priority_categories')
            ->where('applies_to', 'all')
            ->update(['applies_to' => 'facility']);

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE priority_categories DROP CONSTRAINT IF EXISTS priority_categories_applies_to_check');
            DB::statement('ALTER TABLE priority_categories ALTER COLUMN applies_to TYPE VARCHAR(255)');
            DB::statement("ALTER TABLE priority_categories ALTER COLUMN applies_to SET DEFAULT 'facility'");
            DB::statement(
                "ALTER TABLE priority_categories ADD CONSTRAINT priority_categories_applies_to_check CHECK (applies_to IN ('facility', 'vehicle'))"
            );
        } else {
            Schema::table('priority_categories', function (Blueprint $table) {
                $table->enum('applies_to', ['facility', 'vehicle'])
                    ->default('facility')
                    ->change();
            });
        }

        $now = now();
        DB::table('priority_categories')->insert([
            [
                'slug' => 'emergency-response-transport',
                'name' => 'Emergency response transport',
                'description' => 'Urgent transport to support immediate emergency response, rescue, or disaster operations.',
                'tier' => 1,
                'safety_score' => 5,
                'mandated_score' => 5,
                'time_sensitivity_score' => 5,
                'people_affected_score' => 5,
                'allows_document' => false,
                'requires_document' => false,
                'applies_to' => 'vehicle',
                'is_active' => true,
                'sort_order' => 20,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'gad-activity-transport',
                'name' => 'GAD activity transport',
                'description' => 'Vehicle transport for a Gender and Development (GAD) activity or program.',
                'tier' => 2,
                'safety_score' => 1,
                'mandated_score' => 5,
                'time_sensitivity_score' => 2,
                'people_affected_score' => 4,
                'allows_document' => false,
                'requires_document' => false,
                'applies_to' => 'vehicle',
                'is_active' => true,
                'sort_order' => 21,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'health-welfare-outreach-transport',
                'name' => 'Health and welfare outreach transport',
                'description' => 'Transport for health services, medical outreach, or community welfare programs.',
                'tier' => 2,
                'safety_score' => 4,
                'mandated_score' => 2,
                'time_sensitivity_score' => 2,
                'people_affected_score' => 4,
                'allows_document' => false,
                'requires_document' => false,
                'applies_to' => 'vehicle',
                'is_active' => true,
                'sort_order' => 22,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'official-event-transport',
                'name' => 'Official event transport',
                'description' => 'Vehicle use for an official municipal, barangay, or institutional event.',
                'tier' => 3,
                'safety_score' => 1,
                'mandated_score' => 2,
                'time_sensitivity_score' => 2,
                'people_affected_score' => 3,
                'allows_document' => false,
                'requires_document' => false,
                'applies_to' => 'vehicle',
                'is_active' => true,
                'sort_order' => 23,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'personal-other-vehicle-use',
                'name' => 'Personal / other vehicle use',
                'description' => 'Personal use or another non-official vehicle purpose not listed above.',
                'tier' => 4,
                'safety_score' => 0,
                'mandated_score' => 0,
                'time_sensitivity_score' => 1,
                'people_affected_score' => 0,
                'allows_document' => false,
                'requires_document' => false,
                'applies_to' => 'vehicle',
                'is_active' => true,
                'sort_order' => 24,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('priority_categories')
            ->whereIn('slug', [
                'emergency-response-transport',
                'gad-activity-transport',
                'health-welfare-outreach-transport',
                'official-event-transport',
                'personal-other-vehicle-use',
            ])
            ->delete();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE priority_categories DROP CONSTRAINT IF EXISTS priority_categories_applies_to_check');
        }

        Schema::table('priority_categories', function (Blueprint $table) {
            $table->string('applies_to')->default('all')->change();
        });

        DB::table('priority_categories')
            ->whereIn('slug', [
                'emergency-response',
                'emergency-safety-training',
                'gad-activity',
                'health-welfare-program',
                'government-mandated-activity',
                'official-event',
                'class-academic',
                'meeting-conference',
                'community-event',
                'sports-recreation',
                'personal-other',
            ])
            ->update(['applies_to' => 'all']);
    }
};
