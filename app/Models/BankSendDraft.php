<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BankSendDraft extends Model
{
    protected $fillable = [
        'proposal_id',
        'note',
        'recipients',
        'document_ids',
        'scheduled_at',
        'updated_by',
    ];

    protected $casts = [
        'recipients' => 'array',
        'document_ids' => 'array',
        'scheduled_at' => 'datetime',
    ];

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }
}
