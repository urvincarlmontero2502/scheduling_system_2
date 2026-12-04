<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_request', function (Blueprint $table) {
            $table->unsignedTinyInteger('priority_tier')->default(4)->after('priority_score');
        });

        DB::table('booking_request')->update([
            'priority_tier' => DB::raw(
                'COALESCE((SELECT tier FROM priority_categories WHERE priority_categories.id = booking_request.priority_category_id), 4)'
            ),
        ]);
    }

    public function down(): void
    {
        Schema::table('booking_request', function (Blueprint $table) {
            $table->dropColumn('priority_tier');
        });
    }
};
