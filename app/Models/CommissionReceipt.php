<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CommissionReceipt extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'is_paid' => 'boolean',
        'paid_at' => 'datetime',
    ];

    /**
     * Get the user who owns this receipt
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the commission this receipt belongs to
     */
    public function commission()
    {
        return $this->belongsTo(Commission::class);
    }

    /**
     * Get the encrypted document
     */
    public function document()
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    /**
     * Get the user who marked this as paid
     */
    public function paidBy()
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    /**
     * Check if this receipt is paid
     */
    public function isPaid(): bool
    {
        return $this->is_paid === true;
    }

    /**
     * Mark this receipt as paid
     */
    public function markAsPaid($userId): void
    {
        $this->update([
            'is_paid' => true,
            'paid_at' => now(),
            'paid_by' => $userId,
        ]);
    }

    /**
     * Mark this receipt as unpaid
     */
    public function markAsUnpaid(): void
    {
        $this->update([
            'is_paid' => false,
            'paid_at' => null,
            'paid_by' => null,
        ]);
    }
}
