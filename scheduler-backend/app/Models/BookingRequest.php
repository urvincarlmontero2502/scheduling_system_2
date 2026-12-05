<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class BookingRequest extends Model
{
    use SoftDeletes;

    protected $table = 'booking_request';

    protected $primaryKey = 'booking_id';

    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'resource_id',
        'full_name', // <-- Add this here so it saves properly!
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
        'is_special_event',
        'special_event_template_id',
        'attendees',
        'priority',
        'priority_category_id',
        'activity_title',
        'priority_tier',
        'priority_decision',
        'decision_at',
        'cancellation_reason',
        'resolution_suggestions',
        'priority_event_batch_id',
        'reference_id',
    ];

    protected $hidden = [
        'priority_score',
        'priority_tier',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'is_special_event' => 'boolean',
            'reminder_sent_at' => 'datetime',
            'reminder_sms_sent_at' => 'datetime',
            'deleted_at' => 'datetime',
            'price_per_day' => 'decimal:2',
            'price_per_hour' => 'decimal:2',
            'priority_tier' => 'integer',
            'decision_at' => 'datetime',
            'resolution_suggestions' => 'array',
        ];
    }

    /**
     * Scope a query to exclude special events (annual festivals, alumni reunions, etc.).
     */
    public function scopeNotSpecialEvent($query)
    {
        $query->where('is_special_event', false);
    }

    /**
     * Scope a query to include only special events.
     */
    public function scopeSpecialEvent($query)
    {
        $query->where('is_special_event', true);
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    public function resource()
    {
        return $this->belongsTo(Resource::class, 'resource_id', 'resource_id')->withTrashed();
    }

    public function vehicles()
    {
        return $this->belongsToMany(
            Resource::class,
            'booking_vehicles',
            'booking_id',
            'resource_id',
            'booking_id',
            'resource_id'
        )
            ->withPivot('price_per_hour')
            ->withTrashed();
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(
            Resource::class,
            'booking_facilities',
            'booking_id',
            'resource_id',
            'booking_id',
            'resource_id'
        )
            ->withPivot('price_per_day')
            ->withTrashed();
    }

    public function requestedResources(): Collection
    {
        $resources = strtolower((string) $this->resource?->type) === 'vehicle'
            ? $this->vehicles
            : $this->facilities;

        if ($resources->isNotEmpty()) {
            return $resources
                ->sortBy(fn (Resource $resource) => (int) $resource->resource_id === (int) $this->resource_id ? 0 : 1)
                ->values();
        }

        return $this->resource
            ? new Collection([$this->resource])
            : new Collection;
    }

    /**
     * @return array<int>
     */
    public function requestedResourceIds(): array
    {
        return $this->requestedResources()
            ->pluck('resource_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function approvals()
    {
        return $this->hasMany(Approval::class, 'booking_id', 'booking_id');
    }

    public function priorityCategory()
    {
        return $this->belongsTo(PriorityCategory::class, 'priority_category_id');
    }

    public function priorityAudits()
    {
        return $this->hasMany(BookingPriorityAudit::class, 'booking_id', 'booking_id');
    }

    public function notifications()
    {
        return $this->hasMany(Notification::class, 'booking_id', 'booking_id');
    }
}
