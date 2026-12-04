<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('priority_event_batches', function (Blueprint $table) {
            $table->uuid('batch_id')->primary();
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users', 'user_id')
                ->nullOnDelete();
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

        Schema::table('booking_request', function (Blueprint $table) {
            $table->uuid('priority_event_batch_id')->nullable();
            $table->foreign('priority_event_batch_id')
                ->references('batch_id')
                ->on('priority_event_batches')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('booking_request', function (Blueprint $table) {
            $table->dropForeign(['priority_event_batch_id']);
            $table->dropColumn('priority_event_batch_id');
        });

        Schema::dropIfExists('priority_event_batches');
    }
};
