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
        Schema::create('special_event_moves', function (Blueprint $table) {
            $table->id();
            $table->uuid('batch_id')->index();
            $table->foreignId('booking_id')
                ->constrained('booking_request', 'booking_id')
                ->restrictOnDelete();
            $table->foreignId('template_id')
                ->nullable()
                ->constrained('special_event_templates')
                ->nullOnDelete();
            $table->foreignId('original_resource_id')
                ->constrained('resources', 'resource_id')
                ->restrictOnDelete();
            $table->date('original_date');
            $table->foreignId('new_resource_id')
                ->constrained('resources', 'resource_id')
                ->restrictOnDelete();
            $table->date('new_date');
            $table->foreignId('moved_by')
                ->nullable()
                ->constrained('users', 'user_id')
                ->nullOnDelete();
            $table->timestamps();

            $table->index(['template_id', 'original_resource_id', 'original_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('special_event_moves');
    }
};
