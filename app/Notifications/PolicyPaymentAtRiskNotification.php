<?php

namespace App\Notifications;

use App\Models\EmailNotificationType;
use App\Models\Policy;
use App\Models\User;
use App\Services\EmailNotificationService;
use App\Services\Reminders\ClientContactVisibility;
use App\Support\ClientIdentityScrubber;

/**
 * LF-100307 — apólices que entraram em risco numa sincronização RVS.
 *
 * Uma notificação por consultor por sincronização, com a lista em
 * $data['policies'] (ver AtRiskAlertService). Ao contrário do resto das
 * notificações, o dono da carteira recebe-a SEMPRE no sino: precisa de a ver
 * para «ir tratar mais tarde», mesmo que o email esteja desligado.
 *
 * LF-100330 — o email obedece a Admin → Definições de Email por inteiro, como
 * os envios de EmailNotificationService::send: o interruptor E os
 * destinatários (tipo, papéis, endereços, superior). A regra de destinatários
 * é resolvida por EmailNotificationService::getRecipients com a carteira do
 * consultor como «modelo relacionado» (user_id = o dono), por isso a
 * configuração de fábrica («user_related» / user_id) continua a dar o email
 * ao próprio consultor. Quem não é o dono recebe só o email — o sino é da
 * carteira de cada um. A fila é a de BaseNotification (ShouldQueue).
 */
class PolicyPaymentAtRiskNotification extends BaseNotification
{
    public const TYPE_KEY = 'policy_payment_at_risk';

    public function via($notifiable): array
    {
        $mail = EmailNotificationService::isEnabled($this->getTypeKey());
        $ownerId = $this->ownerId();

        if ($notifiable instanceof User) {
            // Sem dono no payload (notificações antigas do sino): o de sempre.
            if ($ownerId === null || (int) $notifiable->id === $ownerId) {
                $toOwner = $mail && ($ownerId === null || self::emailsOwner($ownerId));

                return $toOwner ? ['database', 'mail'] : ['database']; // LF-100506: sininho antes do email
            }

            return $mail ? ['mail'] : [];
        }

        return $mail ? ['mail'] : [];
    }

    /**
     * Quem recebe o EMAIL do aviso de um consultor, segundo Admin → Definições
     * de Email. Vazio quando o tipo está desligado ou inativo.
     *
     * @return array<int, User|string>
     */
    public static function emailRecipients(User $owner): array
    {
        $setting = EmailNotificationType::where('key', self::TYPE_KEY)
            ->where('is_active', true)
            ->first()
            ?->setting;

        if (! $setting || ! $setting->is_enabled) {
            return [];
        }

        // A carteira do consultor como modelo relacionado: user_id é o dono,
        // que é o campo que a regra de fábrica e o «incluir superior» leem.
        $portfolio = (new Policy())->forceFill(['user_id' => $owner->id]);

        return EmailNotificationService::getRecipients($setting, $portfolio);
    }

    private static function emailsOwner(int $ownerId): bool
    {
        $owner = User::find($ownerId);
        if (! $owner) {
            return false;
        }

        foreach (self::emailRecipients($owner) as $r) {
            if ($r instanceof User ? (int) $r->id === $ownerId : mb_strtolower(trim($r)) === mb_strtolower(trim((string) $owner->email))) {
                return true;
            }
        }

        return false;
    }

    /**
     * LF-100353 — este destinatário recebe o nome do tomador? A MESMA função
     * que a lista «Apólices em Risco» usa linha a linha
     * (ClientContactVisibility::hidesClientIdentityOf, pelo dono da carteira):
     * o dono vê os seus clientes seja qual for o cargo; um Coordenador que
     * recebe a cópia da carteira de outro não. Um endereço solto (sem
     * utilizador) não tem cargo e fica como sempre.
     *
     * Review of #651 (F2): a payload without owner_user_id belongs to nobody,
     * so the ROLE decides (the same as the list does with a row without an
     * owner). Treating "no owner" as "mine" handed a coordinator the name the
     * moment a caller forgot the owner. Real sends always carry it
     * (AtRiskAlertService::payload); old bell rows are read as stored.
     */
    public static function hidesClientFrom(mixed $notifiable, array $data): bool
    {
        if (! $notifiable instanceof User) {
            return false;
        }

        $ownerId = $data['owner_user_id'] ?? null;

        return $ownerId === null || $ownerId === ''
            ? ClientContactVisibility::hidesClientIdentity($notifiable)
            : ClientContactVisibility::hidesClientIdentityOf($notifiable, $ownerId);
    }

    /** O payload como este destinatário o pode receber (sino, email, cópia). */
    public static function dataFor(mixed $notifiable, array $data): array
    {
        return self::hidesClientFrom($notifiable, $data)
            ? ClientIdentityScrubber::withoutClientIdentity($data)
            : $data;
    }

    /** O sino guarda o que este destinatário pode ver — a mesma regra do email. */
    public function toArray($notifiable): array
    {
        $array = parent::toArray($notifiable);
        $array['data'] = self::dataFor($notifiable, (array) ($array['data'] ?? []));

        return $array;
    }

    private function ownerId(): ?int
    {
        $id = $this->data['owner_user_id'] ?? null;

        return $id === null ? null : (int) $id;
    }

    protected function getSubject(): string
    {
        $count = (int) ($this->data['count'] ?? 1);

        if ($count > 1) {
            return "{$count} apólices em risco de cancelamento";
        }

        $number = $this->data['policy_number'] ?? ($this->data['policies'][0]['policy_number'] ?? '');

        return "Apólice em risco de cancelamento — {$number}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.policy-payment-at-risk';
    }

    protected function getTypeKey(): string
    {
        return self::TYPE_KEY;
    }
}
