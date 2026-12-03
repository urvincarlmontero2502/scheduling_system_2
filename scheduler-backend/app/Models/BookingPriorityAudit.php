<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookingPriorityAudit extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'booking_id',
        'user_id',
        'priority_category_id',
        'actor_user_id',
        'document_status',
        'decision',
        'details',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function booking()
    {
        return $this->belongsTo(BookingRequest::class, 'booking_id', 'booking_id');
    }

    public function category()
    {
        return $this->belongsTo(PriorityCategory::class, 'priority_category_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_user_id', 'user_id');
    }
}
