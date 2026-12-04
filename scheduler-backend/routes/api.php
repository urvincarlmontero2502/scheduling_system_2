<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\BookingRemovalRequestController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PriorityCategoryController;
use App\Http\Controllers\PriorityEventController;
use App\Http\Controllers\RegistrationController;
use App\Http\Controllers\ResourceController;
use App\Http\Controllers\ResourceReportController;
use App\Http\Controllers\SpecialEventMoveController;
use App\Http\Controllers\SpecialEventTemplateController;
use App\Http\Controllers\SystemSettingsController;
use App\Http\Controllers\UploadController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Public Health Check Endpoint
Route::get('/health', function () {
    $databaseDriver = null;

    try {
        $connection = DB::connection();
        $connection->getPdo();
        $dbConnected = true;
        $databaseDriver = $connection->getDriverName();
    } catch (Exception $e) {
        $dbConnected = false;
    }

    return response()->json([
        'api' => true,
        'database' => $dbConnected,
        'database_driver' => $databaseDriver,
        'booking_decision_schema' => $dbConnected ? [
            'decision_at' => Schema::hasColumn('booking_request', 'decision_at'),
            'cancellation_reason' => Schema::hasColumn('booking_request', 'cancellation_reason'),
            'resolution_suggestions' => Schema::hasColumn('booking_request', 'resolution_suggestions'),
            'setting_table' => Schema::hasTable('system_settings'),
        ] : null,
    ]);
});

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:3,1');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1');
Route::post('/verify-email-change', [AuthController::class, 'verifyEmailChange']);
Route::get('/auth/google', [AuthController::class, 'redirectToGoogle'])
    ->middleware('throttle:10,1');
Route::post('/auth/google/callback', [AuthController::class, 'handleGoogleCallback'])
    ->middleware('throttle:10,1'); // 10 attempts per minute
Route::post('/auth/google/complete-registration', [AuthController::class, 'completeGoogleRegistration']);

// Admin-only diagnostic endpoints for schema troubleshooting
Route::get('/diagnostics/oauth-schema', function () {
    $missing = [];
    $columns = [];
    $tablesOk = true;

    try {
        $columns = DB::connection()
            ->select("SELECT column_name FROM information_schema.columns WHERE table_name = 'users'");
        $columnNames = array_map(fn ($c) => $c->column_name, $columns);

        foreach (['google_id', 'email_verified_at', 'full_name', 'email', 'password_hash', 'role'] as $col) {
            if (! in_array($col, $columnNames)) {
                $missing[] = $col;
            }
        }
    } catch (Exception $e) {
        $missing = ['error: '.$e->getMessage()];
    }

    try {
        DB::connection()->select('SELECT 1 FROM personal_access_tokens LIMIT 1');
    } catch (Exception $e) {
        $tablesOk = false;
        $missing[] = 'personal_access_tokens table missing';
    }

    return response()->json([
        'users_columns' => array_map(fn ($c) => $c->column_name, $columns),
        'missing_columns' => $missing,
        'tokens_table_exists' => $tablesOk,
        'all_required_present' => empty($missing),
    ]);
})->middleware(['auth:sanctum', 'admin']);

// Diagnostic: check resources table schema
Route::get('/diagnostics/resources-schema', function () {
    $result = ['resources_table_exists' => true, 'columns' => [], 'missing_columns' => []];

    try {
        $cols = DB::connection()
            ->select("SELECT column_name FROM information_schema.columns WHERE table_name = 'resources'");
        $result['columns'] = array_map(fn ($c) => $c->column_name, $cols);

        foreach (['resource_id', 'name', 'type', 'status', 'image', 'description'] as $col) {
            if (! in_array($col, $result['columns'])) {
                $result['missing_columns'][] = $col;
            }
        }
    } catch (Exception $e) {
        $result['resources_table_exists'] = false;
        $result['error'] = $e->getMessage();
    }

    // Also check detail tables
    try {
        $tables = DB::connection()
            ->select("SELECT table_name FROM information_schema.tables WHERE table_name IN ('facility_details', 'vehicle_details')");
        $result['detail_tables'] = array_map(fn ($t) => $t->table_name, $tables);
    } catch (Exception $e) {
        $result['detail_tables_error'] = $e->getMessage();
    }

    return response()->json($result);
})->middleware(['auth:sanctum', 'admin']);

