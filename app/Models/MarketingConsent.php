<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A marketing-communications opt-in (or explicit decline) captured on one of the
 * public forms. Separate from ProposalRgpdConsent, which is the data-processing
 * notice signed per funding proposal — this one is only about being emailed
 * commercial offers.
 */
class MarketingConsent extends Model
{
    use HasFactory;

    /**
     * The exact wording shown next to the checkbox. Stored with every record so
     * an old consent can still be evidenced after the copy changes.
     */
    public const CONSENT_TEXT = 'Dou o meu consentimento para receber comunicações de marketing e ofertas comerciais através do email fornecido.';

    public const SOURCE_CONTACT = 'contact_form';
    public const SOURCE_RECRUITMENT = 'recruitment';
    public const SOURCE_FINANCING = 'financing';
    public const SOURCE_SIMULATOR = 'simulator';

    protected $fillable = [
        'email',
        'name',
        'source',
        'consented',
        'consented_at',
        'consent_text',
        'ip_address',
        'user_agent',
        'consentable_type',
        'consentable_id',
    ];

    protected $casts = [
        'consented' => 'boolean',
        'consented_at' => 'datetime',
    ];

    public function consentable()
    {
        return $this->morphTo();
    }

    /**
     * Record the answer given on a public form.
     *
     * Never let this break the submission it travelled with: a lead that
     * arrives without its consent row is recoverable, a lead that never
     * arrives is not. Failures are logged and swallowed.
     */
    public static function record(
        string $source,
        ?string $email,
        bool $consented,
        ?Model $consentable = null,
        ?string $name = null
    ): ?self {
        $email = $email ? Str::lower(trim($email)) : null;

        if ($email === null || $email === '') {
            return null;
        }

        $request = request();

        try {
            return static::create([
                'email' => $email,
                'name' => $name,
                'source' => $source,
                'consented' => $consented,
                'consented_at' => $consented ? now() : null,
                'consent_text' => self::CONSENT_TEXT,
                'ip_address' => $request?->ip(),
                'user_agent' => Str::limit((string) $request?->userAgent(), 500, ''),
                'consentable_type' => $consentable?->getMorphClass(),
                'consentable_id' => $consentable?->getKey(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to record marketing consent: ' . $e->getMessage(), [
                'source' => $source,
                'consented' => $consented,
            ]);

            return null;
        }
    }

    /**
     * The most recent answer given for an email address, or null if never asked.
     */
    public static function latestFor(string $email): ?self
    {
        return static::where('email', Str::lower(trim($email)))
            ->latest('id')
            ->first();
    }
}
