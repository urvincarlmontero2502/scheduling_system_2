<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PriorityEventSchemaTest extends TestCase
{
    public function test_fresh_postgresql_migrations_create_all_columns_written_by_booking_override(): void
    {
        $driver = DB::connection()->getDriverName();
        if (getenv('REQUIRE_POSTGRES_TESTS') === '1') {
            $this->assertSame('pgsql', $driver);
        } elseif ($driver !== 'pgsql') {
            $this->markTestSkipped('This migration compatibility test runs against PostgreSQL in CI.');
        }

        $columnsByTable = [
            'booking_request' => [
                'booking_id',
                'user_id',
                'resource_id',
                'full_name',
                'purpose',
                'destination',
                'price_per_day',
                'price_per_hour',
                'start_date',
                'end_date',
                'start_time',
                'end_time',
                'cell_number',
                'address',
                'email',
                'status',
                'attendees',
                'priority',
                'priority_category_id',
                'activity_title',
                'priority_tier',
                'priority_decision',
                'priority_event_batch_id',
                'reference_id',
                'special_event_template_id',
                'is_special_event',
            ],
            'priority_event_batches' => [
                'batch_id',
                'created_by',
                'reason',
                'mode',
                'resource_ids',
                'start_date',
                'end_date',
                'start_time',
                'end_time',
                'status',
                'moves',
                'created_at',
                'updated_at',
            ],
            'special_event_moves' => [
                'id',
                'batch_id',
                'booking_id',
                'template_id',
                'original_resource_id',
                'original_date',
                'new_resource_id',
                'new_date',
                'moved_by',
                'created_at',
                'updated_at',
            ],
            'booking_priority_audits' => [
                'booking_id',
                'user_id',
                'priority_category_id',
                'actor_user_id',
                'decision',
                'details',
                'created_at',
            ],
            'booking_vehicles' => [
                'booking_id',
                'resource_id',
                'price_per_hour',
            ],
            'notifications' => [
                'booking_id',
                'user_id',
                'type',
                'title',
                'message',
                'is_read',
                'created_at',
            ],
            'activity_logs' => [
                'actor_id',
                'actor_name',
                'actor_role',
                'action',
                'subject_type',
                'subject_id',
                'description',
                'properties',
                'created_at',
            ],
        ];

        foreach ($columnsByTable as $table => $columns) {
            $this->assertSame(true, Schema::hasTable($table), "Missing table: {$table}");
            foreach ($columns as $column) {
                $this->assertSame(
                    true,
                    Schema::hasColumn($table, $column),
                    "Missing column: {$table}.{$column}",
                );
            }
        }

        $this->assertSame(false, Schema::hasColumn('booking_priority_audits', 'document_status'));
    }

    public function test_postgresql_priority_category_resource_type_constraint_is_preserved(): void
    {
        $driver = DB::connection()->getDriverName();
        if (getenv('REQUIRE_POSTGRES_TESTS') === '1') {
            $this->assertSame('pgsql', $driver);
        } elseif ($driver !== 'pgsql') {
            $this->markTestSkipped('This migration compatibility test runs against PostgreSQL in CI.');
        }

        try {
            DB::table('priority_categories')->insert([
                'slug' => 'invalid-applies-to-test',
                'name' => 'Invalid applies-to test',
                'description' => 'Must be rejected by the resource-type constraint.',
                'tier' => 4,
                'applies_to' => 'invalid',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException $exception) {
            $this->assertStringContainsString(
                'priority_categories_applies_to_check',
                $exception->getMessage(),
            );

            return;
        }

        $this->fail('PostgreSQL accepted an unsupported priority-category resource type.');
    }
}
