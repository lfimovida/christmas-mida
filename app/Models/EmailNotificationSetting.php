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
        'recipient_type',
        'recipient_roles',
        'recipient_emails',
        'user_related_field',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'recipient_roles' => 'array',
        'recipient_emails' => 'array',
    ];

    /**
     * Get the notification type this setting belongs to
     */
    public function notificationType()
    {
        return $this->belongsTo(EmailNotificationType::class, 'email_notification_type_id');
    }
}
