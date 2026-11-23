<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * LF-1773 — one automatic email to an insurance client: sent, held back
 * because the client did not authorise email, or failed in transport.
 */
class InsuranceClientEmailLog extends Model
{
    public const STATUS_SENT = 'sent';
    public const STATUS_BLOCKED = 'blocked';
    public const STATUS_FAILED = 'failed';

    public const REASON_NO_EMAIL_CONSENT = 'no_email_consent';

    protected $guarded = [];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    public function policy(): BelongsTo
    {
        return $this->belongsTo(Policy::class);
    }

    public function policyholder(): BelongsTo
    {
        return $this->belongsTo(Policyholder::class);
    }
}
