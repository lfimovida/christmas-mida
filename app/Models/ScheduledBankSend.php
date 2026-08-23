<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ScheduledBankSend extends Model
{
    protected $fillable = [
        'proposal_id',
        'note',
        'subject',
        'recipients',
        'document_ids',
        'attachments',
        'scheduled_at',
        'status',
        'sent_at',
        'error',
        'created_by',
    ];

    protected $casts = [
        'recipients' => 'array',
        'document_ids' => 'array',
        'attachments' => 'array',
        'scheduled_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }
}
