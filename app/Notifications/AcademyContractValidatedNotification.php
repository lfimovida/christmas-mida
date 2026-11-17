<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * LF-100170 — assinatura validada contra o BI/CC: o formando passou a ter
 * acesso à plataforma com o novo cargo.
 */
class AcademyContractValidatedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Contrato validado — bem-vindo(a) à L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.academy-contract-validated';
    }

    protected function getTypeKey(): string
    {
        return 'academy_contract_validated';
    }

    /**
     * LF-1161 — a frase «A cópia do seu BI/CC foi eliminada…» é dirigida ao
     * titular. Nas Definições de Email um administrador pode acrescentar
     * destinatários (papéis, emails fixos); a esses o email chega sem ela.
     */
    public function toMail($notifiable): MailMessage
    {
        $mail = parent::toMail($notifiable);
        $mail->viewData['toTheDataSubject'] = $this->isTheTrainee($notifiable);

        return $mail;
    }

    private function isTheTrainee($notifiable): bool
    {
        $traineeId = $this->data['trainee_user_id'] ?? null;
        if (! $traineeId) {
            return false;
        }

        if ($notifiable instanceof User) {
            return (int) $notifiable->id === (int) $traineeId;
        }

        if ($notifiable instanceof AnonymousNotifiable) {
            $route = $notifiable->routes['mail'] ?? null;
            // Rota de email: 'a@b.pt', ['a@b.pt' => 'Nome'] ou ['a@b.pt'].
            $addresses = is_array($route)
                ? array_map(fn ($k, $v) => is_string($k) ? $k : $v, array_keys($route), $route)
                : [$route];
            $email = User::whereKey($traineeId)->value('email');

            return $email !== null && collect($addresses)
                ->filter(fn ($a) => is_string($a))
                ->contains(fn ($a) => strcasecmp(trim($a), $email) === 0);
        }

        return false;
    }
}
