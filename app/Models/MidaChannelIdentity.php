<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** LF-1843 — uma conta externa (Discord, WhatsApp, Telegram) ligada a um utilizador. */
class MidaChannelIdentity extends Model
{
    public const CHANNELS = ['discord', 'whatsapp', 'telegram'];

    protected $guarded = [];

    protected $casts = ['verified_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The user behind this external account, or null (unknown, unverified or revoked). */
    public static function userFor(string $channel, string $externalId): ?User
    {
        $identity = static::where('channel', $channel)->where('external_id', $externalId)
            ->whereNotNull('verified_at')->whereNull('revoked_at')->first();

        return $identity?->user;
    }
}
