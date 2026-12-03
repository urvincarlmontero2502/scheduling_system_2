<?php

namespace App\Models;

use Database\Factories\ResourceBlockedPeriodFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ResourceBlockedPeriod extends Model
{
    /** @use HasFactory<ResourceBlockedPeriodFactory> */
    use HasFactory;

    protected $fillable = [
        'resource_id',
        'start_date',
        'end_date',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }

    public function resource()
    {
        return $this->belongsTo(Resource::class, 'resource_id', 'resource_id');
    }
}
