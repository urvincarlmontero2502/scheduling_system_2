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
        DB::table('priority_categories')->update([
            'allows_document' => false,
            'requires_document' => false,
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('priority_categories')
            ->whereIn('slug', [
                'emergency-response',
                'emergency-safety-training',
                'gad-activity',
                'health-welfare-program',
                'government-mandated-activity',
                'vehicle-emergency-medical-transport',
                'vehicle-relief-goods-cargo-delivery',
                'vehicle-official-government-travel',
            ])
            ->update([
                'allows_document' => true,
                'requires_document' => true,
            ]);

        DB::table('priority_categories')
            ->whereIn('slug', [
                'official-event',
                'class-academic',
                'meeting-conference',
            ])
            ->update([
                'allows_document' => true,
                'requires_document' => false,
            ]);
    }
};
