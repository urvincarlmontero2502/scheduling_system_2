<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasIndex('priority_categories', 'priority_categories_name_unique', 'unique')) {
            Schema::table('priority_categories', function (Blueprint $table) {
                $table->dropUnique('priority_categories_name_unique');
            });
        }

        if (DB::table('priority_categories')->where('slug', 'personal-other-vehicle')->exists()) {
            return;
        }

        $sortOrder = (int) DB::table('priority_categories')
            ->where('applies_to', 'vehicle')
            ->max('sort_order');

        DB::table('priority_categories')->insert([
            'slug' => 'personal-other-vehicle',
            'name' => 'Personal / other vehicle use',
            'description' => 'Any vehicle or equipment use that does not fit another category.',
            'tier' => 4,
            'safety_score' => 0,
            'mandated_score' => 0,
            'time_sensitivity_score' => 0,
            'people_affected_score' => 0,
            'applies_to' => 'vehicle',
            'is_active' => true,
            'sort_order' => $sortOrder + 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Keep the category and its non-unique display name; bookings may reference it.
    }
};
