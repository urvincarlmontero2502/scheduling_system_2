<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('priority_categories')
            ->where('applies_to', 'all')
            ->update(['applies_to' => 'facility']);
    }

    public function down(): void {}
};
