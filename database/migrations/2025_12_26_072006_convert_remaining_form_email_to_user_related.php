<?php

use Illuminate\Database\Migrations\Migration;
use App\Models\EmailNotificationSetting;

return new class extends Migration
{
    /**
     * Run the migrations.
     * 
     * Convert any remaining settings with form_email recipient_type to user_related with form_email field.
     * This handles cases where the previous migration only converted recruitment_candidate_confirmation.
     */
    public function up(): void
    {
        // Convert all remaining settings with form_email recipient_type to user_related with form_email field
        $settings = EmailNotificationSetting::where('recipient_type', 'form_email')->get();
        
        foreach ($settings as $setting) {
            $setting->recipient_type = 'user_related';
            $setting->user_related_field = 'form_email';
            $setting->save();
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Revert settings with user_related and form_email field back to form_email recipient_type
        // Exclude recruitment_candidate_confirmation (converted by previous migration)
        $settings = EmailNotificationSetting::where('recipient_type', 'user_related')
            ->where('user_related_field', 'form_email')
            ->get()
            ->filter(function ($setting) {
                return $setting->notificationType && $setting->notificationType->key !== 'recruitment_candidate_confirmation';
            });
        
        foreach ($settings as $setting) {
            $setting->recipient_type = 'form_email';
            $setting->user_related_field = null;
            $setting->save();
        }
    }
};
