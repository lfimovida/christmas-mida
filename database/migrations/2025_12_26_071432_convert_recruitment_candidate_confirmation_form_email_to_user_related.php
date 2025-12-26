<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use App\Models\EmailNotificationType;
use App\Models\EmailNotificationSetting;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Convert all settings with form_email recipient_type to user_related with form_email field
        // This is needed because we removed form_email from recipient_type validation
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
        // Revert all settings with user_related and form_email field back to form_email recipient_type
        $settings = EmailNotificationSetting::where('recipient_type', 'user_related')
            ->where('user_related_field', 'form_email')
            ->get();
        
        foreach ($settings as $setting) {
            $setting->recipient_type = 'form_email';
            $setting->user_related_field = null;
            $setting->save();
        }
    }
};
