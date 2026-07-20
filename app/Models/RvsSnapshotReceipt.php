<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A receipt as Real Vida currently reports it. Read-only mirror for the
 * dashboard — never an input to commissions. See the table migration for why
 * this lives apart from PolicyPayment.
 */
class RvsSnapshotReceipt extends Model
{
    protected $guarded = [];

    protected $casts = [
        'emission_date'     => 'date',
        'period_from'       => 'date',
        'period_to'         => 'date',
        'due_date'          => 'date',
        'collection_date'   => 'date',
        'cancellation_date' => 'date',
    ];

    public function policy()
    {
        return $this->belongsTo(Policy::class);
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }
}
