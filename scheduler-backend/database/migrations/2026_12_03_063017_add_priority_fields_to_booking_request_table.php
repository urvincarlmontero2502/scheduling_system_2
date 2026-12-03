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
        Schema::table('booking_request', function (Blueprint $table) {
            $table->foreignId('priority_category_id')
                ->nullable()
                ->after('priority')
                ->constrained('priority_categories')
                ->nullOnDelete();
            $table->string('activity_title')->nullable()->after('priority_category_id');
            $table->unsignedTinyInteger('priority_score')->default(1)->after('activity_title');
            $table->string('priority_document_path')->nullable()->after('priority_score');
            $table->string('priority_document_status', 24)->default('not_required')->after('priority_document_path');
            $table->timestamp('priority_document_due_at')->nullable()->after('priority_document_status');
            $table->timestamp('priority_document_verified_at')->nullable()->after('priority_document_due_at');
            $table->foreignId('priority_document_verified_by')
                ->nullable()
                ->after('priority_document_verified_at')
                ->constrained('users', 'user_id')
                ->nullOnDelete();
            $table->string('priority_decision', 48)->default('regular_priority')->after('priority_document_verified_by');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('booking_request', function (Blueprint $table) {
            $table->dropForeign(['priority_category_id']);
            $table->dropForeign(['priority_document_verified_by']);
            $table->dropColumn([
                'priority_category_id',
                'activity_title',
                'priority_score',
                'priority_document_path',
                'priority_document_status',
                'priority_document_due_at',
                'priority_document_verified_at',
                'priority_document_verified_by',
                'priority_decision',
            ]);
        });
    }
};
