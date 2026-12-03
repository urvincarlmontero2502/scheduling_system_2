<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserPriorityReviewFlag extends Model
{
    protected $fillable = [
        'user_id',
        'failure_count',
        'window_started_at',
        'flagged_at',
        'cleared_by',
        'cleared_at',
        'clear_reason',
    ];

    protected function casts(): array
    {
        return [
            'failure_count' => 'integer',
            'window_started_at' => 'datetime',
            'flagged_at' => 'datetime',
            'cleared_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    public function clearedBy()
    {
        return $this->belongsTo(User::class, 'cleared_by', 'user_id');
    }
}
