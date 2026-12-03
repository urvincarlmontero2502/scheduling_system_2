<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PriorityCategory extends Model
{
    protected $fillable = [
        'safety_score',
        'mandated_score',
        'time_sensitivity_score',
        'people_affected_score',
    ];

    protected $appends = ['weight'];

    protected function casts(): array
    {
        return [
            'tier' => 'integer',
            'safety_score' => 'integer',
            'mandated_score' => 'integer',
            'time_sensitivity_score' => 'integer',
            'people_affected_score' => 'integer',
            'allows_document' => 'boolean',
            'requires_document' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function getWeightAttribute(): int
    {
        return $this->safety_score
            + $this->mandated_score
            + $this->time_sensitivity_score
            + $this->people_affected_score;
    }

    public function bookings()
    {
        return $this->hasMany(BookingRequest::class, 'priority_category_id');
    }
}
