<?php

namespace App\Services;

use App\Models\User;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Notifications\SetPasswordNotification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Log;

class UserPasswordService
{
    /**
     * Send set password email to a new user
     * 
     * @param User $user The user to send the email to
     * @param bool $isAcademy Whether this is an academy trainee (uses different template)
     * @return bool Whether the email was sent successfully
     */
    public static function sendSetPasswordEmail(User $user, bool $isAcademy = false): bool
    {
        // Check if notification is enabled
        $notificationKey = $isAcademy ? 'trainee_set_password' : 'user_set_password';
        
        // Get the notification type and its setting
        $notificationType = EmailNotificationType::where('key', $notificationKey)->first();
        
        if ($notificationType) {
            $setting = EmailNotificationSetting::where('email_notification_type_id', $notificationType->id)->first();
            
            if ($setting && !$setting->is_enabled) {
                Log::info("Set password email disabled for: {$notificationKey}");
                return false;
            }
        }

        try {
            // Create a password reset token using Laravel's built-in mechanism
            $token = Password::broker()->createToken($user);

            // Send the notification
            $user->notify(new SetPasswordNotification($token, $isAcademy));

            Log::info('Set password email sent', [
                'user_id' => $user->id,
                'is_academy' => $isAcademy,
            ]);

            return true;
        } catch (\Exception $e) {
            // O texto da excepção do transporte de email traz o destinatário: só a classe.
            Log::error('Failed to send set password email', [
                'exception' => get_class($e),
                'user_id' => $user->id,
            ]);
            return false;
        }
    }
}

