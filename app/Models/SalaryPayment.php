<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SalaryPayment extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'amount' => 'decimal:4',
        'is_paid' => 'boolean',
        'paid_at' => 'datetime',
        'month' => 'integer',
        'year' => 'integer',
    ];

    protected $appends = ['has_receipt'];

    /**
     * Get the user (Interno) receiving this payment
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the receipt document
     */
    public function receiptDocument()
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
     * Get the user who created this record
     */
    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Scope a query to only include paid salaries
     */
    public function scopePaid($query)
    {
        return $query->where('is_paid', true);
    }

    /**
     * Scope a query to only include unpaid salaries
     */
    public function scopeUnpaid($query)
    {
        return $query->where('is_paid', false);
    }

    /**
     * Scope a query to filter by month and year
     */
    public function scopeForMonth($query, $month, $year)
    {
        return $query->where('month', $month)->where('year', $year);
    }

    /**
     * Scope a query to filter by user
     */
    public function scopeForUser($query, $userId)
    {
        return $query->where('user_id', $userId);
    }

    /**
     * Scope a query to filter by date range
     */
    public function scopeDateRange($query, $startDate, $endDate)
    {
        return $query->where(function ($q) use ($startDate, $endDate) {
            $q->where(function ($subQ) use ($startDate, $endDate) {
                // Check if the month/year falls within the date range
                $subQ->whereRaw("STR_TO_DATE(CONCAT(year, '-', month, '-01'), '%Y-%m-%d') >= ?", [$startDate])
                     ->whereRaw("STR_TO_DATE(CONCAT(year, '-', month, '-01'), '%Y-%m-%d') <= ?", [$endDate]);
            });
        });
    }

    /**
     * Check if this salary payment has a receipt
     */
    public function hasReceipt(): bool
    {
        return $this->document_id !== null;
    }

    /**
     * Get the has_receipt attribute (for JSON serialization)
     */
    public function getHasReceiptAttribute(): bool
    {
        return $this->hasReceipt();
    }

    /**
     * Check if this salary payment is paid
     */
    public function isPaid(): bool
    {
        return $this->is_paid === true;
    }

    /**
     * Mark this salary payment as paid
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
     * Mark this salary payment as unpaid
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
