<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * "This bank already replied" on a specific process (LF-118). One row per
 * (proposal, bank). A bank with a row here stops receiving the daily
 * reminders, and nothing else follows from it: closing the cadence for the
 * whole process is the explicit "Todos os bancos responderam" button
 * (banks_responded_at on the proposal). It used to happen by itself once every
 * contacted bank had a row, which is how ticking two banks announced that all
 * six had answered — see LF-358.
 */
class ProposalBankResponse extends Model
{
    protected $guarded = [];

    protected $casts = [
        'responded_at' => 'datetime',
        // "A GC retirou este banco da seleção" (LF-355) — silences the cadence
        // without claiming the bank replied.
        'reminders_muted_at' => 'datetime',
    ];

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }
}
