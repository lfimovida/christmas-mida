<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReminderLog extends Model
{
    protected $guarded = [];

    protected $casts = [
        'occurrence_date' => 'date',
        'offset_days' => 'integer',
        'sent_at' => 'datetime',
    ];

    public const TYPE_CLIENT_BIRTHDAY = 'client_birthday';

    public function recipient()
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }
}
