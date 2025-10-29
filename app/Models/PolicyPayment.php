<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PolicyPayment extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'emission_date' => 'date',
        'period_from' => 'date',
        'period_to' => 'date',
        'due_date' => 'date',
        'payment_date' => 'date',
        'import_date' => 'datetime',
    ];

    public function policy()
    {
        return $this->belongsTo(Policy::class);
    }

    public function isPaid(): bool
    {
        return $this->payment_status === 'paid';
    }

    public function isOverdue(): bool
    {
        return $this->payment_status === 'overdue';
    }

    public function isInCollection(): bool
    {
        return $this->payment_status === 'in_collection';
    }

    public function isCancelled(): bool
    {
        return $this->payment_status === 'cancelled';
    }

    public function isPendingCancellation(): bool
    {
        return $this->payment_status === 'pending_cancellation';
    }

    /**
     * Get the commission amount if this payment qualifies for commission
     */
    public function getCommissionAmount(): float
    {
        // Only paid receipts generate commission
        if ($this->payment_status !== 'paid') {
            return 0;
        }

        return floatval($this->commission_amount ?? 0);
    }

    /**
     * Get the premium commercial amount if paid
     */
    public function getPremiumCommercial(): float
    {
        if ($this->payment_status !== 'paid') {
            return 0;
        }

        return floatval($this->premium_commercial ?? 0);
    }
}

