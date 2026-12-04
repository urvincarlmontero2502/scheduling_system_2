<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PriorityCategory extends Model
{
    public const EMERGENCY_RESPONSE_SLUGS = [
        'emergency-response',
        'emergency-response-transport',
    ];

    protected $fillable = [
        'tier',
    ];

    protected function casts(): array
    {
        return [
            'tier' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function isEmergencyResponse(): bool
    {
        return in_array($this->slug, self::EMERGENCY_RESPONSE_SLUGS, true);
    }

    public function bookings()
    {
        return $this->hasMany(BookingRequest::class, 'priority_category_id');
    }
}
