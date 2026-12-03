<?php

namespace App\Http\Controllers;

use App\Models\Resource;
use App\Models\ResourceBlockedPeriod;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ResourceController extends Controller
{
    /**
     * Format a Resource model into a consistent response shape
     * that matches the index() output (with both `id` and `resource_id`).
     */
    protected function formatResource($resource)
    {
        $imagePaths = $resource->images ?: ($resource->image ? [$resource->image] : []);
        $imageUrls = array_map(
            fn ($path) => Storage::disk('assets')->url($path),
            $imagePaths
        );

        return [
            'id' => $resource->resource_id,
            'resource_id' => $resource->resource_id,
            'name' => $resource->name,
            'type' => $resource->type,
            'resource_type' => $resource->resource_type,
            'operating_hours' => $resource->operating_hours,
            'blocked_periods' => $this->blockedPeriodsForResource($resource),
            'image' => $imageUrls[0] ?? null,
            'image_url' => $imageUrls[0] ?? null,
            'images' => $imageUrls,
            'available' => $resource->status === 'available',
            'status' => $resource->status,
            'is_maintenance' => $resource->status === 'maintenance',
            'description' => $resource->description ?? null,
            'buffer_minutes' => $resource->buffer_minutes ?? 30,
            'price_per_day' => $resource->price_per_day === null
                ? null
                : (float) $resource->price_per_day,
            'price_per_hour' => $resource->price_per_hour === null
                ? null
                : (float) $resource->price_per_hour,
            'inclusions' => $resource->inclusions ?? null,
            'capacity' => $resource->type === 'facility' && $resource->facilityDetails
                ? $resource->facilityDetails->capacity.' pax'
                : null,
            'unit_name' => $resource->type === 'vehicle' && $resource->vehicleDetails
                ? ($resource->vehicleDetails->unit_name ?? null)
                : null,
        ];
    }

    public function index(Request $request)
    {
        try {
            // Select only necessary columns to minimize payload:
            // resource_id, name, type, status, image, description, buffer_minutes,
            // price_per_day, price_per_hour, inclusions
            // Use explicit table prefix on resource_id to avoid ambiguity when
            // joining facility_details and vehicle_details (both have resource_id)
            $columns = [
                'resources.resource_id',
                'resources.name',
                'resources.type',
                'resources.status',
                'resources.image',
                'resources.images',
                'resources.buffer_minutes',
            ];

            if (Schema::hasColumn('resources', 'resource_type')) {
                $columns[] = 'resources.resource_type';
            }
            if (Schema::hasColumn('resources', 'operating_hours')) {
                $columns[] = 'resources.operating_hours';
            }
            if (Schema::hasColumn('resources', 'price_per_day')) {
                $columns[] = 'resources.price_per_day';
            }
            if (Schema::hasColumn('resources', 'price_per_hour')) {
                $columns[] = 'resources.price_per_hour';
            }
            if (Schema::hasColumn('resources', 'inclusions')) {
                $columns[] = 'resources.inclusions';
            }

            // Check if description column exists before selecting it
            if (Schema::hasColumn('resources', 'description')) {
                $columns[] = 'resources.description';
            }

            $query = Resource::query()->select($columns);
            if (Schema::hasTable('resource_blocked_periods')) {
                $query->with('blockedPeriods');
            }

            if ($request->has('type')) {
                $query->where('resources.type', $request->query('type'));
            }

            $isFacility = $request->query('type') === 'facility';
            $isVehicle = $request->query('type') === 'vehicle';

            // Only join detail tables if they exist
            if (! $request->has('type') || $isFacility) {
                if (Schema::hasTable('facility_details')) {
                    $query->leftJoin('facility_details', 'facility_details.resource_id', '=', 'resources.resource_id')
                        ->addSelect('facility_details.capacity as facility_capacity');
                }
            }
            if (! $request->has('type') || $isVehicle) {
                if (Schema::hasTable('vehicle_details')) {
                    $query->leftJoin('vehicle_details', 'vehicle_details.resource_id', '=', 'resources.resource_id')
                        ->addSelect('vehicle_details.unit_name as vehicle_unit_name');
                }
            }

            $resources = $query->get()->map(function ($r) {
                $imagePaths = $r->images ?: ($r->image ? [$r->image] : []);
                $imageUrls = array_map(
                    fn ($path) => Storage::disk('assets')->url($path),
                    $imagePaths
                );

                return [
                    'id' => $r->resource_id,
                    'resource_id' => $r->resource_id,
                    'name' => $r->name,
                    'type' => $r->type,
                    'resource_type' => $r->resource_type,
                    'operating_hours' => $r->operating_hours,
                    'blocked_periods' => $this->blockedPeriodsForResource($r),
                    'image' => $imageUrls[0] ?? null,
                    'image_url' => $imageUrls[0] ?? null,
                    'images' => $imageUrls,
                    'available' => $r->status === 'available',
                    'status' => $r->status,
                    'is_maintenance' => $r->status === 'maintenance',
                    'description' => $r->description ?? null,
                    'buffer_minutes' => $r->buffer_minutes ?? 30,
                    'price_per_day' => $r->price_per_day === null
                        ? null
                        : (float) $r->price_per_day,
                    'price_per_hour' => $r->price_per_hour === null
                        ? null
                        : (float) $r->price_per_hour,
                    'inclusions' => $r->inclusions ?? null,
                    'capacity' => $r->type === 'facility' && $r->facility_capacity
                        ? $r->facility_capacity.' pax'
                        : null,
                    'unit_name' => $r->type === 'vehicle' ? ($r->vehicle_unit_name ?? null) : null,
                ];
            });

            return response()->json($resources);
        } catch (\Throwable $e) {
            // Return detailed error in dev mode; user-friendly message otherwise
            $message = config('app.debug')
                ? $e->getMessage().' | File: '.$e->getFile().':'.$e->getLine()
                : 'Failed to fetch resources';

            return response()->json(['error' => $message], 500);
        }
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:facility,vehicle'],
            'resource_type' => ['nullable', 'string', 'max:100'],
            'operating_hours' => ['nullable', 'array'],
            'operating_hours.*' => ['nullable', 'array'],
            'operating_hours.*.open' => ['nullable', 'date_format:H:i'],
            'operating_hours.*.close' => ['nullable', 'date_format:H:i'],
            'operating_hours.*.closed' => ['nullable', 'boolean'],
            'description' => ['nullable', 'string'],
            'buffer_minutes' => ['required', 'integer', 'min:0'],
            'price_per_day' => ['nullable', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'price_per_hour' => ['nullable', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'inclusions' => ['nullable', 'string'],
            'capacity' => ['nullable', 'integer'], // Specific to facilities
            'unit_name' => ['nullable', 'string'], // Specific to vehicles
            'image' => ['nullable', 'image', 'max:10240'], // Optional image upload validation
            'images' => ['sometimes', 'array', 'max:3'],
            'images.*' => ['image', 'max:10240'],
        ]);
        $operatingHours = $this->normalizeOperatingHours($validated['operating_hours'] ?? null);

        // Create the parent resource record first so we have the resource_id
        $resource = Resource::create([
            'name' => $validated['name'],
            'type' => $validated['type'],
            'resource_type' => ($validated['resource_type'] ?? null) ?: Str::slug($validated['name']),
            'operating_hours' => $operatingHours,
            'description' => $validated['description'] ?? null,
            'buffer_minutes' => $validated['buffer_minutes'] ?? 30,
            'price_per_day' => $validated['type'] === 'facility'
                ? ($validated['price_per_day'] ?? null)
                : null,
            'price_per_hour' => $validated['type'] === 'vehicle'
                ? ($validated['price_per_hour'] ?? null)
                : null,
            'inclusions' => $validated['inclusions'] ?? null,
            'image' => null,
            'images' => null,
            'status' => 'available',
        ]);

        $imagePaths = $this->storeResourceImages($request, $validated['type'], $resource->resource_id);
        $resource->update([
            'image' => $imagePaths[0] ?? null,
            'images' => $imagePaths,
        ]);

        // Create the corresponding details row based on resource type
        if ($validated['type'] === 'facility') {
            $resource->facilityDetails()->create([
                'capacity' => $validated['capacity'] ?? null,
            ]);
        } else {
            $resource->vehicleDetails()->create([
                'unit_name' => $validated['unit_name'] ?? null,
            ]);
        }

        $resource->load(['facilityDetails', 'vehicleDetails']);
        app(ActivityLogger::class)->record(
            $request->user(),
            'resource.created',
            sprintf('Added %s resource "%s".', $validated['type'], $resource->name),
            'resource',
            $resource->resource_id,
            ['resource_name' => $resource->name, 'resource_type' => $resource->type]
        );

        return response()->json([
            'resource' => $this->formatResource($resource),
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $resource = Resource::findOrFail($id);
        $previousName = $resource->name;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:facility,vehicle'],
            'resource_type' => ['nullable', 'string', 'max:100'],
            'operating_hours' => ['nullable', 'array'],
            'operating_hours.*' => ['nullable', 'array'],
            'operating_hours.*.open' => ['nullable', 'date_format:H:i'],
            'operating_hours.*.close' => ['nullable', 'date_format:H:i'],
            'operating_hours.*.closed' => ['nullable', 'boolean'],
            'description' => ['nullable', 'string'],
            'buffer_minutes' => ['required', 'integer', 'min:0'],
            'price_per_day' => ['nullable', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'price_per_hour' => ['nullable', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'inclusions' => ['nullable', 'string'],
            'capacity' => ['nullable', 'string'],
            'unit_name' => ['nullable', 'string'],
            'status' => ['nullable', 'in:available,unavailable,maintenance'],
            'image' => ['nullable', 'image', 'max:10240'], // Optional image upload on update
            'images' => ['sometimes', 'array', 'max:3'],
            'images.*' => ['image', 'max:10240'],
        ]);
        $operatingHours = array_key_exists('operating_hours', $validated)
            ? $this->normalizeOperatingHours($validated['operating_hours'])
            : null;

        $imagePath = $resource->image;
        $imagePaths = is_array($resource->images) ? $resource->images : ($resource->image ? [$resource->image] : []);
        if ($request->hasFile('images') || $request->hasFile('image')) {
            try {
                $newImagePaths = $this->storeResourceImages($request, $validated['type'], $resource->resource_id);
                if (! empty($imagePaths)) {
                    Storage::disk('assets')->delete(array_unique($imagePaths));
                }
                $imagePaths = $newImagePaths;
                $imagePath = $imagePaths[0] ?? null;
            } catch (\Throwable $e) {
                \Log::error('Resource image upload failed: '.$e->getMessage());

                return response()->json([
                    'message' => 'Could not save the image to storage. Please try again.',
                    'code' => 'storage_error',
                ], 502);
            }
        }

        $updateData = [
            'name' => $validated['name'],
            'type' => $validated['type'],
            'description' => $validated['description'] ?? null,
            'image' => $imagePath,
            'images' => $imagePaths,
        ];

        if (array_key_exists('resource_type', $validated)) {
            $updateData['resource_type'] = $validated['resource_type'] ?: Str::slug($validated['name']);
        }
        if (array_key_exists('operating_hours', $validated)) {
            $updateData['operating_hours'] = $operatingHours;
        }

        if ($validated['type'] === 'facility' && array_key_exists('price_per_day', $validated)) {
            $updateData['price_per_day'] = $validated['price_per_day'];
        } elseif ($validated['type'] === 'vehicle') {
            $updateData['price_per_day'] = null;
        }
        if ($validated['type'] === 'vehicle' && array_key_exists('price_per_hour', $validated)) {
            $updateData['price_per_hour'] = $validated['price_per_hour'];
        } elseif ($validated['type'] === 'facility') {
            $updateData['price_per_hour'] = null;
        }
        if (array_key_exists('inclusions', $validated)) {
            $updateData['inclusions'] = $validated['inclusions'];
        }

        $updateData['buffer_minutes'] = $validated['buffer_minutes'];

        if (isset($validated['status'])) {
            $updateData['status'] = $validated['status'];
        }

        $resource->update($updateData);

        if ($validated['type'] === 'facility') {
            $resource->facilityDetails()->updateOrCreate(
                ['resource_id' => $resource->resource_id],
                ['capacity' => $validated['capacity'] ?? null]
            );
        } else {
            $resource->vehicleDetails()->updateOrCreate(
                ['resource_id' => $resource->resource_id],
                ['unit_name' => $validated['unit_name'] ?? $validated['capacity'] ?? null]
            );
        }

        $resource->load(['facilityDetails', 'vehicleDetails']);
        app(ActivityLogger::class)->record(
            $request->user(),
            'resource.updated',
            sprintf('Updated resource "%s".', $resource->name),
            'resource',
            $resource->resource_id,
            [
                'previous_name' => $previousName,
                'resource_name' => $resource->name,
                'resource_type' => $resource->type,
                'status' => $resource->status,
            ]
        );

        return response()->json([
            'resource' => $this->formatResource($resource),
            'message' => 'Resource updated successfully.',
        ]);
    }

    public function storeBlockedPeriod(Request $request, $resourceId)
    {
        $validated = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $resource = Resource::findOrFail($resourceId);

        $period = $resource->blockedPeriods()->create($validated);

        app(ActivityLogger::class)->record(
            $request->user(),
            'resource.blocked_period_created',
            sprintf(
                'Blocked %s from %s through %s.',
                $resource->name,
                $period->start_date->toDateString(),
                $period->end_date->toDateString()
            ),
            'resource',
            $resource->resource_id
        );

        return response()->json([
            'blocked_period' => $this->formatBlockedPeriod($period),
        ], 201);
    }

    public function destroyBlockedPeriod(Request $request, $resourceId, $periodId)
    {
        $resource = Resource::findOrFail($resourceId);
        $period = $resource->blockedPeriods()->findOrFail($periodId);
        $period->delete();

        app(ActivityLogger::class)->record(
            $request->user(),
            'resource.blocked_period_removed',
            sprintf('Removed a blocked date range from %s.', $resource->name),
            'resource',
            $resource->resource_id
        );

        return response()->json(['message' => 'Blocked date range removed.']);
    }

    public function destroy(Request $request, $id)
    {
        $resource = Resource::findOrFail($id);
        $resourceName = $resource->name;
        $resourceType = $resource->type;

        // Soft delete the resource
        $resource->delete();

        app(ActivityLogger::class)->record(
            $request->user(),
            'resource.deleted',
            sprintf('Soft-deleted resource "%s".', $resourceName),
            'resource',
            $id,
            ['resource_name' => $resourceName, 'resource_type' => $resourceType]
        );

        return response()->json(['message' => 'Resource moved to trash.']);
    }

    public function trashed(Request $request)
    {
        $resources = Resource::onlyTrashed()->get()->map(function ($r) {
            return $this->formatResource($r);
        });

        return response()->json($resources);
    }

    public function restore(Request $request, $id)
    {
        $resource = Resource::onlyTrashed()->findOrFail($id);

        // Conflict check: Check if another active resource has the same name
        $conflict = Resource::where('name', $resource->name)->exists();
        if ($conflict) {
            return response()->json([
                'message' => 'Cannot restore resource because another active resource with the same name already exists.',
            ], 409);
        }

        $resource->restore();

        app(ActivityLogger::class)->record(
            $request->user(),
            'resource.restored',
            sprintf('Restored resource "%s".', $resource->name),
            'resource',
            $resource->resource_id,
            ['resource_name' => $resource->name]
        );

        return response()->json([
            'message' => 'Resource restored successfully.',
            'resource' => $this->formatResource($resource),
        ]);
    }

    public function forceDelete(Request $request, $id)
    {
        $resource = Resource::withTrashed()->findOrFail($id);
        $resourceName = $resource->name;

        // Permanently delete images
        $imagePaths = is_array($resource->images) ? $resource->images : ($resource->image ? [$resource->image] : []);
        if (! empty($imagePaths)) {
            Storage::disk('assets')->delete(array_unique($imagePaths));
        }

        // Cascading permanent delete for details
        $resource->facilityDetails()->forceDelete();
        $resource->vehicleDetails()->forceDelete();

        $resource->forceDelete();

        app(ActivityLogger::class)->record(
            $request->user(),
            'resource.permanently_deleted',
            sprintf('Permanently deleted resource "%s".', $resourceName),
            'resource',
            $id,
            ['resource_name' => $resourceName]
        );

        return response()->json(['message' => 'Resource permanently deleted.']);
    }

    private function normalizeOperatingHours(?array $operatingHours): ?array
    {
        if ($operatingHours === null) {
            return null;
        }

        $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        $normalized = [];

        foreach ($operatingHours as $day => $window) {
            if (! in_array($day, $days, true)) {
                throw ValidationException::withMessages([
                    'operating_hours' => ['Operating hours must use weekday names.'],
                ]);
            }

            if ($window === null || ($window['closed'] ?? false)) {
                $normalized[$day] = null;

                continue;
            }

            if (! isset($window['open'], $window['close']) || $window['open'] >= $window['close']) {
                throw ValidationException::withMessages([
                    "operating_hours.{$day}" => ['Set a closing time later than the opening time, or mark the day closed.'],
                ]);
            }

            $normalized[$day] = [
                'open' => $window['open'],
                'close' => $window['close'],
            ];
        }

        return $normalized;
    }

    private function blockedPeriodsForResource(Resource $resource): array
    {
        if (! Schema::hasTable('resource_blocked_periods')) {
            return [];
        }

        return $resource->blockedPeriods
            ->map(fn (ResourceBlockedPeriod $period) => $this->formatBlockedPeriod($period))
            ->values()
            ->all();
    }

    private function formatBlockedPeriod(ResourceBlockedPeriod $period): array
    {
        return [
            'id' => $period->id,
            'resource_id' => $period->resource_id,
            'start_date' => $period->start_date->toDateString(),
            'end_date' => $period->end_date->toDateString(),
            'reason' => $period->reason,
        ];
    }

    private function storeResourceImages(Request $request, string $type, ?int $resourceId = null): array
    {
        $files = $request->file('images', []);
        if (! is_array($files)) {
            $files = [$files];
        }
        if (empty($files) && $request->hasFile('image')) {
            $files = [$request->file('image')];
        }

        $folder = $type === 'facility' ? 'facilities' : 'vehicles';
        $prefix = $resourceId ? "{$folder}/{$resourceId}" : $folder;

        return array_map(function ($file) use ($prefix) {
            $filename = Str::uuid().'.'.$file->getClientOriginalExtension();

            return $file->storeAs($prefix, $filename, 'assets');
        }, $files);
    }

    public function setMaintenance(Request $request, $id)
    {
        $resource = Resource::findOrFail($id);

        $resource->update(['status' => 'maintenance']);

        app(ActivityLogger::class)->record(
            $request->user(),
            'resource.maintenance_enabled',
            sprintf('Marked resource "%s" as under maintenance.', $resource->name),
            'resource',
            $resource->resource_id,
            ['resource_name' => $resource->name]
        );

        return response()->json([
            'message' => "{$resource->name} is now marked for maintenance.",
            'resource' => $this->formatResource($resource),
        ]);
    }

    public function setAvailable(Request $request, $id)
    {
        $resource = Resource::findOrFail($id);

        $resource->update(['status' => 'available']);

        app(ActivityLogger::class)->record(
            $request->user(),
            'resource.maintenance_disabled',
            sprintf('Marked resource "%s" as available.', $resource->name),
            'resource',
            $resource->resource_id,
            ['resource_name' => $resource->name]
        );

        return response()->json([
            'message' => "{$resource->name} is now available.",
            'resource' => $this->formatResource($resource),
        ]);
    }
}
