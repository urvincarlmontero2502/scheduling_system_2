<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('booking_facilities', function (Blueprint $table) {
            $table->foreignId('booking_id')
                ->constrained('booking_request', 'booking_id')
                ->cascadeOnDelete();
            $table->foreignId('resource_id')
                ->constrained('resources', 'resource_id')
                ->cascadeOnDelete();
            $table->decimal('price_per_day', 10, 2)->nullable();
            $table->primary(['booking_id', 'resource_id']);
            $table->index('resource_id');
        });

        $existingFacilityBookings = DB::table('booking_request')
            ->join('resources', 'resources.resource_id', '=', 'booking_request.resource_id')
            ->where('resources.type', 'facility')
            ->selectRaw(
                'booking_request.booking_id, resources.resource_id, COALESCE(booking_request.price_per_day, resources.price_per_day) as price_per_day'
            );

        DB::table('booking_facilities')->insertUsing(
            ['booking_id', 'resource_id', 'price_per_day'],
            $existingFacilityBookings
        );

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE booking_facilities ENABLE ROW LEVEL SECURITY');
            DB::statement('
                CREATE POLICY "Allow authenticated read/write"
                ON booking_facilities
                FOR ALL
                TO authenticated, service_role
                USING (true)
                WITH CHECK (true)
            ');
            DB::statement('GRANT SELECT ON booking_facilities TO anon');
            DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON booking_facilities TO authenticated');
            DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON booking_facilities TO service_role');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP POLICY IF EXISTS "Allow authenticated read/write" ON booking_facilities');
            DB::statement('ALTER TABLE booking_facilities DISABLE ROW LEVEL SECURITY');
        }

        Schema::dropIfExists('booking_facilities');
    }
};
