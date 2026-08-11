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
        'whatsapp_opt_in' => 'boolean',
    ];

    public function fundingProposal()
    {
        return $this->belongsTo(FundingProposal::class);
    }
}
