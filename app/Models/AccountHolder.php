<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AccountHolder extends Model
{
    use HasFactory;

    protected $casts = [
        // RGPD opt-in for the WhatsApp channel (LF-152). Off by default; the
        // WhatsAppService refuses to message a holder unless this is true.
        // The _at/_by pair is the evidence for it — see the migration.
        'whatsapp_opt_in' => 'boolean',
        'whatsapp_opt_in_at' => 'datetime',
        'added_at' => 'datetime',
    ];

    public function fundingProposal()
    {
        return $this->belongsTo(FundingProposal::class);
    }

    /**
     * Staff member who added this titular to a process already running. NULL
     * for every titular registered when the process was created — see the
     * add_added_tracking_to_account_holders migration.
     */
    public function addedBy()
    {
        return $this->belongsTo(User::class, 'added_by_user_id');
    }

    /**
     * Whether this titular joined a process that was already under way instead
     * of being registered with it. Drives the "adicionado em …" note on the
     * detail page, so the 2nd titular's RGPD/documents dates don't read as if
     * they belonged to the same moment as the 1st's.
     */
    public function wasAddedMidProcess(): bool
    {
        return $this->added_at !== null;
    }
}
