<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('priority_categories')
            ->where('slug', 'emergency-response')
            ->where('applies_to', '!=', 'facility')
            ->update([
                'applies_to' => 'facility',
                'updated_at' => now(),
            ]);

        $categories = [
            [
                'slug' => 'emergency-response-transport',
                'name' => 'Emergency response transport',
                'description' => 'Transport for rescue or response vehicles during a disaster or incident.',
                'tier' => 1,
                'safety_score' => 5,
                'mandated_score' => 5,
                'time_sensitivity_score' => 5,
                'people_affected_score' => 4,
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
            ],
            [
                'slug' => 'personal-other-vehicle-use',
                'name' => 'Personal / other vehicle use',
                'description' => 'Personal use or another non-official vehicle purpose not listed above.',
                'tier' => 4,
                'safety_score' => 0,
                'mandated_score' => 0,
                'time_sensitivity_score' => 0,
                'people_affected_score' => 0,
            ],
        ];
        $sortOrder = (int) DB::table('priority_categories')
            ->where('applies_to', 'vehicle')
            ->max('sort_order');

        foreach ($categories as $category) {
            if (DB::table('priority_categories')->where('slug', $category['slug'])->exists()) {
                continue;
            }

            DB::table('priority_categories')->insert([
                ...$category,
                'applies_to' => 'vehicle',
                'is_active' => true,
                'sort_order' => ++$sortOrder,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Categories may already be referenced by bookings, so rollback preserves them.
    }
};
