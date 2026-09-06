<?php

use App\Models\GeneralSetting;
use Illuminate\Database\Migrations\Migration;

/**
 * Mida's voice is a business setting, changed in Definições Gerais without a deploy.
 *
 * Default: en-GB-Sonia:DragonHDLatestNeural. European Portuguese only has three native
 * voices and all are of the older generation; the natural-sounding options are the
 * high-definition multilingual voices, which speak pt-PT as a secondary locale (the SSML
 * tags the language explicitly so they do not drift into Brazilian Portuguese). The pt-PT
 * native voices stay in the catalogue so the change can be reverted from the screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        GeneralSetting::firstOrCreate(
            ['key' => 'mida_speech_voice'],
            [
                'value' => 'en-GB-Sonia:DragonHDLatestNeural',
                'type' => 'string',
                'description' => 'Voz usada pela Mida quando fala. As vozes HD soam mais naturais; as pt-PT nativas são da geração anterior.',
            ]
        );

        GeneralSetting::firstOrCreate(
            ['key' => 'mida_speech_style'],
            [
                'value' => '',
                'type' => 'string',
                'description' => 'Emoção aplicada à voz da Mida. Só algumas vozes aceitam emoções; nas outras é ignorada.',
            ]
        );
    }

    public function down(): void
    {
        GeneralSetting::whereIn('key', ['mida_speech_voice', 'mida_speech_style'])->delete();
    }
};
