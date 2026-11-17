<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100193: depois de um titular retirar o consentimento, o co-titular que
 * tenta retirar o dele recebe «já foi retirado», não «NIF não confere».
 */
class RgpdSecondHolderWithdrawalTest extends TestCase
{
    use RefreshDatabase;

    private const ALREADY = 'O consentimento já foi retirado';
    private const MISMATCH = 'NIF não confere com o titular deste consentimento.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        Role::findOrCreate('CreditManager', 'web');
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->confirmRgpdWithdrawalWithNif();
    }

    public function test_second_holder_gets_already_withdrawn_not_mismatch(): void
    {
        [$first, $second] = $this->makeTwoHolders();

        $this->post(route('public.rgpd.reject', $first->token), ['nif' => '245678913'])->assertRedirect();
        $this->assertNotNull($first->fresh()->rejected_at);

        // Qualquer NIF, certo ou errado, dá a mesma resposta.
        $response = $this->from('/x')->post(route('public.rgpd.reject', $second->token), ['nif' => '111111111']);
        $response->assertSessionHasErrors(['rgpd_withdraw']);
        $response->assertSessionDoesntHaveErrors(['nif']);
        $this->assertStringContainsString(self::ALREADY, session('errors')->first('rgpd_withdraw'));
        $this->assertStringContainsString(' em '.$first->fresh()->rejected_at->format('d/m/Y'), session('errors')->first('rgpd_withdraw'));

        $this->assertSame(
            RgpdConsentWithdrawalService::RESULT_ALREADY_WITHDRAWN,
            RgpdConsentWithdrawalService::withdraw($second->fresh(), '245678914', Request::create('/', 'POST')),
        );

        // Nenhum dado pessoal foi guardado para o reconhecer.
        $this->assertNull($second->fresh()->client_nif);
        $this->assertSame('Removido', $second->fresh()->client_name);
    }

    public function test_wrong_nif_on_a_live_consent_still_gets_the_mismatch_message(): void
    {
        [$first] = $this->makeTwoHolders();

        $response = $this->from('/x')->post(route('public.rgpd.reject', $first->token), ['nif' => '999999999']);

        $response->assertSessionHasErrors(['nif' => self::MISMATCH]);
        $this->assertNull($first->fresh()->rejected_at);
        $this->assertSame('245678913', $first->fresh()->client_nif);
    }

    public function test_a_stale_second_holder_model_does_not_purge_or_notify_twice(): void
    {
        [$first, $second] = $this->makeTwoHolders();
        $stale = ProposalRgpdConsent::find($second->id); // carregado antes da retirada do outro

        RgpdConsentWithdrawalService::withdraw($first, '245678913', Request::create('/', 'POST'));
        $this->assertNull($second->fresh()->rejected_at);

        Mail::fake();
        Notification::fake();
        $result = RgpdConsentWithdrawalService::withdraw($stale, '245678914', Request::create('/', 'POST'));

        $this->assertSame(RgpdConsentWithdrawalService::RESULT_ALREADY_WITHDRAWN, $result);
        $this->assertNull($second->fresh()->rejected_at, 'a guarda dentro da transação não pode carimbar a segunda retirada');
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
    }

    public function test_the_wiped_holders_page_renders_the_withdrawn_state(): void
    {
        [$first, $second] = $this->makeTwoHolders();
        $this->post(route('public.rgpd.reject', $first->token), ['nif' => '245678913']);

        $this->get(route('public.rgpd.show', $second->token))->assertInertia(fn (Assert $page) => $page
            ->component('Public/RgpdConsent')
            ->where('state', 'withdrawn')
            ->where('withdrawnAt', fn ($v) => $v !== null));
    }

    public function test_holder_one_refusing_before_signing_does_not_stop_a_signed_holder_two(): void
    {
        [$first, $second] = $this->makeTwoHolders();
        // Titular 1 recusou ANTES de assinar: etapa terminal, nada apagado.
        $first->forceFill(['signed_at' => null, 'rejected_at' => now()->subHour()])->save();
        $this->assertSame('245678913', $first->fresh()->client_nif);

        $this->get(route('public.rgpd.show', $second->token))->assertInertia(fn (Assert $page) => $page->where('state', 'accepted'));
        $this->assertSame(
            RgpdConsentWithdrawalService::RESULT_OK,
            RgpdConsentWithdrawalService::withdraw($second->fresh(), '245678914', Request::create('/', 'POST')),
        );
    }

    private function makeTwoHolders(): array
    {
        foreach ([['funding-pending-validation', 'Pendente de Validação'], ['funding-rgpd-rejected', 'Recusado RGPD']] as [$slug, $name]) {
            (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => 2])->save();
        }
        $creator = User::factory()->create();
        $creator->assignRole('CreditManager');
        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => ProposalStatus::where('slug', 'funding-pending-validation')->value('id'),
            'creator_id'         => $creator->id,
            'stage'              => 'Simulação banco',
            'priority'           => 'media',
            'number'             => '9101',
        ]);

        $make = function (string $name, string $email, string $nif) use ($proposal) {
            $c = new ProposalRgpdConsent();
            $c->forceFill([
                'proposal_id'  => $proposal->id,
                'client_name'  => $name,
                'client_email' => $email,
                'client_nif'   => $nif,
                'token'        => bin2hex(random_bytes(16)),
                'sent_at'      => now()->subDay(),
                'signed_at'    => now()->subHours(2),
            ])->save();

            return $c->fresh();
        };

        return [$make('Joana Martins', 'joana@teste.pt', '245678913'), $make('Rui Martins', 'rui@teste.pt', '245678914')];
    }
}
