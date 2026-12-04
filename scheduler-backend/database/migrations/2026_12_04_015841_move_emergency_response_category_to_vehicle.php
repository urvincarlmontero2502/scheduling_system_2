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
            ->where('applies_to', 'facility')
            ->update([
                'applies_to' => 'vehicle',
                'updated_at' => now(),
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('priority_categories')
            ->where('slug', 'emergency-response')
            ->where('applies_to', 'vehicle')
            ->update([
                'applies_to' => 'facility',
                'updated_at' => now(),
            ]);
    }
};
