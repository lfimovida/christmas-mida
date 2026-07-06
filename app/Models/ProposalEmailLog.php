<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Ledger of every email sent in the context of a credit process (proposal).
 * Rows are written automatically by the NotificationSent listener registered
 * in AppServiceProvider, so any BaseNotification tied to a Proposal is
 * registered here — client-facing and internal alike. The detail page renders
 * this as the "Emails enviados" section.
 */
class ProposalEmailLog extends Model
{
    protected $guarded = [];

    protected $casts = [
        'context' => 'array',
        'sent_at' => 'datetime',
    ];

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }
}
