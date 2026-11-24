<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\GeneralSetting;
use App\Models\Proposal;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * LF-1473 — DEV and the stagings hold a prod dump with real client numbers, so
 * outside production on lfimovida.pt a WhatsApp only leaves to an allow-listed
 * number (or is redirected to one override number); anything else is recorded
 * as «não enviado (ambiente de testes)». Production is untouched.
 */
class WhatsAppSandboxGuardTest extends TestCase
{
    use RefreshDatabase;

    private const TYPE = 'rgpd_consent_request';
    private const ALLOWED = '+351911111111';
    private const REAL = '912345678';

    protected function setUp(): void
    {
        parent::setUp();

        GeneralSetting::updateOrCreate(['key' => 'whatsapp_enabled'], ['value' => 'true', 'type' => 'boolean']);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.X']], 'id' => '123456'], 200)]);

        config([
            'services.whatsapp.dev_guard'              => true,
            'services.whatsapp.phone_number_id'        => '109876543210987',
            'services.whatsapp.token'                  => 'EAAtest',
            'services.whatsapp.templates'              => [self::TYPE => 'lf_rgpd'],
            'services.whatsapp.dev_allowed_recipients' => '+351 911 111 111, nonsense',
            'services.whatsapp.dev_override_recipient' => null,
        ]);

        $type = EmailNotificationType::create(['key' => self::TYPE, 'name' => self::TYPE, 'category' => 'credit', 'is_active' => true]);
        EmailNotificationSetting::create([
            'email_notification_type_id' => $type->id, 'is_enabled' => true, 'channel' => 'both', 'recipient_type' => 'roles',
        ]);
    }

    private function template(string $phone): ?WhatsAppMessage
    {
        return WhatsAppService::sendTemplateForType(self::TYPE, true, $phone, ['Ana'], 'corpo');
    }

    private function productionOnLf(): void
    {
        $this->app['env'] = 'production';
        config(['app.url' => 'https://lfimovida.pt']);
    }

    public function test_non_production_blocks_a_number_not_on_the_list_and_records_it_masked(): void
    {
        $m = $this->template(self::REAL);

        Http::assertNothingSent();
        $this->assertSame('not_sent_test', $m->status);
        $this->assertSame('***678', $m->phone);
        $this->assertSame('não enviado (ambiente de testes)', $m->error);
        $this->assertSame(self::TYPE, $m->type_key);
        $this->assertNull($m->wa_message_id);
        $this->assertStringNotContainsString('912345678', json_encode($m->toArray()));
    }

    public function test_free_text_and_media_pass_through_the_same_guard(): void
    {
        $text = WhatsAppService::sendText(true, self::REAL, 'olá');
        $proposal = Proposal::factory()->create();
        $media = WhatsAppService::sendMedia(true, self::REAL, UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'), 'application/pdf', $proposal);

        Http::assertNothingSent();
        $this->assertSame('not_sent_test', $text->status);
        $this->assertSame('olá', $text->body);
        $this->assertSame('not_sent_test', $media->status);
        $this->assertSame($proposal->id, $media->proposal_id);
    }

    public function test_an_allow_listed_number_is_sent_in_any_format(): void
    {
        $m = $this->template('911 111 111');

        $this->assertSame('sent', $m->status);
        Http::assertSent(fn ($r) => $r['to'] === self::ALLOWED);
    }

    public function test_override_redirects_every_other_number_and_keeps_the_original_in_the_log(): void
    {
        config(['services.whatsapp.dev_override_recipient' => '+351922222222']);
        Log::spy();

        $m = $this->template(self::REAL);

        $this->assertSame('sent', $m->status);
        $this->assertSame('+351922222222', $m->phone);
        Http::assertSent(fn ($r) => $r['to'] === '+351922222222');
        Log::shouldHaveReceived('info')
            ->withArgs(fn ($msg, $ctx = []) => ($ctx['original'] ?? null) === '***678')->once();

        // an allow-listed number still goes to itself, not to the override
        $this->template('911111111');
        Http::assertSent(fn ($r) => $r['to'] === self::ALLOWED);
    }

    public function test_override_also_covers_free_text(): void
    {
        config(['services.whatsapp.dev_override_recipient' => '+351922222222']);

        WhatsAppService::sendText(true, self::REAL, 'olá');

        Http::assertSent(fn ($r) => $r['to'] === '+351922222222');
    }

    public function test_production_on_lfimovida_is_untouched(): void
    {
        $this->productionOnLf();
        config(['services.whatsapp.dev_allowed_recipients' => null]);

        $this->assertTrue(WhatsAppService::isRealClientEnvironment());
        $m = $this->template(self::REAL);

        $this->assertSame('sent', $m->status);
        $this->assertSame('+351912345678', $m->phone);
        Http::assertSent(fn ($r) => $r['to'] === '+351912345678');
    }

    public function test_production_ignores_the_override(): void
    {
        $this->productionOnLf();
        config(['services.whatsapp.dev_override_recipient' => '+351922222222']);

        $this->template(self::REAL);

        Http::assertSent(fn ($r) => $r['to'] === '+351912345678');
    }

    public function test_production_env_on_a_foreign_host_is_still_guarded(): void
    {
        $this->productionOnLf();
        config(['app.url' => 'https://lf-staging-x.outsmartis.dev']);

        $m = $this->template(self::REAL);

        $this->assertFalse(WhatsAppService::isRealClientEnvironment());
        $this->assertSame('not_sent_test', $m->status);
        Http::assertNothingSent();
    }

    public function test_the_guard_is_on_by_default_when_dev_guard_is_not_configured(): void
    {
        config(['services.whatsapp.dev_guard' => null]);
        $this->assertSame('testing', $this->app->environment());

        $m = $this->template(self::REAL);

        $this->assertSame('not_sent_test', $m->status);
        Http::assertNothingSent();
    }

    public function test_the_lfimovida_host_alone_does_not_open_the_guard(): void
    {
        $this->app['env'] = 'local';
        config(['app.url' => 'https://lfimovida.pt']);

        $this->assertFalse(WhatsAppService::isRealClientEnvironment());
        $this->assertSame('not_sent_test', $this->template(self::REAL)->status);
        Http::assertNothingSent();
    }

    public function test_a_lookalike_host_is_not_production(): void
    {
        $this->productionOnLf();
        config(['app.url' => 'https://evil-lfimovida.pt']);

        $this->assertFalse(WhatsAppService::isRealClientEnvironment());
    }

    public function test_an_empty_allow_list_blocks_everything(): void
    {
        config(['services.whatsapp.dev_allowed_recipients' => '']);

        $this->assertSame('not_sent_test', $this->template(self::ALLOWED)->status);
        Http::assertNothingSent();
    }

    public function test_the_timeline_labels_the_blocked_state(): void
    {
        // LF-100389: the list lives on the model, shared by the credit timeline
        // and the insurance/real-estate panel.
        $this->assertSame(['Não enviado (ambiente de testes)', 'neutral'], \App\Models\WhatsAppMessage::STATUS_LABELS['not_sent_test']);
        $this->assertStringContainsString(
            '$statusLabels = WhatsAppMessage::STATUS_LABELS;',
            file_get_contents(app_path('Services/ProcessTimeline/Sources/WhatsAppSource.php'))
        );
    }
}
