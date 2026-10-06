<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EmailNotificationSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'email_notification_type_id',
        'is_enabled',
        // Delivery channel for this type: 'email' (default), 'whatsapp' or 'both' (LF-152).
        'channel',
        'recipient_type',
        'recipient_roles',
        'recipient_emails',
        'user_related_field',
        'include_supervisor',
        'include_assigned',
        'include_credit_manager',
        'mail_enabled',
        // LF-1468: push (OneSignal, app móvel) para utilizadores; desligado por omissão.
        'push_enabled',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'recipient_roles' => 'array',
        'recipient_emails' => 'array',
        'include_supervisor' => 'boolean',
        'include_assigned' => 'boolean',
        'include_credit_manager' => 'boolean',
        'mail_enabled' => 'boolean',
        'push_enabled' => 'boolean',
    ];

    /**
     * Uma configuração (tipo de destinatário + campo relacionado) inclui o
     * endereço externo que o processo entrega — o «Email do Formulário
     * (dinâmico)»? Só 'user_related' e 'mixed' lêem user_related_field;
     * 'roles' e 'emails' ignoram-no, mesmo que esteja gravado.
     */
    public static function reachesFormEmail(?string $recipientType, ?string $userRelatedField): bool
    {
        return in_array($recipientType, ['user_related', 'mixed'], true)
            && $userRelatedField === 'form_email';
    }

    public function includesFormEmail(): bool
    {
        return self::reachesFormEmail($this->recipient_type, $this->user_related_field);
    }

    /**
     * Get the notification type this setting belongs to
     */
    public function notificationType()
    {
        return $this->belongsTo(EmailNotificationType::class, 'email_notification_type_id');
    }
}
