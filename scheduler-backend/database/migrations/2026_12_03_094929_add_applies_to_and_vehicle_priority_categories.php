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
        Schema::table('priority_categories', function (Blueprint $table) {
            $table->string('applies_to')->default('all')->after('requires_document');
        });

        $now = now();
        DB::table('priority_categories')->insert([
            [
                'slug' => 'vehicle-emergency-medical-transport',
                'name' => 'Emergency medical transport',
                'description' => 'Urgent transport of patients or medical teams to provide immediate medical care.',
                'tier' => 1,
                'safety_score' => 5,
                'mandated_score' => 5,
                'time_sensitivity_score' => 5,
                'people_affected_score' => 5,
                'allows_document' => true,
                'requires_document' => true,
                'applies_to' => 'vehicle',
                'sort_order' => 12,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'vehicle-relief-goods-cargo-delivery',
                'name' => 'Relief goods / cargo delivery',
                'description' => 'Delivery of relief supplies or essential cargo for a documented relief operation.',
                'tier' => 2,
                'safety_score' => 4,
                'mandated_score' => 4,
                'time_sensitivity_score' => 4,
                'people_affected_score' => 4,
                'allows_document' => true,
                'requires_document' => true,
                'applies_to' => 'vehicle',
                'sort_order' => 13,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'vehicle-official-government-travel',
                'name' => 'Official government travel',
                'description' => 'Official travel by government personnel to perform public duties or mandated services.',
                'tier' => 2,
                'safety_score' => 2,
                'mandated_score' => 5,
                'time_sensitivity_score' => 3,
                'people_affected_score' => 3,
                'allows_document' => true,
                'requires_document' => true,
                'applies_to' => 'vehicle',
                'sort_order' => 14,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'vehicle-delegate-participant-transport',
                'name' => 'Delegate / participant transport',
                'description' => 'Transportation for delegates or participants attending an organized program or activity.',
                'tier' => 3,
                'safety_score' => 1,
                'mandated_score' => 3,
                'time_sensitivity_score' => 2,
                'people_affected_score' => 3,
                'allows_document' => false,
                'requires_document' => false,
                'applies_to' => 'vehicle',
                'sort_order' => 15,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'vehicle-school-academic-trip',
                'name' => 'School or academic trip',
                'description' => 'Transportation for a school, educational, or academic field trip.',
                'tier' => 3,
                'safety_score' => 2,
                'mandated_score' => 2,
                'time_sensitivity_score' => 2,
                'people_affected_score' => 3,
                'allows_document' => false,
                'requires_document' => false,
                'applies_to' => 'vehicle',
                'sort_order' => 16,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'vehicle-cargo-hauling-non-emergency',
                'name' => 'Cargo / hauling (non-emergency)',
                'description' => 'Non-emergency movement of equipment, supplies, or other cargo.',
                'tier' => 3,
                'safety_score' => 1,
                'mandated_score' => 1,
                'time_sensitivity_score' => 1,
                'people_affected_score' => 2,
                'allows_document' => false,
                'requires_document' => false,
                'applies_to' => 'vehicle',
                'sort_order' => 17,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'vehicle-community-event-transport',
                'name' => 'Community event transport',
                'description' => 'Transportation for attendees, volunteers, or participants of a community event.',
                'tier' => 4,
                'safety_score' => 1,
                'mandated_score' => 1,
                'time_sensitivity_score' => 1,
                'people_affected_score' => 1,
                'allows_document' => false,
                'requires_document' => false,
                'applies_to' => 'vehicle',
                'sort_order' => 18,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'vehicle-sports-team-transport',
                'name' => 'Sports team transport',
                'description' => 'Transportation for athletes, coaches, or a team attending a sports activity.',
                'tier' => 4,
                'safety_score' => 0,
                'mandated_score' => 0,
                'time_sensitivity_score' => 1,
                'people_affected_score' => 2,
                'allows_document' => false,
                'requires_document' => false,
                'applies_to' => 'vehicle',
                'sort_order' => 19,
                'is_active' => true,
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
                'vehicle-emergency-medical-transport',
                'vehicle-relief-goods-cargo-delivery',
                'vehicle-official-government-travel',
                'vehicle-delegate-participant-transport',
                'vehicle-school-academic-trip',
                'vehicle-cargo-hauling-non-emergency',
                'vehicle-community-event-transport',
                'vehicle-sports-team-transport',
            ])
            ->delete();

        Schema::table('priority_categories', function (Blueprint $table) {
            $table->dropColumn('applies_to');
        });
    }
};
