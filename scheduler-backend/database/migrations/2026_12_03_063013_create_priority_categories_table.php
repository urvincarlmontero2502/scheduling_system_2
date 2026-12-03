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
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        $now = now();
        DB::table('priority_categories')->insert([
            [
                'slug' => 'emergency-response',
                'name' => 'Emergency response',
                'description' => 'Immediate response to a disaster, public-safety incident, or urgent threat.',
                'tier' => 1,
                'safety_score' => 5,
                'mandated_score' => 5,
                'time_sensitivity_score' => 5,
                'people_affected_score' => 4,
                'allows_document' => true,
                'requires_document' => true,
                'sort_order' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'emergency-safety-training',
                'name' => 'Emergency/safety training',
                'description' => 'Preparedness, emergency-response, or safety training for personnel or residents.',
                'tier' => 1,
                'safety_score' => 5,
                'mandated_score' => 4,
                'time_sensitivity_score' => 4,
                'people_affected_score' => 5,
                'allows_document' => true,
                'requires_document' => true,
                'sort_order' => 2,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'gad-activity',
                'name' => 'GAD activity',
                'description' => 'A Gender and Development program or activity.',
                'tier' => 2,
                'safety_score' => 1,
                'mandated_score' => 5,
                'time_sensitivity_score' => 2,
                'people_affected_score' => 4,
                'allows_document' => true,
                'requires_document' => true,
                'sort_order' => 3,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'health-welfare-program',
                'name' => 'Health and welfare program',
                'description' => 'A public-health, social-service, or community-welfare activity.',
                'tier' => 2,
                'safety_score' => 4,
                'mandated_score' => 2,
                'time_sensitivity_score' => 2,
                'people_affected_score' => 4,
                'allows_document' => true,
                'requires_document' => true,
                'sort_order' => 4,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'government-mandated-activity',
                'name' => 'Government/institutional mandated activity',
                'description' => 'An activity required by law, regulation, or official government directive.',
                'tier' => 2,
                'safety_score' => 2,
                'mandated_score' => 5,
                'time_sensitivity_score' => 1,
                'people_affected_score' => 2,
                'allows_document' => true,
                'requires_document' => true,
                'sort_order' => 5,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'official-event',
                'name' => 'Official event',
                'description' => 'An official LGU, barangay, or institutional ceremony or event.',
                'tier' => 3,
                'safety_score' => 1,
                'mandated_score' => 2,
                'time_sensitivity_score' => 2,
                'people_affected_score' => 3,
                'allows_document' => true,
                'requires_document' => false,
                'sort_order' => 6,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'class-academic',
                'name' => 'Class/academic',
                'description' => 'A class, school, or academic activity.',
                'tier' => 3,
                'safety_score' => 1,
                'mandated_score' => 2,
                'time_sensitivity_score' => 1,
                'people_affected_score' => 3,
                'allows_document' => true,
                'requires_document' => false,
                'sort_order' => 7,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'meeting-conference',
                'name' => 'Meeting/conference',
                'description' => 'An official meeting, conference, or coordination session.',
                'tier' => 3,
                'safety_score' => 0,
                'mandated_score' => 2,
                'time_sensitivity_score' => 1,
                'people_affected_score' => 3,
                'allows_document' => true,
                'requires_document' => false,
                'sort_order' => 8,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'community-event',
                'name' => 'Community event',
                'description' => 'A community gathering, outreach, or local activity.',
                'tier' => 4,
                'safety_score' => 1,
                'mandated_score' => 1,
                'time_sensitivity_score' => 2,
                'people_affected_score' => 2,
                'allows_document' => false,
                'requires_document' => false,
                'sort_order' => 9,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'sports-recreation',
                'name' => 'Sports/recreation',
                'description' => 'A sports, recreation, or leisure activity.',
                'tier' => 4,
                'safety_score' => 0,
                'mandated_score' => 0,
                'time_sensitivity_score' => 1,
                'people_affected_score' => 2,
                'allows_document' => false,
                'requires_document' => false,
                'sort_order' => 10,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'personal-other',
                'name' => 'Personal/other',
                'description' => 'Personal use or another purpose not listed above.',
                'tier' => 4,
                'safety_score' => 0,
                'mandated_score' => 0,
                'time_sensitivity_score' => 1,
                'people_affected_score' => 0,
                'allows_document' => false,
                'requires_document' => false,
                'sort_order' => 11,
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
        Schema::dropIfExists('priority_categories');
    }
};