// Diagnostic: check oauth temp tokens table accessibility
Route::post('/diagnostics/oauth-tokens', function () {
    $result = [
        'table_exists' => true,
        'accessible' => true,
        'token_count' => 0,
        'insert_test' => false,
        'error' => null,
    ];

    try {
        $tableExists = DB::connection()
            ->select("SELECT 1 FROM information_schema.tables WHERE table_name = 'google_oauth_temp_tokens' LIMIT 1");

        $result['table_exists'] = ! empty($tableExists);

        if ($result['table_exists']) {
            $count = DB::connection()
                ->select('SELECT COUNT(*) as cnt FROM google_oauth_temp_tokens');
            $result['token_count'] = (int) $count[0]->cnt;

            // Test write access (insert + delete)
            $testToken = Str::random(64);
            try {
                DB::table('google_oauth_temp_tokens')->insert([
                    'token' => $testToken,
                    'email' => 'diagnostic@test.local',
                    'google_id' => 'test123',
                    'full_name' => 'Diagnostic Test',
                    'avatar' => null,
                    'expires_at' => now()->addMinutes(15),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $result['insert_test'] = true;

                // Verify we can read it back
                $check = DB::table('google_oauth_temp_tokens')
                    ->where('token', $testToken)
                    ->first();
                $result['read_test'] = ! is_null($check);

                // Clean up the test token
                DB::table('google_oauth_temp_tokens')
                    ->where('token', $testToken)
                    ->delete();
            } catch (Exception $e) {
                $result['insert_test'] = false;
                $result['insert_error'] = $e->getMessage();
            }
        }
    } catch (Exception $e) {
        $result['accessible'] = false;
        $result['error'] = $e->getMessage();
    }

    return response()->json($result);
})->middleware(['auth:sanctum', 'admin']);

// Public: get barangays list (no auth required — needed during registration flow)
Route::get('/barangays', [AuthController::class, 'getBarangays']);
Route::get('/user', [AuthController::class, 'user']);

// Public: submit a staff registration request for approval
Route::post('/registration-requests', [RegistrationController::class, 'store'])
    ->middleware('throttle:5,1');

// Public: request and consume an email-verified registration status link
Route::post('/registration-lookup', [RegistrationController::class, 'lookup'])
    ->middleware('throttle:3,1');
Route::post('/registration-lookup/verify', [RegistrationController::class, 'verifyLookup'])
    ->middleware('throttle:10,1');
Route::post('/registration-lookup/cell-number', [RegistrationController::class, 'verifyCellNumberLookup'])
    ->middleware('throttle:10,1');

Route::post('/internal/resolve-due-bookings', [BookingController::class, 'resolveDueInternal']);

Route::middleware('auth:sanctum')->group(function () {

    // Authentication
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::put('/user', [AuthController::class, 'update']);
    Route::put('/user/email', [AuthController::class, 'updateEmail']);
    Route::put('/user/password', [AuthController::class, 'updatePassword']);
    Route::post('/user/profile-image', [AuthController::class, 'updateProfileImage']);

    // Dashboard
    Route::get('/dashboard/stats', [BookingController::class, 'stats']);
    Route::get('/reports', [ResourceReportController::class, 'index']);

    // Activity history is scoped by role inside the controller.
    Route::get('/admin/activity-logs', [ActivityLogController::class, 'index']);

    // System-wide admin settings
    Route::get('/admin/storage-check', [SystemSettingsController::class, 'storageCheck'])
        ->middleware(['admin', 'throttle:5,1']);
    Route::get('/admin/settings/booking-reminder', [SystemSettingsController::class, 'showBookingReminder'])
        ->middleware('admin');
    Route::put('/admin/settings/booking-reminder', [SystemSettingsController::class, 'updateBookingReminder'])
        ->middleware('admin');
    Route::get('/admin/settings/booking-decision-window', [SystemSettingsController::class, 'showBookingDecisionWindow'])
        ->middleware('admin');
    Route::put('/admin/settings/booking-decision-window', [SystemSettingsController::class, 'updateBookingDecisionWindow'])
        ->middleware('admin');

    // Resources
    Route::get('/priority-categories', [PriorityCategoryController::class, 'index']);
    Route::get('/admin/priority-categories', [PriorityCategoryController::class, 'adminIndex'])
        ->middleware('admin');
    Route::put('/admin/priority-categories', [PriorityCategoryController::class, 'bulkUpdate'])
        ->middleware('admin');
    Route::put('/admin/priority-categories/{category}', [PriorityCategoryController::class, 'update'])
        ->middleware('admin');

    Route::get('/resources', [ResourceController::class, 'index']);
    Route::get('/resources/trashed', [ResourceController::class, 'trashed'])
        ->middleware('admin');

    Route::post('/resources', [ResourceController::class, 'store'])
        ->middleware('admin');

    Route::put('/resources/{resource}', [ResourceController::class, 'update'])
        ->middleware('admin');

    Route::post('/resources/{resource}/blocked-periods', [ResourceController::class, 'storeBlockedPeriod'])
        ->middleware('admin');

    Route::delete('/resources/{resource}/blocked-periods/{period}', [ResourceController::class, 'destroyBlockedPeriod'])
        ->middleware('admin');

    Route::delete('/resources/{resource}', [ResourceController::class, 'destroy'])
        ->middleware('admin');

    Route::post('/resources/{id}/restore', [ResourceController::class, 'restore'])
        ->middleware('admin');

    Route::delete('/resources/{id}/force', [ResourceController::class, 'forceDelete'])
        ->middleware('admin');

    // Maintenance toggle
    Route::patch('/resources/{resource}/maintenance/on', [ResourceController::class, 'setMaintenance'])
        ->middleware('admin');
    Route::patch('/resources/{resource}/maintenance/off', [ResourceController::class, 'setAvailable'])
        ->middleware('admin');

    // Bookings
    Route::get('/admin/special-events/move/sources', [SpecialEventMoveController::class, 'sources'])
        ->middleware('admin');
    Route::post('/admin/special-events/move/preview', [SpecialEventMoveController::class, 'preview'])
        ->middleware('admin');
    Route::post('/admin/special-events/move', [SpecialEventMoveController::class, 'apply'])
        ->middleware('admin');
    Route::post('/admin/priority-events/preview', [PriorityEventController::class, 'preview'])
        ->middleware('admin');
    Route::get('/admin/priority-events', [PriorityEventController::class, 'history'])
        ->middleware('admin');
    Route::post('/admin/priority-events', [PriorityEventController::class, 'apply'])
        ->middleware('admin');
    Route::post('/admin/priority-events/{batchId}/undo', [PriorityEventController::class, 'undo'])
        ->middleware('admin');

    Route::get('/special-events', [SpecialEventTemplateController::class, 'index']);
    Route::post('/special-events', [SpecialEventTemplateController::class, 'store'])
        ->middleware('admin');
    Route::put('/special-events/{specialEvent}', [SpecialEventTemplateController::class, 'update'])
        ->middleware('admin');
    Route::delete('/special-events/{specialEvent}', [SpecialEventTemplateController::class, 'destroy'])
        ->middleware('admin');

    Route::get('/bookings/calendar', [BookingController::class, 'calendar']);
    Route::get('/bookings/{booking}/status', [BookingController::class, 'bookingStatus']);
    Route::get('/bookings', [BookingController::class, 'index']);
    Route::get('/bookings/removed', [BookingController::class, 'removed']);
    Route::post('/bookings/{id}/restore', [BookingController::class, 'restore']);
    Route::delete('/bookings/{id}/force', [BookingController::class, 'forceDelete'])
        ->middleware('admin');
    Route::post('/bookings/special-event-reallocation-preview', [BookingController::class, 'previewSpecialEventReallocation'])
        ->middleware('admin');
    Route::post('/bookings', [BookingController::class, 'store']);

    // Availability suggestions endpoint
    Route::get('/bookings/availability', [BookingController::class, 'availability']);

    Route::patch('/bookings/{booking}/status', [BookingController::class, 'updateStatus'])
        ->middleware('admin');

    Route::get('/bookings/{booking}/removal-request', [BookingRemovalRequestController::class, 'showForBooking']);
    Route::post('/bookings/{booking}/removal-request', [BookingRemovalRequestController::class, 'store']);
    Route::get('/booking-removal-requests', [BookingRemovalRequestController::class, 'index'])
        ->middleware('admin');
    Route::post('/booking-removal-requests/{removalRequest}/approve', [BookingRemovalRequestController::class, 'approve'])
        ->middleware('admin');
    Route::post('/booking-removal-requests/{removalRequest}/reject', [BookingRemovalRequestController::class, 'reject'])
        ->middleware('admin');

    Route::delete('/bookings/{id}', [BookingController::class, 'destroy']);

    // Asset / Media Uploads
    Route::post('/uploads', [UploadController::class, 'upload'])
        ->middleware('admin');
    Route::delete('/uploads', [UploadController::class, 'delete'])
        ->middleware('admin');

    // Notifications
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markAsRead']);
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllAsRead']);
    Route::delete('/notifications/{notification}', [NotificationController::class, 'destroy']);
    Route::get('/uploads/{path}', [UploadController::class, 'getFile'])
        ->where('path', '.*');

    // Barangay management
    Route::post('/barangays', [AuthController::class, 'createBarangay'])
        ->middleware('admin');

    // Registration Requests (user approval workflow)
    // Barangay admins can access their own barangay's requests; super-admins see all
    Route::get('/registration-requests', [RegistrationController::class, 'index'])
        ->middleware('admin');
    Route::get('/registration-requests/processed', [RegistrationController::class, 'processed'])
        ->middleware('admin');
    Route::get('/registration-requests/{requestId}', [RegistrationController::class, 'show'])
        ->middleware('admin');
    Route::post('/registration-requests/{requestId}/approve', [RegistrationController::class, 'approve'])
        ->middleware('admin');
    Route::post('/registration-requests/{requestId}/reject', [RegistrationController::class, 'reject'])
        ->middleware('admin');

    // Admin: list all users
    Route::get('/users', [AuthController::class, 'listUsers']);
    Route::get('/users/trashed', [AuthController::class, 'trashedUsers'])
        ->middleware('admin');
    Route::delete('/users/{userId}', [AuthController::class, 'deleteUser'])
        ->middleware('admin');
    Route::post('/users/{userId}/restore', [AuthController::class, 'restoreUser'])
        ->middleware('admin');
    Route::delete('/users/{userId}/force', [AuthController::class, 'forceDeleteUser'])
        ->middleware('admin');
    Route::put('/users/{userId}/role', [AuthController::class, 'promoteUser']);

    // Admin-only: secure test email endpoint (rate-limited)
    Route::post('/admin/test-email', [AuthController::class, 'sendTestEmail'])
        ->middleware(['admin', 'throttle:3,1']);
});
