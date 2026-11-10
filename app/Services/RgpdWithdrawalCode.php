<?php

namespace App\Services;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Notifications\RgpdWithdrawalCodeNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

/**
 * LF-100642 — o código de uso único que confirma a retirada do consentimento
 * RGPD, no crédito e no imobiliário. O NIF deixou de servir de prova: o link
 * público mostrava-o, e continua a ir no email de confirmação da assinatura.
 *
 * O código vive só na cache (cifrado com a APP_KEY, ligado ao consentimento e
 * ao endereço) e expira sozinho: nenhuma tabela nova e nada para apagar numa
 * retirada.
 *
 * A retirada é um direito e nunca pode ficar impossível. Sem o tipo de email
 * ligado nas Definições de Email, ou sem endereço válido, a confirmação volta a
 * ser o NIF escrito à mão. Um envio falhado ou um limite atingido NÃO abrem esse
 * recurso (quem tem o link podia provocá-los): o cliente é mandado tentar mais
 * tarde ou contactar a equipa.
 */
class RgpdWithdrawalCode
{
    public const TYPE = 'rgpd_withdrawal_code';

    public const METHOD_CODE = 'code';

    public const METHOD_NIF = 'nif';

    public const TTL_MINUTES = 15;

    /** Tentativas por código. */
    public const MAX_ATTEMPTS = 5;

    public const MAX_SENDS_PER_HOUR = 5;

    /** Limites por consentimento, em 24 h. */
    public const MAX_SENDS_PER_DAY = 10;

    public const MAX_GUESSES_PER_DAY = 20;

    /** Envios por IP, numa hora, somando todos os consentimentos. */
    public const MAX_SENDS_PER_IP_HOUR = 10;

    public const RESEND_COOLDOWN_SECONDS = 60;

    public const CODE_REQUIRED_MESSAGE = 'Indique o código de confirmação.';

    /** Como esta retirada se confirma: só o tipo desligado ou a falta de endereço dão o NIF. */
    public static function method(?string $address): string
    {
        return self::canSend($address) ? self::METHOD_CODE : self::METHOD_NIF;
    }

    /** O que a página precisa de saber para pedir a confirmação. */
    public static function pageProps(Model $consent, ?string $address): array
    {
        $method = self::method($address);
        $live = $method === self::METHOD_CODE ? self::liveCode($consent, $address) : null;

        return [
            'method' => $method,
            'codeSent' => $live !== null,
            'expiresInMinutes' => $live ? self::minutesLeft($live) : null,
            'emailHint' => $method === self::METHOD_CODE ? self::maskEmail((string) $address) : null,
        ];
    }

    /**
     * Envia o código ao titular. Um código ainda válido é reenviado tal como
     * está (um terceiro com o link não consegue invalidar o que o cliente já
     * recebeu); só sem código válido se gera um novo. Devolve null quando o
     * email saiu, senão a mensagem para o cliente.
     *
     * Síncrono de propósito (notifyNow): o código nunca fica em `jobs` nem em
     * `failed_jobs`, e uma falha do envio é conhecida aqui. O tipo e o
     * destinatário são os das Definições de Email (canSend).
     */
    public static function send(Model $consent, ?string $address, ?Model $relatedModel, ?string $clientName, bool $realEstate, string $help): ?string
    {
        if (self::method($address) !== self::METHOD_CODE) {
            return null;
        }

        if (! Cache::add(self::key($consent, 'cooldown'), 1, self::RESEND_COOLDOWN_SECONDS)) {
            return 'Já enviámos um código há instantes. Aguarde um minuto antes de pedir outro.';
        }
        if (RateLimiter::hit('rgpd-withdrawal-code:ip:'.hash('sha256', (string) request()->ip()), 3600) > self::MAX_SENDS_PER_IP_HOUR) {
            return 'Foram pedidos demasiados códigos a partir desta ligação. Tente novamente mais tarde. '.$help;
        }
        if (RateLimiter::hit(self::key($consent, 'sends-day'), 86400) > self::MAX_SENDS_PER_DAY) {
            return self::dailyLimitMessage($help);
        }
        if (RateLimiter::hit(self::key($consent, 'sends'), 3600) > self::MAX_SENDS_PER_HOUR) {
            return 'Já foram pedidos vários códigos. Tente novamente mais tarde. '.$help;
        }

        $codeKey = self::codeKey($consent, $address);
        $live = self::liveCode($consent, $address);
        $generated = $live === null;
        if ($generated) {
            $expires = now()->addMinutes(self::TTL_MINUTES);
            $live = [
                'code' => Crypt::encryptString(str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT)),
                'expires' => $expires->getTimestamp(),
            ];
            Cache::put($codeKey, $live, $expires);
            Cache::forget($codeKey.':attempts');
        }

