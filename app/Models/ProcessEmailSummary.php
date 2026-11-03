<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** O resumo por IA dos emails de um processo num dia (LF-100393). */
class ProcessEmailSummary extends Model
{
    protected $guarded = [];

    public const STATUS_PENDING = 'pending';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    /** LF-1550 — a pending day summary nobody renewed for this long is dead. */
    public const LEASE_MINUTES = 10;

    protected $casts = [
        'day' => 'date',
        'coverage' => 'array',
    ];

    /** LF-1550 — still being generated (after the response), within the lease. */
    public function inProgress(): bool
    {
        return $this->status === self::STATUS_PENDING && $this->updated_at?->gte(now()->subMinutes(self::LEASE_MINUTES));
    }
}
