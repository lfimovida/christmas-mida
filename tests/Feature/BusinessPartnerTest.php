<?php

namespace Tests\Feature;

use App\Mail\ProcessNoteAlertMail;
use App\Models\BusinessPartner;
use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Parceiro(a) de Negócio — decisão da reunião de 13/08: NÃO é um papel/login
 * na plataforma; é um contacto reutilizável ("memória de contactos", como os
 * bank_contacts) associável a vários processos e destinatário (email) das
 * mensagens do canal do processo.
 *
 * Cobre: updateOrCreate por email (reutilização do mesmo contacto em vários
 * processos), associação ao processo com auditoria, resolução do destinatário
 * "parceiro" no canal usando o email do CONTACTO, e a ausência do papel
 * BusinessPartner (nenhum parceiro consegue autenticar-se).
 */
class BusinessPartnerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        return $user;
    }

    private function makeCreditProposal(User $creator): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ]);
    }

    private function partnerUrl(Proposal $proposal): string
    {
        return "/processos/{$proposal->id}/parceiro-negocio";
    }

    public function test_inline_partner_is_created_reused_across_processes_and_audited(): void
    {
        $ceo = $this->makeUser('CEO');
        $consultant = $this->makeUser('Consultant');
        $proposalA = $this->makeCreditProposal($consultant);
        $proposalB = $this->makeCreditProposal($consultant);

        // Novo contacto inline no processo A.
        $this->actingAs($ceo)->post($this->partnerUrl($proposalA), [
            'new_partner' => [
                'name'  => 'Imobiliária Central',
                'email' => 'parceiro@imocentral.pt',
                'phone' => '912345678',
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, BusinessPartner::count());
        $partner = BusinessPartner::first();
        $this->assertSame('parceiro@imocentral.pt', $partner->email);
        $this->assertSame($partner->id, $proposalA->fresh()->business_partner_id);

        // Auditoria escrita no histórico do processo.
        $this->assertTrue(
            ProposalStatusHistory::where('proposal_id', $proposalA->id)
                ->where('description', 'like', 'Parceiro de Negócio alterado de %')
                ->exists()
        );

        // Mesmo email (com maiúsculas) num segundo processo: reutiliza o
        // contacto — memória de contactos, sem duplicados — e atualiza o nome.
        $this->actingAs($ceo)->post($this->partnerUrl($proposalB), [
            'new_partner' => [
                'name'  => 'Imobiliária Central, Lda.',
                'email' => 'Parceiro@IMOCentral.pt',
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, BusinessPartner::count());
        $this->assertSame($partner->id, $proposalB->fresh()->business_partner_id);
        $this->assertSame('Imobiliária Central, Lda.', $partner->fresh()->name);
        // O telefone preenchido antes não é apagado por um pedido sem telefone.
        $this->assertSame('912345678', $partner->fresh()->phone);
    }

    public function test_existing_partner_can_be_selected_and_cleared(): void
    {
        $gc = $this->makeUser('CreditTeamManager');
        $consultant = $this->makeUser('Consultant');
        $proposal = $this->makeCreditProposal($consultant);
        $partner = BusinessPartner::create(['name' => 'Parceiro Existente', 'email' => 'x@parceiro.pt']);
        // LF-1106: a GC picks only her own contacts.
        $partner->grantTo($gc->id);

        $this->actingAs($gc)->post($this->partnerUrl($proposal), [
            'business_partner_id' => $partner->id,
        ])->assertSessionHasNoErrors();
        $this->assertSame($partner->id, $proposal->fresh()->business_partner_id);

        // Limpar a associação é permitido — um processo pode não ter parceiro.
        $this->actingAs($gc)->post($this->partnerUrl($proposal), [
            'business_partner_id' => null,
        ])->assertSessionHasNoErrors();
        $this->assertNull($proposal->fresh()->business_partner_id);
        // O contacto continua na memória para reutilização futura.
        $this->assertSame(1, BusinessPartner::count());
    }

    public function test_channel_note_to_parceiro_emails_the_contact(): void
    {
        Mail::fake();

        // Desde 6b99ff0d3 (16/08) o envio directo do alerta de nota passa pelo
        // interruptor central de Definições de Email — sem o tipo
        // "process_note_added" activo e ligado, isEnabled() devolve false e o
        // email nunca sai. Este teste é de 15/08 e ficou sem esta pré-condição:
        // desde então falhava ANTES de exercer a resolução do destinatário
        // "parceiro" que é o objecto do caso. Mesma preparação que o
        // CreditProcessFinishersPackageMTest já fazia. (LF-100136)
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();

        $ceo = $this->makeUser('CEO');
        $consultant = $this->makeUser('Consultant');
        $proposal = $this->makeCreditProposal($consultant);
        $partner = BusinessPartner::create(['name' => 'Parceiro Canal', 'email' => 'canal@parceiro.pt']);
        $proposal->business_partner_id = $partner->id;
        $proposal->save();

        $this->actingAs($ceo)->post("/processos/{$proposal->id}/notes", [
            'note'              => 'Atualização para o parceiro.',
            'assigned_to'       => 'parceiro',
            'delivery_channels' => ['email'],
        ])->assertSessionHasNoErrors();

        // O alerta segue para o EMAIL DO CONTACTO (business_partners), não para
        // nenhum utilizador da plataforma.
        Mail::assertSent(ProcessNoteAlertMail::class, function (ProcessNoteAlertMail $mail) {
            return $mail->hasTo('canal@parceiro.pt');
        });
    }

    public function test_business_partner_is_not_a_platform_role(): void
    {
        // Decisão de 13/08: o parceiro não tem login nem papel. O papel Spatie
        // criado pela v1 do PR #148 não pode existir depois das migrações.
        $this->assertFalse(Role::where('name', 'BusinessPartner')->exists());

        // E um utilizador sem papel da equipa de crédito não consegue associar
        // parceiros em processos que não são dele. Desde LF-100085 o Consultor
        // PODE associar no seu próprio processo — por isso o caso aqui é o de um
        // consultor sobre o processo de outro (ver BusinessPartnerConsultantTest
        // para o caminho permitido).
        $owner = $this->makeUser('Consultant');
        $outsider = $this->makeUser('Consultant');
        $proposal = $this->makeCreditProposal($owner);
        $partner = BusinessPartner::create(['name' => 'P', 'email' => 'p@p.pt']);

        $this->actingAs($outsider)->post($this->partnerUrl($proposal), [
            'business_partner_id' => $partner->id,
        ])->assertForbidden();
        $this->assertNull($proposal->fresh()->business_partner_id);
    }
}
