<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * "This bank already replied" on a specific process (LF-118). One row per
 * (proposal, bank). A bank with a row here stops receiving the daily
 * reminders; when every contacted bank has one, the communication channel
 * closes automatically (banks_responded_at on the proposal).
 */
class ProposalBankResponse extends Model
{
    protected $guarded = [];

    protected $casts = [
        'responded_at' => 'datetime',
    ];

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }
}