        try {
            Notification::route('mail', $address)->notifyNow(new RgpdWithdrawalCodeNotification([
                'client_name' => $clientName,
                'code' => Crypt::decryptString($live['code']),
                'ttl_minutes' => self::minutesLeft($live),
                'real_estate' => $realEstate,
            ], $relatedModel));
        } catch (\Throwable $e) {
            // Sem o endereço no log. Um código novo que não saiu não chegou a
            // ninguém: apaga-se, e a página não diz que foi enviado. Um código já
            // entregue antes continua válido.
            if ($generated) {
                Cache::forget($codeKey);
            }
            Log::warning('Código de retirada RGPD não enviado', ['consent' => class_basename($consent).':'.$consent->getKey(), 'error_class' => $e::class]);

            return 'Não foi possível enviar o código neste momento. Tente novamente mais tarde. '.$help;
        }

        return null;
    }

    /**
     * Null quando o código confere (e fica gasto); senão a mensagem para o
     * cliente. A tentativa conta ANTES da comparação: pedidos em paralelo não
     * ganham palpites a mais. O gasto é um Cache::add (atómico): dois pedidos
     * com o código certo não confirmam duas vezes.
     */
    public static function verify(Model $consent, ?string $address, string $code, string $help): ?string
    {
        if (RateLimiter::hit(self::key($consent, 'guesses-day'), 86400) > self::MAX_GUESSES_PER_DAY) {
            return 'Atingiu o limite diário de tentativas. Para concluir a retirada, contacte a equipa. '.$help;
        }

        $codeKey = self::codeKey($consent, $address);
        $live = self::liveCode($consent, $address);
        if ($live === null) {
            return 'O código expirou ou já foi utilizado. Peça um novo código.';
        }

        Cache::add($codeKey.':attempts', 0, now()->setTimestamp($live['expires']));
        $attempt = (int) Cache::increment($codeKey.':attempts');
        if ($attempt > self::MAX_ATTEMPTS) {
            Cache::forget($codeKey);

            return 'Excedeu o número de tentativas. Peça um novo código.';
        }

        $expected = Crypt::decryptString($live['code']);
        if (hash_equals($expected, (string) preg_replace('/\D/', '', $code))) {
            if (! Cache::add($codeKey.':used:'.hash('sha256', $live['code']), 1, now()->addMinutes(self::TTL_MINUTES))) {
                return 'O código expirou ou já foi utilizado. Peça um novo código.';
            }
            Cache::forget($codeKey);
            Cache::forget($codeKey.':attempts');

            return null;
        }

        if ($attempt >= self::MAX_ATTEMPTS) {
            Cache::forget($codeKey);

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

    private static function dailyLimitMessage(string $help): string
    {
        return 'Atingiu o limite diário de códigos de confirmação. Para concluir a retirada, contacte a equipa. '.$help;
    }

    /** @return array{code: string, expires: int}|null */
    private static function liveCode(Model $consent, ?string $address): ?array
    {
        $live = Cache::get(self::codeKey($consent, $address));

        return is_array($live) && isset($live['code'], $live['expires']) && $live['expires'] > now()->getTimestamp() ? $live : null;
    }

    private static function minutesLeft(array $live): int
    {
        return max(1, (int) ceil(($live['expires'] - now()->getTimestamp()) / 60));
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
}
