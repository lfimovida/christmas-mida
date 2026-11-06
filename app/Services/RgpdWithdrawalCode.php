<?php

namespace App\Services;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * LF-100642 — o código de uso único que confirma a retirada do consentimento
 * RGPD, no crédito e no imobiliário. O NIF deixou de servir de prova: o link
 * público mostrava-o, e continua a ir no email de confirmação da assinatura.
 *
 * O código vive só na cache (como HMAC, ligado ao consentimento e ao endereço)
 * e expira sozinho: nenhuma tabela nova e nada para apagar numa retirada.
 *
 * A retirada é um direito e nunca pode ficar impossível. Sem o tipo de email
 * ligado nas Definições de Email, sem endereço válido, ou depois de um envio
 * falhado, a confirmação volta a ser o NIF escrito à mão.
 */
class RgpdWithdrawalCode
{
    public const TYPE = 'rgpd_withdrawal_code';

    public const METHOD_CODE = 'code';

    public const METHOD_NIF = 'nif';

    public const TTL_MINUTES = 15;

    public const MAX_ATTEMPTS = 5;

    public const MAX_SENDS_PER_HOUR = 5;

    public const RESEND_COOLDOWN_SECONDS = 60;

    /** Quanto tempo a página pede o NIF depois de um envio falhado. */
    public const SEND_FAILED_MINUTES = 30;

    public const CODE_REQUIRED_MESSAGE = 'Indique o código de confirmação.';

    /** Como esta retirada se confirma agora. */
    public static function method(Model $consent, ?string $address): string
    {
        return self::canSend($address) && ! Cache::has(self::key($consent, 'send-failed'))
            ? self::METHOD_CODE
            : self::METHOD_NIF;
    }

    /** O que a página precisa de saber para pedir a confirmação. */
    public static function pageProps(Model $consent, ?string $address): array
    {
        $method = self::method($consent, $address);

        return [
            'method' => $method,
            'codeSent' => $method === self::METHOD_CODE && Cache::has(self::codeKey($consent, $address)),
            'emailHint' => $method === self::METHOD_CODE ? self::maskEmail((string) $address) : null,
            'sendFailed' => Cache::has(self::key($consent, 'send-failed')),
        ];
    }

    /**
     * Gera e envia um código novo; o anterior deixa de valer. Devolve a mensagem
     * para o cliente quando não há envio por causa dos limites, null nos outros
     * casos: o envio saiu, ou falhou e a página passa a pedir o NIF.
     */
    public static function send(Model $consent, ?string $address, ?Model $relatedModel, ?string $clientName, bool $realEstate): ?string
    {
        if (self::method($consent, $address) !== self::METHOD_CODE) {
            return null;
        }

        if (RateLimiter::tooManyAttempts(self::key($consent, 'sends'), self::MAX_SENDS_PER_HOUR)) {
            return 'Já foram pedidos vários códigos. Tente novamente mais tarde.';
        }
        if (! Cache::add(self::key($consent, 'cooldown'), 1, self::RESEND_COOLDOWN_SECONDS)) {
            return 'Já enviámos um código há instantes. Aguarde um minuto antes de pedir outro.';
        }
        RateLimiter::hit(self::key($consent, 'sends'), 3600);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $codeKey = self::codeKey($consent, $address);
        Cache::put($codeKey, self::hash($code, $codeKey), now()->addMinutes(self::TTL_MINUTES));
        Cache::forget($codeKey.':attempts');

        $sent = EmailNotificationService::send(self::TYPE, [
            'client_name' => $clientName,
            'code' => $code,
            'ttl_minutes' => self::TTL_MINUTES,
            'real_estate' => $realEstate,
        ], $relatedModel, $address);

        if (! $sent) {
            Cache::forget($codeKey);
            Cache::put(self::key($consent, 'send-failed'), 1, now()->addMinutes(self::SEND_FAILED_MINUTES));
        }

        return null;
    }

    /** Null quando o código confere (e fica gasto); senão a mensagem para o cliente. */
    public static function verify(Model $consent, ?string $address, string $code): ?string
    {
        $codeKey = self::codeKey($consent, $address);
        $stored = Cache::get($codeKey);
        if (! is_string($stored)) {
            return 'O código expirou ou já foi utilizado. Peça um novo código.';
        }

        if (hash_equals($stored, self::hash((string) preg_replace('/\D/', '', $code), $codeKey))) {
            Cache::forget($codeKey);
            Cache::forget($codeKey.':attempts');

            return null;
        }

        Cache::add($codeKey.':attempts', 0, now()->addMinutes(self::TTL_MINUTES));
        if (Cache::increment($codeKey.':attempts') >= self::MAX_ATTEMPTS) {
            Cache::forget($codeKey);
            Cache::forget($codeKey.':attempts');

            return 'Excedeu o número de tentativas. Peça um novo código.';
        }

        return 'O código não está correto. Verifique o email e tente novamente.';
    }

    /** O NIF do recibo: só os 3 últimos dígitos. */
    public static function maskNif(?string $nif): string
    {
        $nif = trim((string) $nif);

        return $nif === '' ? '' : str_repeat('*', max(mb_strlen($nif) - 3, 0)).mb_substr($nif, -3);
    }

    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', trim($email), 2), 2, '');

        return mb_substr($local, 0, 2).'***@'.$domain;
    }

    /** O tipo ligado, a chegar mesmo ao cliente, e um endereço que valide. */
    private static function canSend(?string $address): bool
    {
        if (! $address || ! filter_var($address, FILTER_VALIDATE_EMAIL) || ! EmailNotificationService::isEnabled(self::TYPE)) {
            return false;
        }

        $setting = EmailNotificationType::where('key', self::TYPE)->first()?->setting;

        return $setting && EmailNotificationSetting::reachesFormEmail($setting->recipient_type, $setting->user_related_field);
    }

    private static function key(Model $consent, string $suffix): string
    {
        return 'rgpd-withdrawal-code:'.class_basename($consent).':'.$consent->getKey().':'.$suffix;
    }

    /** Ligado ao endereço: se a equipa o corrigir, o código enviado ao antigo morre. */
    private static function codeKey(Model $consent, ?string $address): string
    {
        return self::key($consent, hash('sha256', mb_strtolower(trim((string) $address))));
    }

    private static function hash(string $code, string $codeKey): string
    {
        return hash_hmac('sha256', $codeKey.'|'.$code, (string) config('app.key'));
    }
}
