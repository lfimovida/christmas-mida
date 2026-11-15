<?php

namespace App\Notifications;

/**
 * LF-100154 — o link de verificação do endereço de email de uma conta (hoje:
 * o endereço novo de quem o muda em /perfil, enviado a esse endereço). Substitui o VerifyEmail do Laravel
 * para obedecer ao interruptor das Definições de Email; o envio e a escolha
 * do destinatário estão em User::sendEmailVerificationNotification().
 */
class EmailVerificationNotification extends BaseNotification
{
    public const TYPE = 'email_verification';

    /**
     * O interruptor das Definições de Email: tipo activo, linha ligada e o
     * canal «Email» ligado (este tipo não tem outro canal — com o email
     * desligado não há nada que enviar). Uma só consulta: o User::hasVerifiedEmail
     * pergunta-o em cada pedido de quem tem a verificação por fazer.
     */
    public static function canSend(): bool
    {
        return \App\Models\EmailNotificationSetting::query()
            ->whereHas('notificationType', fn ($q) => $q->where('key', self::TYPE)->where('is_active', true))
            ->where('is_enabled', true)
            ->where(fn ($q) => $q->whereNull('mail_enabled')->orWhere('mail_enabled', true))
            ->exists();
    }

    /**
     * Só email: um link de verificação no sininho ou num push não verifica
     * nada (o sininho é de quem já está na sessão) e ficava visível no ecrã
     * de bloqueio do telemóvel.
     */
    public function via($notifiable): array
    {
        return ['mail'];
    }

    protected function getSubject(): string
    {
        return 'Confirme o seu endereço de email - LF Seguros';
    }

    protected function getView(): string
    {
        return 'emails.notifications.email-verification';
    }

    protected function getTypeKey(): string
    {
        return self::TYPE;
    }
}
