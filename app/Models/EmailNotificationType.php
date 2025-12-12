<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EmailNotificationType extends Model
{
    use HasFactory;

    protected $fillable = [
        'key',
        'name',
        'description',
        'category',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /**
     * Get the settings for this notification type
     */
    public function setting()
    {
        return $this->hasOne(EmailNotificationSetting::class, 'email_notification_type_id');
    }

    /**
     * Get user preferences for this notification type
     */
    public function userPreferences()
    {
        return $this->hasMany(NotificationPreference::class, 'email_notification_type_id');
    }
}
