<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Http\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1731 (validação do cliente de 10/11, ponto 12 da versão de 3 nov): quem
 * aceitou o RGPD e depois o retirou via «Consentimento recusado — A tua recusa
 * … foi registada». A página pública diz «retirado» numa retirada; «recusado»
 * fica para a recusa antes de aceitar, e a expiração mantém o seu texto.
 */
class RgpdWithdrawnPageStateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        Role::findOrCreate('CreditManager', 'web');
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        foreach ([['funding-pending-validation', 'Pendente de Validação'], ['funding-rgpd-rejected', 'Recusado RGPD']] as [$slug, $name]) {
            (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => 2])->save();
        }
    }

    public function test_holder_who_signed_and_withdrew_sees_the_withdrawn_state(): void
    {
        $consent = $this->makeConsent(signed: true);

        // Pelo serviço, não pelo formulário: a forma de confirmar (NIF, código)
        // muda com o LF-100642 e não é o que este teste protege.
        $this->assertSame(
            RgpdConsentWithdrawalService::RESULT_OK,
            RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST')),
        );
        $this->assertNotNull($consent->fresh()->rejected_at);

        $this->get(route('public.rgpd.show', $consent->token))->assertInertia(fn (Assert $page) => $page
            ->component('Public/RgpdConsent')
            ->where('state', 'withdrawn')
            ->where('withdrawnAt', fn ($v) => $v !== null));
    }

    public function test_refusal_before_signing_still_shows_the_refused_state(): void
    {
        $consent = $this->makeConsent(signed: false);
        $consent->forceFill(['rejected_at' => now()->subHour(), 'rejected_ip' => '127.0.0.1'])->save();

        $this->get(route('public.rgpd.show', $consent->token))->assertInertia(fn (Assert $page) => $page
            ->where('state', 'expired')
            ->where('rejectedExplicit', true)
            ->where('withdrawnAt', null));
    }

    public function test_timeout_expiry_still_shows_the_expired_state(): void
    {
        $consent = $this->makeConsent(signed: false);
        $consent->forceFill(['rejected_at' => now()->subHour(), 'rejected_ip' => null])->save();

        $this->get(route('public.rgpd.show', $consent->token))->assertInertia(fn (Assert $page) => $page
            ->where('state', 'expired')
            ->where('rejectedExplicit', false)
            ->where('withdrawnAt', null));
    }

    private function makeConsent(bool $signed): ProposalRgpdConsent
    {
        $creator = User::factory()->create();
        $creator->assignRole('CreditManager');
        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => ProposalStatus::where('slug', 'funding-pending-validation')->value('id'),
            'creator_id'         => $creator->id,
            'stage'              => 'Simulação banco',
            'priority'           => 'media',
            'number'             => '9731',
        ]);

        $c = new ProposalRgpdConsent();
        $c->forceFill([
            'proposal_id'  => $proposal->id,
            'client_name'  => 'Joana Martins',
            'client_email' => 'joana@teste.pt',
            'client_nif'   => '245678913',
            'token'        => bin2hex(random_bytes(16)),
            'sent_at'      => now()->subDay(),
            'signed_at'    => $signed ? now()->subHours(2) : null,
        ])->save();

        return $c->fresh();
    }
}
