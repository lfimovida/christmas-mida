<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ProposalRgpdConsent extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'sent_at' => 'datetime',
        'signed_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $consent) {
            if (empty($consent->token)) {
                $consent->token = self::generateUniqueToken();
            }
        });
    }

    public static function generateUniqueToken(): string
    {
        do {
            $token = Str::random(64);
        } while (self::where('token', $token)->exists());

        return $token;
    }

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    public function accountHolder()
    {
        return $this->belongsTo(AccountHolder::class);
    }

    public function consultant()
    {
        return $this->belongsTo(User::class, 'consultant_id');
    }

    public function scopeExpiredUnsigned($query, int $days = 7)
    {
        return $query
            ->whereNull('signed_at')
            ->whereNull('rejected_at')
            ->whereNotNull('sent_at')
            ->where('sent_at', '<', now()->subDays($days));
    }

    public function isPending(): bool
    {
        return $this->signed_at === null && $this->rejected_at === null;
    }

    public function isSigned(): bool
    {
        return $this->signed_at !== null;
    }

    public function isRejected(): bool
    {
        return $this->rejected_at !== null;
    }
}
