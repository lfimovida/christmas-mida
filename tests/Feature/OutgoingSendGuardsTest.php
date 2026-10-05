<?php

namespace Tests\Feature;

use App\Mail\ClientReportMail;
use App\Mail\ProcessDocumentsToBanksMail;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ScheduledBankSend;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100464 — um processo fechado, ou sem o consentimento RGPD vivo de TODOS os
 * titulares, não manda nada a bancos nem ao cliente: envio imediato, envio
 * agendado (e o seu disparo) e relatório ao cliente. O envio repetido por duplo
 * clique não duplica o email no banco, e o relatório não avança com o mapa vazio.
 */
class OutgoingSendGuardsTest extends TestCase
{
    use RefreshDatabase;

    private User $gc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        Mail::fake();

        $this->gc = User::factory()->create();
        $this->gc->assignRole('CreditManager');
    }

    /**
     * Dois titulares. $consent: 'signed' | 'pending' (o 2.º por assinar) |
     * 'withdrawn' (assinado e depois retirado) | 'none' (sem linhas).
     */
    private function process(string $stage = 'Simulação banco', string $consent = 'signed', array $extra = [], bool $withMap = true): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
        }

        $proposal = Proposal::create(array_merge([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->gc->id,
            'stage'              => $stage,
            'priority'           => 'media',
            'number'             => 'G-' . Str::random(6),
        ], $extra));

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Nova Aquisição',
            'requested_capital' => 100000,
        ]);

        foreach ([['Joao Guarda', 'joao.guarda@invalid.example', true], ['Maria Guarda', 'maria.guarda@invalid.example', false]] as $i => [$name, $email, $first]) {
            $holder = (new AccountHolder())->forceFill([
                'funding_proposal_id' => $details->id, 'name' => $name, 'email' => $email,
                'phone_number' => '912345678', 'first_holder' => $first,
            ]);
            $holder->save();

            if ($consent === 'none') {
                continue;
            }
            (new ProposalRgpdConsent())->forceFill([
                'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
                'client_email' => $email, 'client_name' => $name, 'token' => Str::random(48),
                'sent_at' => now()->subDays(2),
                'signed_at' => ($consent === 'pending' && $i === 1) ? null : now()->subDay(),
                'rejected_at' => ($consent === 'withdrawn' && $i === 1) ? now() : null,
            ])->save();
        }

        if ($withMap) {
            FundingSimulationMap::create([
                'proposal_id' => $proposal->id, 'scenario_index' => 0, 'scenario_name' => 'Cenário 1',
                'bank_name' => 'CGD', 'prestacao' => '750,00€', 'duracao' => '30',
                'seguro_vida' => '40,00€', 'multirriscos' => '20,00€',
            ]);
        }

        return $proposal->fresh();
    }

    private function banks(Proposal $p, array $over = [])
    {
        return $this->actingAs($this->gc)->post("/processos/{$p->id}/enviar-aos-bancos", $over + [
            'note' => 'Segue a documentação.',
            'recipients' => [['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt']],
        ]);
    }

    private function schedule(Proposal $p, array $over = [])
    {
        return $this->actingAs($this->gc)->post("/processos/{$p->id}/enviar-aos-bancos/agendar", $over + [
            'note' => 'Segue a documentação.',
            'recipients' => [['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt']],
            'scheduled_at' => now()->addDay()->toDateTimeString(),
        ]);
    }

    private function report(Proposal $p)
    {
        return $this->actingAs($this->gc)->post(route('process.client-report.save', $p->id), [
            'body' => 'Segue o relatório.', 'action' => 'send',
        ]);
    }

    // -- G1: envio imediato ------------------------------------------------

    public function test_the_send_goes_out_when_every_holder_has_signed(): void
    {
        $this->banks($this->process('Simulação banco', 'signed'))->assertSessionHasNoErrors();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
    }

    public function test_a_send_without_a_live_consent_from_every_holder_is_refused(): void
    {
        foreach (['none', 'pending', 'withdrawn'] as $consent) {
            // Âncora: o mesmo processo com o consentimento completo envia.
            $this->banks($this->process('Documentos Aprovados', 'signed'))->assertSessionHasNoErrors();
            Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
            Mail::fake();

            $p = $this->process('Documentos Aprovados', $consent);
            $this->banks($p)->assertSessionHasErrors('recipients');

            Mail::assertNothingSent();
            $this->assertSame('Documentos Aprovados', $p->fresh()->stage, "consent=$consent");
        }
    }

    public function test_a_send_from_a_closed_process_is_refused(): void
    {
        foreach (['Cancelado', 'Descontinuado', 'Escriturado', 'Recusado RGPD'] as $stage) {
            $this->banks($this->process('Simulação banco'))->assertSessionHasNoErrors();
            Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
            Mail::fake();

            $refused = $this->banks($this->process($stage));
            // «Recusado RGPD» já era recusado por uma guarda anterior (403).
            $stage === 'Recusado RGPD' ? $refused->assertForbidden() : $refused->assertSessionHasErrors('recipients');

            Mail::assertNothingSent();
        }
    }

    public function test_a_process_that_predates_the_consent_flow_can_still_send(): void
    {
        $this->banks($this->process('Simulação banco', 'none', ['rgpd_consent_flow_exempt' => true]))
            ->assertSessionHasNoErrors();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
    }

    public function test_a_second_and_different_email_to_a_bank_that_already_answered_still_goes(): void
    {
        $p = $this->process('Simulação banco');

        $this->banks($p, ['note' => 'Primeiro envio.'])->assertSessionHasNoErrors();
        $this->banks($p, ['note' => 'Uma pergunta nova.'])->assertSessionHasNoErrors();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 2);
    }

    public function test_a_double_submit_sends_one_email_to_the_bank(): void
    {
        $p = $this->process('Simulação banco');

        $this->banks($p)->assertSessionHasNoErrors();
        $this->banks($p)->assertSessionHasNoErrors();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
    }

    // -- G1: agendado ------------------------------------------------------

    public function test_scheduling_is_refused_on_a_closed_process_or_without_consent(): void
    {
        $this->schedule($this->process('Simulação banco'))->assertSessionHasNoErrors();
        $this->assertSame(1, ScheduledBankSend::count());

        $this->schedule($this->process('Cancelado'))->assertSessionHasErrors('recipients');
        $this->schedule($this->process('Documentos Aprovados', 'pending'))->assertSessionHasErrors('recipients');

        $this->assertSame(1, ScheduledBankSend::count());
    }

    public function test_a_double_submitted_schedule_creates_one_row(): void
    {
        $p = $this->process('Simulação banco');
        $when = now()->addDay()->toDateTimeString();

        $this->schedule($p, ['scheduled_at' => $when]);
        $this->schedule($p, ['scheduled_at' => $when]);

        $this->assertSame(1, ScheduledBankSend::where('proposal_id', $p->id)->count());
    }

    public function test_a_schedule_does_not_fire_after_the_process_was_closed_or_consent_withdrawn(): void
    {
        $live = $this->process('Simulação banco');
        $cancelled = $this->process('Simulação banco');
        $withdrawn = $this->process('Simulação banco');
        $rows = [];
        foreach ([$live, $cancelled, $withdrawn] as $p) {
            $rows[$p->id] = ScheduledBankSend::create([
                'proposal_id' => $p->id, 'note' => 'Agendado', 'scheduled_at' => now()->subMinute(),
                'recipients' => [['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt']],
                'document_ids' => [], 'status' => 'pending', 'created_by' => $this->gc->id,
            ]);
        }
        $cancelled->update(['stage' => 'Cancelado']);
        ProposalRgpdConsent::where('proposal_id', $withdrawn->id)->update(['rejected_at' => now()]);

        $this->artisan('banks:send-scheduled')->assertSuccessful();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
        $this->assertSame('sent', $rows[$live->id]->fresh()->status);
        $this->assertSame('failed', $rows[$cancelled->id]->fresh()->status);
        $this->assertNotEmpty($rows[$cancelled->id]->fresh()->error);
        $this->assertSame('failed', $rows[$withdrawn->id]->fresh()->status);
    }

    // -- G2: relatório ao cliente -----------------------------------------

    private function assertReportSentToClient(): void
    {
        Mail::assertSent(ClientReportMail::class, fn ($mail) => $mail->hasTo('joao.guarda@invalid.example'));
    }

    public function test_the_client_report_goes_out_with_consent_and_a_filled_map(): void
    {
        $p = $this->process('Simulação banco');

        $this->report($p)->assertSessionHasNoErrors();

        $this->assertReportSentToClient();
    }

    public function test_the_client_report_is_refused_without_consent_or_on_a_closed_process(): void
    {
        foreach ([['Simulação banco', 'pending'], ['Simulação banco', 'withdrawn'], ['Simulação banco', 'none'], ['Cancelado', 'signed'], ['Escriturado', 'signed']] as [$stage, $consent]) {
            $this->report($this->process('Simulação banco'))->assertSessionHasNoErrors();
            $this->assertReportSentToClient();
            Mail::fake();

            $p = $this->process($stage, $consent);
            $this->report($p)->assertSessionHasErrors('body');

            Mail::assertNothingSent();
            $this->assertSame($stage, $p->fresh()->stage);
            $this->assertNull($p->fresh()->bank_choice_token);
        }
    }

    public function test_the_client_report_does_not_advance_the_stage_on_an_empty_map(): void
    {
        $p = $this->process('Documentos Aprovados', 'signed', [], false);

        $this->report($p)->assertSessionHasErrors('body');

        Mail::assertNothingSent();
        $this->assertSame('Documentos Aprovados', $p->fresh()->stage);
        $this->assertNull($p->fresh()->bank_choice_token);
    }

    // -- lembretes diários -------------------------------------------------

    public function test_the_daily_reminder_stops_when_a_holder_withdrew_consent(): void
    {
        $live = $this->process('Simulação banco');
        $withdrawn = $this->process('Simulação banco', 'withdrawn');
        foreach ([$live, $withdrawn] as $p) {
            $p->forceFill([
                'banks_daily_reminder_time' => '09:00', 'banks_auto_reminders_enabled' => true,
                'banks_first_sent_at' => Carbon::parse('next monday')->subDays(3),
            ])->save();
            DB::table('proposal_email_logs')->insert([
                'proposal_id' => $p->id, 'email_type_key' => 'documents_sent_to_bank',
                'recipient_email' => 'gestor@bpi-teste.pt', 'recipient_name' => 'BPI',
                'subject' => 'Documentação', 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        Carbon::setTestNow(Carbon::parse('next monday')->setTime(9, 30));
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Carbon::setTestNow();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
    }
}
