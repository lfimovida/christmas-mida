<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-100504: os sinos RGPD à equipa deixam de levar o nome e o email do
 * cliente — na expiração e na recusa (daqui para a frente) e nas linhas
 * antigas (`rgpd:strip-staff-notification-pii`). Dados sintéticos.
 */
class StripRgpdStaffNotificationPiiTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = 'Quitéria Sintética';
    private const EMAIL = 'quiteria.sintetica@example.test';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->user = User::factory()->create();
    }

    /** Uma linha de `notifications` com a forma que o BaseNotification::toArray() grava. */
    private function bell(string $type, array $payload): string
    {
        $id = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id'              => $id,
            'type'            => 'App\\Notifications\\X',
            'notifiable_type' => User::class,
            'notifiable_id'   => $this->user->id,
            'data'            => json_encode([
                'type'               => $type,
                'title'              => 'Consentimento RGPD',
                'data'               => $payload,
                'related_model_type' => Proposal::class,
                'related_model_id'   => 1,
            ]),
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return $id;
    }

    /** @return array<string, string> nome => id */
    private function scenario(): array
    {
        $pii = ['client_name' => self::NAME, 'client_email' => self::EMAIL, 'proposal_id' => 1, 'proposal_number' => '9001'];

        return [
            'withdrawn' => $this->bell('rgpd_consent_expired', $pii + ['reason' => 'client_withdrew_post_acceptance']),
            'expired'   => $this->bell('rgpd_consent_expired', $pii),
            'refused'   => $this->bell('rgpd_consent_expired', $pii + ['reason' => 'client_explicit']),
            'name_only' => $this->bell('rgpd_consent_rejected', ['client_name' => self::NAME, 'proposal_id' => 1]),
            // Já sem PII (depois do #567): nada a fazer.
            'clean'     => $this->bell('rgpd_consent_expired', ['proposal_id' => 1, 'reason' => 'client_withdrew_post_acceptance']),
            // Consentimento DADO: pode estar válido, não é tocado.
            'confirmed' => $this->bell('rgpd_consent_confirmed', $pii),
            // Outro tipo qualquer: não é tocado.
            'other'     => $this->bell('funding_proposal_created', ['client_name' => self::NAME]),
        ];
    }

    private function snapshot(): array
    {
        return DB::table('notifications')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function dataOf(string $id): array
    {
        return json_decode((string) DB::table('notifications')->where('id', $id)->value('data'), true);
    }

    public function test_dry_run_is_the_default_and_writes_nothing(): void
    {
        $this->scenario();
        $before = $this->snapshot();

        $this->artisan('rgpd:strip-staff-notification-pii')->assertExitCode(0);
        $this->artisan('rgpd:strip-staff-notification-pii', ['--dry-run' => true])->assertExitCode(0);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_apply_strips_only_name_and_email_of_the_rgpd_staff_bells(): void
    {
        $ids = $this->scenario();
        $untouched = ['clean', 'confirmed', 'other'];
        $before = collect($untouched)->mapWithKeys(fn ($k) => [$k => DB::table('notifications')->where('id', $ids[$k])->first()])->all();

        $this->artisan('rgpd:strip-staff-notification-pii', ['--apply' => true])->assertExitCode(0);

        foreach (['withdrawn', 'expired', 'refused', 'name_only'] as $k) {
            $data = $this->dataOf($ids[$k]);
            $this->assertArrayNotHasKey('client_name', $data['data'], $k);
            $this->assertArrayNotHasKey('client_email', $data['data'], $k);
            // O resto do sino fica: tipo, título, processo, razão.
            $this->assertSame(1, $data['data']['proposal_id'], $k);
            $this->assertSame('Consentimento RGPD', $data['title'], $k);
            $this->assertSame(1, $data['related_model_id'], $k);
        }
        $this->assertSame('client_withdrew_post_acceptance', $this->dataOf($ids['withdrawn'])['data']['reason']);
        $this->assertSame('9001', $this->dataOf($ids['expired'])['data']['proposal_number']);

        foreach ($untouched as $k) {
            $this->assertEquals($before[$k], DB::table('notifications')->where('id', $ids[$k])->first(), $k);
        }
    }

    public function test_second_run_finds_nothing(): void
    {
        $this->scenario();
        $this->artisan('rgpd:strip-staff-notification-pii', ['--apply' => true])->assertExitCode(0);
        $after = $this->snapshot();

        Artisan::call('rgpd:strip-staff-notification-pii', ['--apply' => true]);
        $this->assertStringContainsString('(antes): 0', Artisan::output());
        $this->assertSame($after, $this->snapshot());
    }

    public function test_output_and_log_carry_counts_only(): void
    {
        $ids = $this->scenario();
        $logged = [];
        Event::listen(\Illuminate\Log\Events\MessageLogged::class, function ($e) use (&$logged) {
            $logged[] = $e->message . json_encode($e->context);
        });

        Artisan::call('rgpd:strip-staff-notification-pii');
        $dry = Artisan::output();
        Artisan::call('rgpd:strip-staff-notification-pii', ['--apply' => true]);
        $applied = Artisan::output();

        $this->assertStringContainsString('(antes): 4', $dry);
        $this->assertStringContainsString($ids['withdrawn'], $dry);
        $this->assertStringContainsString('Limpas 4 linha(s)', $applied);
        $this->assertNotEmpty($logged);

        $haystack = $dry . $applied . implode("\n", $logged);
        foreach (['Quitéria', 'Sintética', 'quiteria'] as $pii) {
            $this->assertStringNotContainsStringIgnoringCase($pii, $haystack);
        }
    }

    public function test_apply_and_dry_run_together_are_refused(): void
    {
        $ids = $this->scenario();

        $this->artisan('rgpd:strip-staff-notification-pii', ['--apply' => true, '--dry-run' => true])->assertExitCode(1);

        $this->assertSame(self::NAME, $this->dataOf($ids['expired'])['data']['client_name']);
    }

    // ---- Daqui para a frente: expiração e recusa já não gravam nome/email ----

    /** Um processo na fase RGPD com o consentimento do 1.º titular por assinar. */
    private function pendingConsent(): ProposalRgpdConsent
    {
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $this->seed(\Database\Seeders\EmailNotificationTypesSeeder::class);
        User::factory()->create()->assignRole('CreditManager');
        foreach ([['funding-pending-validation', 'Pendente de Validação'], ['funding-rgpd-rejected', 'Recusado RGPD']] as [$slug, $label]) {
            (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $label, 'business_sector_id' => 2])->save();
        }
        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => ProposalStatus::where('slug', 'funding-pending-validation')->value('id'),
            'stage' => Proposal::RGPD_PENDING_STAGES[0], 'priority' => 'media', 'number' => '9003',
            'creator_id' => $this->user->id,
        ]);
        $details = FundingProposal::create(['proposal_id' => $proposal->id, 'financing_type' => 'Crédito Pessoal', 'requested_capital' => 100000]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => self::NAME, 'email' => self::EMAIL,
            'phone_number' => '912345678', 'first_holder' => true,
        ]);
        $holder->save();

        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id, 'client_name' => self::NAME,
            'client_email' => self::EMAIL, 'token' => Str::random(48),
            'sent_at' => now()->subDays(10),
        ])->save();

        return $consent;
    }

    private function assertStaffBellsCarryNoPii(): void
    {
        $bells = DB::table('notifications')->get()
            ->filter(fn ($n) => (json_decode((string) $n->data, true)['type'] ?? null) === 'rgpd_consent_expired');
        $this->assertNotEmpty($bells, 'âncora: o aviso à equipa foi criado');
        $text = $bells->pluck('data')->implode('|');
        foreach (['Quit', 'Sint', 'quiteria'] as $needle) {
            $this->assertStringNotContainsStringIgnoringCase($needle, $text);
        }
        $this->assertStringContainsString('9003', $text, 'o aviso refere o número do processo');
    }

    public function test_the_expiry_staff_bell_carries_no_name_or_email(): void
    {
        $consent = $this->pendingConsent();

        $this->artisan('rgpd:check-expired', ['--proposal' => $consent->proposal_id])->assertExitCode(0);

        $this->assertNotNull($consent->fresh()->rejected_at, 'âncora: expirou');
        $this->assertStaffBellsCarryNoPii();
    }

    public function test_the_refusal_staff_bell_carries_no_name_or_email(): void
    {
        $consent = $this->pendingConsent();

        $this->post("/publico/rgpd/{$consent->token}/recusar");

        $this->assertNotNull($consent->fresh()->rejected_at, 'âncora: recusou');
        $this->assertStaffBellsCarryNoPii();
    }
}
