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
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'recipient_roles' => 'array',
        'recipient_emails' => 'array',
        'include_supervisor' => 'boolean',
        'include_assigned' => 'boolean',
    ];

    /**
     * Get the notification type this setting belongs to
     */
    public function notificationType()
    {
        return $this->belongsTo(EmailNotificationType::class, 'email_notification_type_id');
    }
}
