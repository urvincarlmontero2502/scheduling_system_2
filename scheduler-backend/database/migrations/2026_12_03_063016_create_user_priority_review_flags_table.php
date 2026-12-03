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
        Schema::create('user_priority_review_flags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')
                ->constrained('users', 'user_id')
                ->cascadeOnDelete();
            $table->unsignedSmallInteger('failure_count');
            $table->timestamp('window_started_at');
            $table->timestamp('flagged_at')->useCurrent();
            $table->foreignId('cleared_by')
                ->nullable()
                ->constrained('users', 'user_id')
                ->nullOnDelete();
            $table->timestamp('cleared_at')->nullable();
            $table->text('clear_reason')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'cleared_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_priority_review_flags');
    }
};
