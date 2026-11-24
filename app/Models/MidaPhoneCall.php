<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * LF-101089 — uma chamada telefónica de um número que não é de um colaborador
 * (ver a migração 2026_11_19_100000). `match`: none | ambiguous | one.
 * `messages`: a conversa da chamada, [{role, content}], cifrada.
 */
class MidaPhoneCall extends Model
{
    public const MATCH_NONE = 'none';

    public const MATCH_AMBIGUOUS = 'ambiguous';

    public const MATCH_ONE = 'one';

    protected $guarded = [];

    protected $casts = [
        'verified_at' => 'datetime',
        'ended_at' => 'datetime',
        'callback_requested_at' => 'datetime',
        'messages' => 'encrypted:array',
        'verify_failures' => 'integer',
        'turns' => 'integer',
    ];

    public static function callerHash(string $e164): string
    {
        return hash_hmac('sha256', 'mida-phone|'.$e164, (string) config('app.key'));
    }

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class);
    }

    public function holder(): BelongsTo
    {
        return $this->belongsTo(AccountHolder::class, 'account_holder_id');
    }

    public function actingUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acting_user_id');
    }

    public function verified(): bool
    {
        return $this->verified_at !== null && $this->proposal_id !== null && $this->account_holder_id !== null;
    }
}
