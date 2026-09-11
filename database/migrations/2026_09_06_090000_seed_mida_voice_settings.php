<?php

use App\Models\GeneralSetting;
use Illuminate\Database\Migrations\Migration;

/**
 * Mida's voice is a business setting, changed in Definições Gerais without a deploy.
 *
 * The value is an OPTION id from config('services.mida.speech.voices'), not an Azure voice
 * name: two options can be the same voice with different prosody.
 *
 * Default `fernanda_warm`. Microsoft's natural-sounding new-generation voices speak Brazilian
 * Portuguese, which is wrong for L&F, and its only native pt-PT voice of that generation is
 * male — so the catalogue is limited to the two native female voices, each offered plain and
 * with the rhythm slowed / pitch lifted, which is all the expressiveness they accept.
 */
return new class extends Migration
{
    public function up(): void
    {
        GeneralSetting::firstOrCreate(
            ['key' => 'mida_speech_voice'],
            [
                'value' => 'fernanda_warm',
                'type' => 'string',
                'description' => 'Voz usada pela Mida quando fala. Só vozes nativas de português europeu.',
            ]
        );

        GeneralSetting::firstOrCreate(
            ['key' => 'mida_speech_rate'],
            [
                'value' => '',
                'type' => 'string',
                'description' => 'Velocidade da fala da Mida. Vazio usa o ritmo próprio da voz escolhida.',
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
        GeneralSetting::whereIn('key', ['mida_speech_voice', 'mida_speech_style', 'mida_speech_rate'])->delete();
    }
};
