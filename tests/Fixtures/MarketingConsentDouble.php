<?php

namespace Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * LF-264 (H-D) — um duplo de `App\Models\MarketingConsent` com a forma que o
 * #209 (`claude/pkg-ff-site-consent`) lhe dá, para se poder provar HOJE que o
 * simulador escreve consentimentos que continuarão a valer DEPOIS de o #209
 * aterrar.
 *
 * O modelo verdadeiro chega com o #195/#209 e não existe neste ramo. O teste
 * aliasa esta classe para `App\Models\MarketingConsent` quando a verdadeira
 * ainda não existe — e não a aliasa quando existe, passando a correr contra a
 * verdadeira sem alterar uma linha.
 *
 * O que aqui é reproduzido é exatamente o que torna a escrita pelo query
 * builder insuficiente: os eventos. `creating` gera o token de confirmação e o
 * de cancelamento de subscrição; `created` "envia" o email de confirmação. Um
 * `DB::table()->insert()` não dispara nenhum dos dois, e a linha nascia
 * permanentemente inativa (`confirmed_at` a NULL para sempre) e sem token de
 * cancelamento de subscrição.
 */
class MarketingConsentDouble extends Model
{
    protected $table = 'marketing_consents';

    /** Os emails de confirmação que este duplo "enviou" (email => vezes). */
    public static array $confirmationsSent = [];

    public const CONSENT_TEXT = 'Dou o meu consentimento para receber comunicações de marketing e ofertas comerciais através do email fornecido.';

    public const SOURCE_CONTACT = 'contact_form';

    public const SOURCE_RECRUITMENT = 'recruitment';

    public const SOURCE_FINANCING = 'financing';

    public const SOURCE_SIMULATOR = 'simulator';

    protected $fillable = [
        'email', 'name', 'source', 'consented', 'consented_at', 'consent_text',
        'ip_address', 'user_agent', 'consentable_type', 'consentable_id',
        'token', 'unsubscribe_token', 'confirmed_at', 'confirmed_ip',
        'confirmed_user_agent', 'confirmation_sent_at', 'withdrawn_at',
    ];

    protected $casts = [
        'consented' => 'boolean',
        'consented_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'confirmation_sent_at' => 'datetime',
        'withdrawn_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $consent) {
            if ($consent->consented && $consent->confirmed_at === null && $consent->withdrawn_at === null) {
                if (empty($consent->token)) {
                    $consent->token = Str::random(64);
                }
                if (empty($consent->unsubscribe_token)) {
                    $consent->unsubscribe_token = Str::random(64);
                }
            }
        });

        static::created(function (self $consent) {
            if ($consent->consented && $consent->confirmed_at === null
                && $consent->withdrawn_at === null && ! empty($consent->token)) {
                self::$confirmationsSent[$consent->email] = (self::$confirmationsSent[$consent->email] ?? 0) + 1;
                $consent->forceFill(['confirmation_sent_at' => now()])->saveQuietly();
            }
        });
    }

    /** Como no #209: só é ativo depois de confirmado. */
    public function isActive(): bool
    {
        return $this->consented && $this->confirmed_at !== null && $this->withdrawn_at === null;
    }

    public function isPending(): bool
    {
        return $this->consented && $this->confirmed_at === null && $this->withdrawn_at === null;
    }
}
