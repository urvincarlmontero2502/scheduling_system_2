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
        if (Schema::hasTable('booking_request')) {
            if (Schema::hasColumn('booking_request', 'priority_document_verified_by')) {
                Schema::table('booking_request', function (Blueprint $table) {
                    $table->dropForeign(['priority_document_verified_by']);
                });
            }

            $bookingColumns = array_values(array_filter([
                'priority_document_path',
                'priority_document_status',
                'priority_document_due_at',
                'priority_document_verified_at',
                'priority_document_verified_by',
            ], fn (string $column): bool => Schema::hasColumn('booking_request', $column)));

            if ($bookingColumns !== []) {
                Schema::table('booking_request', function (Blueprint $table) use ($bookingColumns) {
                    $table->dropColumn($bookingColumns);
                });
            }
        }

        if (Schema::hasTable('priority_categories')) {
            $categoryColumns = array_values(array_filter([
                'allows_document',
                'requires_document',
            ], fn (string $column): bool => Schema::hasColumn('priority_categories', $column)));

            if ($categoryColumns !== []) {
                Schema::table('priority_categories', function (Blueprint $table) use ($categoryColumns) {
                    $table->dropColumn($categoryColumns);
                });
            }
        }

        if (
            Schema::hasTable('booking_priority_audits')
            && Schema::hasColumn('booking_priority_audits', 'document_status')
        ) {
            Schema::table('booking_priority_audits', function (Blueprint $table) {
                $table->dropIndex(['user_id', 'document_status', 'created_at']);
                $table->dropColumn('document_status');
            });
        }

        Schema::dropIfExists('user_priority_review_flags');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('priority_categories')) {
            Schema::table('priority_categories', function (Blueprint $table) {
                if (! Schema::hasColumn('priority_categories', 'allows_document')) {
                    $table->boolean('allows_document')->default(false);
                }
                if (! Schema::hasColumn('priority_categories', 'requires_document')) {
                    $table->boolean('requires_document')->default(false);
                }
            });
        }

        if (Schema::hasTable('booking_request')) {
            Schema::table('booking_request', function (Blueprint $table) {
                if (! Schema::hasColumn('booking_request', 'priority_document_path')) {
                    $table->string('priority_document_path')->nullable();
                }
                if (! Schema::hasColumn('booking_request', 'priority_document_status')) {
                    $table->string('priority_document_status', 24)->default('not_required');
                }
                if (! Schema::hasColumn('booking_request', 'priority_document_due_at')) {
                    $table->timestamp('priority_document_due_at')->nullable();
                }
                if (! Schema::hasColumn('booking_request', 'priority_document_verified_at')) {
                    $table->timestamp('priority_document_verified_at')->nullable();
                }
                if (! Schema::hasColumn('booking_request', 'priority_document_verified_by')) {
                    $table->foreignId('priority_document_verified_by')
                        ->nullable()
                        ->constrained('users', 'user_id')
                        ->nullOnDelete();
                }
            });
        }

        if (
            Schema::hasTable('booking_priority_audits')
            && ! Schema::hasColumn('booking_priority_audits', 'document_status')
        ) {
            Schema::table('booking_priority_audits', function (Blueprint $table) {
                $table->string('document_status', 24)->default('not_required');
                $table->index(['user_id', 'document_status', 'created_at']);
            });
        }

        if (! Schema::hasTable('user_priority_review_flags')) {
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
    }
};
