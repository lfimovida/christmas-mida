<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * LF-100579 — «mudar a voz da Mida não funcionava» (DEV, 29/10).
 *
 * Medido no DEV: `POST /admin/definicoes-gerais` às 15:57:24 deu 500 com
 * `RuntimeException: A revisão VH requer general_settings em InnoDB`. O formulário
 * manda SEMPRE a Euribor VH (é obrigatória), `GeneralSetting::setValue` verificava
 * o motor da tabela antes de ver que o valor não tinha mudado, e `general_settings`
 * é MyISAM no DEV (um dump de produção). Resultado: nenhuma gravação de Definições
 * Gerais passava, fosse a voz, os cargos ou outra coisa qualquer.
 *
 * DatabaseMigrations e não RefreshDatabase: o ALTER TABLE faz commit implícito e
 * partiria a transação do RefreshDatabase.
 */
class GeneralSettingsMyIsamSaveTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Cache::flush();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::findOrCreate('CEO', 'web');

        config()->set('services.mida.enabled', true);
        config()->set('services.mida.speech.key', 'chave-de-teste');
        config()->set('services.mida.speech.region', 'swedencentral');
        config()->set('services.mida.voice_roles', 'CEO');

        // A forma do DEV e (provavelmente) de produção.
        DB::statement('ALTER TABLE general_settings ENGINE=MyISAM');
        $this->assertSame('MyISAM', DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())->where('TABLE_NAME', 'general_settings')->value('ENGINE'));
    }

    private function ceo(): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole('CEO');

        return $user;
    }

    /** O que o formulário manda quando só se mexe na voz. */
    private function payload(array $overrides = []): array
    {
        $row = GeneralSetting::where('key', 'vh_default_euribor')->first();

        return array_replace([
            'cc_upload_mandatory' => true,
            'cc_upload_mandatory_funding' => false,
            'vh_default_euribor' => $row->value,
            'vh_euribor_version' => GeneralSetting::vhEuriborVersion($row),
            'life_quote_itp60' => true,
            'life_quote_doencas_graves' => true,
            'life_quote_update_capital' => true,
            'mida_speech_voice' => 'fernanda_warm',
            'mida_speech_style' => '',
            'mida_speech_rate' => '+10%',
            // The real form always sends the list; leaving it out means "nobody sees Mida".
            'mida_visible_roles' => ['CEO'],
        ], $overrides);
    }

    /**
     * One test on purpose: each DatabaseMigrations test re-runs every migration (~5 min here).
     */
    public function test_on_myisam_an_untouched_euribor_no_longer_blocks_saving_the_mida_voice(): void
    {
        $user = $this->ceo();
        GeneralSetting::setValue('mida_speech_voice', 'ava');
        $euribor = (string) GeneralSetting::getValue('vh_default_euribor');

        // The model: the same value is a no-op, a real change is still refused (fail-closed).
        $this->assertTrue(GeneralSetting::setValue('vh_default_euribor', $euribor));
        try {
            GeneralSetting::setValue('vh_default_euribor', '3.100');
            $this->fail('a VH change on MyISAM must still be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('InnoDB', $e->getMessage());
        }

        // The form, with a real Euribor change: an error on the field, not a 500, nothing saved.
        $this->actingAs($user)
            ->from(route('admin.general-settings.index'))
            ->put(route('admin.general-settings.update'), $this->payload(['vh_default_euribor' => '3.100']))
            ->assertRedirect(route('admin.general-settings.index'))
            ->assertSessionHasErrors('vh_default_euribor');
        $this->assertSame($euribor, GeneralSetting::getValue('vh_default_euribor'));
        $this->assertSame('ava', GeneralSetting::getValue('mida_speech_voice'));

        // The form as André used it on 29/10: only the voice changed. Before the fix: 500.
        $this->actingAs($user)
            ->put(route('admin.general-settings.update'), $this->payload())
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame('fernanda_warm', GeneralSetting::getValue('mida_speech_voice'));
        $this->assertSame('+10%', GeneralSetting::getValue('mida_speech_rate'));
        $this->assertSame($euribor, GeneralSetting::getValue('vh_default_euribor'));

        // And that is the voice the browser gets with the token.
        Http::fake(['*/sts/v1.0/issueToken' => Http::response('token-de-teste')]);
        $this->actingAs($user)->postJson('/web-api/mida/speech/token')
            ->assertOk()
            ->assertJsonPath('voice', 'pt-PT-Harper:MAI-Voice-2.1-Flash')
            ->assertJsonPath('rate', '+10%');
    }
}
