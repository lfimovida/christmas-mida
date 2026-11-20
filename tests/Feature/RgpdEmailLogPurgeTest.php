<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\Concerns\SeedsAForeignTenant;
use Tests\TestCase;

/**
 * The RGPD withdrawal has to reach `proposal_email_logs`.
 *
 * Since LF-100095 the subject of every email to a bank carries the holders'
 * full name and NIF on purpose, so a bank's reply can be matched back to a
 * process. That put personal data in a table that previously held none — the
 * logged subject used to be "Processo de crédito {n} — Documentação". The
 * withdrawal reported a complete erasure while both names and both NIFs stayed
 * in clear text, one row per bank per send, and were read straight back onto
 * the process detail page.
 */
class RgpdEmailLogPurgeTest extends TestCase
{
    use RefreshDatabase;
    use SeedsAForeignTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    public function test_withdrawal_strips_names_and_nifs_from_the_email_history(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();

        // What this PR now writes: the correlation subject, the body preview
        // and the client's own filenames.
        DB::table('proposal_email_logs')->insert([
            'proposal_id'     => $proposal->id,
            'email_type_key'  => 'documents_sent_to_bank',
            'recipient_email' => 'gestor@bpi-teste.pt',
            'recipient_name'  => 'BPI',
            'subject'         => '[LF-9001] Joana Martins (NIF 245678913) — Documentação do processo',
            'context'         => json_encode([
                'bank_name'        => 'BPI',
                'has_documents'    => true,
                'body_preview'     => 'Boa tarde, seguem os recibos da Joana Martins, que vive em Braga.',
                'attachment_names' => ['CC Joana Martins.pdf', 'IRS 2025 Joana Martins.pdf'],
                // Which documents this bank received. The two halves are purged
                // differently on purpose: the filenames reach for the client's
                // name, the document TYPE is a fact about the process.
                'document_labels'     => [
                    ['category' => '1º Titular · Cartão de Cidadão', 'type' => 'Cartão de Cidadão', 'name' => 'CC Joana Martins.pdf'],
                ],
                'document_categories' => ['1º Titular · Cartão de Cidadão'],
            ]),
            'sent_at'         => now(),
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        // A row addressed to the client herself.
        DB::table('proposal_email_logs')->insert([
            'proposal_id'     => $proposal->id,
            'email_type_key'  => 'client_report_sent',
            'recipient_email' => 'joana@teste.pt',
            'recipient_name'  => 'Joana Martins',
            'subject'         => 'Relatório do seu processo de crédito 9001',
            'context'         => null,
            'sent_at'         => now(),
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        $rows = DB::table('proposal_email_logs')->where('proposal_id', $proposal->id)->get();

        // LF-1598: o aviso aos bancos está ligado de origem e este processo
        // enviou a um banco, por isso há UMA linha do aviso (a do serviço, não
        // uma segunda do listener). As 2 linhas de antes mantêm-se.
        $this->assertCount(1, $rows->where('email_type_key', RgpdConsentWithdrawalService::BANK_NOTICE_KEY));
        $rows = $rows->where('email_type_key', '!=', RgpdConsentWithdrawalService::BANK_NOTICE_KEY);
        $this->assertCount(2, $rows);

        foreach ($rows as $row) {
            // No subject survives — the name and the NIF travelled in it.
            $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $row->subject);
            $this->assertStringNotContainsString('Joana', (string) $row->subject);
            $this->assertStringNotContainsString('245678913', (string) $row->subject);

            // Nothing personal survives in the context either.
            $raw = (string) $row->context;
            $this->assertStringNotContainsString('Joana', $raw);
            $this->assertStringNotContainsString('Braga', $raw);
            $this->assertStringNotContainsString('body_preview', $raw);
            $this->assertStringNotContainsString('attachment_names', $raw);
            // The filenames go with everything else that names the client.
            $this->assertStringNotContainsString('document_labels', $raw);
        }

        // The bank row keeps its audit value: which bank, when, with documents.
        $bankRow = $rows->firstWhere('email_type_key', 'documents_sent_to_bank');
        $this->assertSame('BPI', $bankRow->recipient_name);
        $this->assertSame('gestor@bpi-teste.pt', $bankRow->recipient_email);
        $this->assertNotNull($bankRow->sent_at);
        $context = json_decode((string) $bankRow->context, true);
        $this->assertSame('BPI', $context['bank_name']);
        $this->assertTrue($context['has_documents']);
        // The record of WHAT this bank received survives the withdrawal — the
        // type of paper, never the filename that carried the client's name. It
        // is what still answers "was the Cartão de Cidadão ever sent to BPI?"
        // once the personal data is gone.
        $this->assertSame(['1º Titular · Cartão de Cidadão'], $context['document_categories']);
        $this->assertArrayNotHasKey('document_labels', $context);

        // The row addressed to the client loses its recipient too.
        $clientRow = $rows->firstWhere('email_type_key', 'client_report_sent');
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $clientRow->recipient_email);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $clientRow->recipient_name);
    }

    /**
     * The withdrawal must also reach `scheduled_bank_sends`: the subject
     * carries the holders' name and NIF (LF-100095), the note is whatever the
     * GC wrote about the client, and a failed row's `error` can list the
     * client's own filenames — the LF-1119 dossier-incompleto message names
     * them one by one.
     */
    /**
     * The withdrawal's own notifications are sent AFTER the transaction, on
     * purpose, so a mail failure cannot roll back the erasure. But every mail
     * notification is logged by LogProposalEmail, which writes the address it
     * went to — putting the client's email back into `proposal_email_logs`
     * seconds after anonymiseEmailLogs() had cleared it. The process detail
     * page then read it straight back out, showing "Para: cliente@exemplo.pt"
     * on a process it also reported as erased.
     */
    public function test_the_withdrawals_own_notifications_do_not_write_the_email_back(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        $this->enableClientRejectionEmail();

        RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        $rows = DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)
            ->where('email_type_key', 'rgpd_consent_rejected')
            ->get();

        // Guard against a vacuous pass: if the notification never went out,
        // there is no row to leak and the assertion below proves nothing.
        $this->assertNotEmpty($rows, 'The client rejection email should have been sent and logged.');

        foreach ($rows as $row) {
            $this->assertNotSame(
                'joana@teste.pt',
                mb_strtolower(trim((string) $row->recipient_email)),
                "The client's address must not survive on the rows the withdrawal itself creates.",
            );
        }
    }

    /**
     * The client rejection email is off by default in a fresh test database —
     * without this the notifier returns early, no row is written, and the test
     * above would pass whether or not the leak exists.
     */
    private function enableClientRejectionEmail(): void
    {
        $type = \App\Models\EmailNotificationType::create([
            'key'       => 'rgpd_consent_rejected',
            'name'      => 'Proposta Recusada (RGPD não aceite)',
            'category'  => 'rgpd',
            'is_active' => true,
        ]);

        \App\Models\EmailNotificationSetting::create([
            'email_notification_type_id' => $type->id,
            'is_enabled'                 => true,
            'recipient_type'             => 'user_related',
            'recipient_roles'            => [],
            'recipient_emails'           => [],
            'user_related_field'         => 'form_email',
            'include_supervisor'         => false,
            'include_assigned'           => false,
        ]);
    }

    /**
     * The NIF is a national identifier, and the sibling column on
     * account_holders is already nulled by this same service — but the copy on
     * the consent row was not, and it surfaced in clear text in the
     * consent-proof dialog on a process the page reported as erased.
     */
    public function test_withdrawal_erases_the_nif_from_the_consent_too(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();

        RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        $this->assertNull(
            $consent->fresh()->client_nif,
            'The NIF must not survive the erasure — account_holders.nif does not.',
        );

        // The proof of WHEN it was signed is deliberately kept; only the
        // identifying data goes.
        $this->assertNotNull($consent->fresh()->signed_at);
        $this->assertNotNull($consent->fresh()->rejected_at);
    }

    /**
     * A withdrawal deliberately keeps signed_at as the legal proof that the
     * acceptance happened, so a withdrawn consent carries BOTH stamps. Both
     * status computations asked about signed_at first, which made the rejected
     * branch unreachable: the holder card read "RGPD aceite" on a process
     * whose own banner, right above it, said the client had withdrawn.
     *
     * Asserted against the real page props, not against a copy of the rule.
     */
    public function test_the_process_detail_reports_a_withdrawn_consent_as_rejected(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();

        RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        $staff = User::factory()->create();
        $staff->assignRole('CEO');

        $this->actingAs($staff)
            ->get("/processos/detalhe/{$proposal->id}")
            ->assertInertia(fn ($page) => $page
                ->where('proposal.rgpdConsent.status', 'rejected')
                ->where('proposal.rgpdConsentsByHolder.0.status', 'rejected'));
    }

    public function test_withdrawal_purges_the_text_of_scheduled_bank_sends(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();

        $failed = \App\Models\ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Seguem os recibos da Joana Martins.',
            'subject'      => '[LF-9001] Joana Martins (NIF 245678913) — Documentação',
            'recipients'   => [['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt']],
            'document_ids' => [1],
            'scheduled_at' => now()->subHour(),
            'status'       => 'failed',
            'error'        => \App\Exceptions\BankDossierIncompleteException::messageFor(['CC Joana Martins.pdf']),
            'created_by'   => $proposal->creator_id,
        ]);
        $pending = \App\Models\ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Lembrete com dados da Joana',
            'subject'      => '[LF-9001] Joana Martins (NIF 245678913) — Documentação',
            'recipients'   => [['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt']],
            'document_ids' => [],
            'scheduled_at' => now()->addDay(),
            'status'       => 'pending',
            'created_by'   => $proposal->creator_id,
        ]);

        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        // The failed row keeps its audit skeleton but loses every text that
        // can name the client.
        $failed->refresh();
        $this->assertSame('failed', $failed->status);
        $this->assertNull($failed->error, 'client filenames must not survive the withdrawal');
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $failed->subject);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $failed->note);

        // The pending row is cancelled — RGPD marker intact, text purged too.
        $pending->refresh();
        $this->assertSame('cancelled', $pending->status);
        $this->assertSame('Consentimento RGPD retirado.', $pending->error);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $pending->subject);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $pending->note);
    }

    /** A process with no email history must not break the withdrawal. */
    public function test_withdrawal_still_succeeds_with_no_email_history(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();

        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);
        $this->assertSame(0, DB::table('proposal_email_logs')->where('proposal_id', $proposal->id)->count());
    }

    // ---- the legal proof the anonymisation must NOT erase (LF-100150) ----

    /**
     * anonymiseAllConsents()'s own docblock: it "keeps timestamps (signed_at,
     * rejected_at) + IPs as legal proof that the acceptance and the withdrawal
     * both took place". Nothing asserted it — `grep -rn "signed_ip\|rejected_ip"
     * tests/` returned nothing — so adding `'signed_ip' => null,
     * 'rejected_ip' => null` to that update was a mutation the whole suite
     * passed through. Erasing the IPs destroys the only evidence that the
     * client, and not somebody else, gave and then withdrew the consent.
     */
    public function test_the_withdrawal_keeps_the_ip_proof_of_signature_and_of_the_withdrawal(): void
    {
        [, $consent] = $this->makeConsentedProcess();
        $consent->forceFill(['signed_ip' => '198.51.100.10'])->save();

        $result = RgpdConsentWithdrawalService::withdraw(
            $consent,
            '245678913',
            Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '198.51.100.20'])
        );
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        $consent->refresh();

        // The personal data is gone…
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $consent->client_name);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $consent->client_email);
        $this->assertNull($consent->signed_user_agent);

        // …and the proof that both acts happened is not.
        $this->assertNotNull($consent->signed_at);
        $this->assertNotNull($consent->rejected_at);
        $this->assertSame('198.51.100.10', $consent->signed_ip, 'the signature IP is legal proof, not PII to purge');
        $this->assertSame('198.51.100.20', $consent->rejected_ip, 'the withdrawal IP is legal proof, not PII to purge');
    }

    /**
     * The co-holder's row goes through the same update — anonymiseAllConsents
     * loops over EVERY consent of the proposal — so it has to keep its proof
     * too. A second titular is exactly the case the method was written for.
     */
    public function test_the_co_holders_consent_keeps_its_ip_proof_too(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        $consent->forceFill(['signed_ip' => '198.51.100.10'])->save();

        $coHolder = new ProposalRgpdConsent();
        $coHolder->forceFill([
            'proposal_id'  => $proposal->id,
            'client_name'  => 'Rui Martins',
            'client_email' => 'rui@teste.pt',
            'client_nif'   => '245678914',
            'token'        => bin2hex(random_bytes(16)),
            'sent_at'      => now()->subDay(),
            'signed_at'    => now()->subHours(3),
            'signed_ip'    => '198.51.100.30',
        ])->save();

        RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        $coHolder->refresh();

        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $coHolder->client_name);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $coHolder->client_email);
        $this->assertNotNull($coHolder->signed_at);
        $this->assertSame('198.51.100.30', $coHolder->signed_ip);
    }

    /**
     * And the loop is scoped: `where('proposal_id', $proposal->id)`. Another
     * process's consent — a whole different client, of a whole different team —
     * must come out of the withdrawal untouched, name included.
     */
    public function test_the_withdrawal_does_not_reach_another_processs_consent(): void
    {
        [, $consent] = $this->makeConsentedProcess();

        $foreignProposal = $this->foreignCreditProposal();
        $foreignConsent = $this->foreignConsent($foreignProposal);

        RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        $foreignConsent->refresh();
        $this->assertSame(self::FOREIGN_CLIENT_NAME, $foreignConsent->client_name);
        $this->assertSame(self::FOREIGN_CLIENT_EMAIL, $foreignConsent->client_email);
        $this->assertSame(self::FOREIGN_SIGNED_IP, $foreignConsent->signed_ip);
        $this->assertNull($foreignConsent->rejected_at);
    }

    /** @return array{0: Proposal, 1: ProposalRgpdConsent} */
    public function test_withdrawal_clears_both_scenario_fingerprints(): void
    {
        // LF-100522: num cenário sem tipo a impressão era o nome livre do
        // separador (o GC pode tê-lo posto com o nome do cliente).
        [$proposal, $consent] = $this->makeConsentedProcess();
        $proposal->forceFill([
            'bank_choice_scenario_fingerprint'   => 'name:Joana Martins',
            'bank_selected_scenario_fingerprint' => 'name:Joana Martins',
        ])->save();

        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        $fresh = $proposal->fresh();
        $this->assertNull($fresh->bank_choice_scenario_fingerprint);
        $this->assertNull($fresh->bank_selected_scenario_fingerprint);
    }

    private function makeConsentedProcess(): array
    {
        // Both statuses the flow needs: the one the process starts on, and the
        // one the withdrawal moves it to. Without the second, the history row
        // written at the end of the transaction fails on a NOT NULL column.
        foreach ([
            ['funding-pending-validation', 'Pendente de Validação'],
            ['funding-rgpd-rejected', 'Recusado RGPD'],
        ] as [$slug, $name]) {
            if (!ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill([
                    'slug'               => $slug,
                    'name'               => $name,
                    'business_sector_id' => 2,
                ])->save();
            }
        }

        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();

        $creator = User::factory()->create();
        $creator->assignRole('CreditManager');

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'stage'              => 'Simulação banco',
            'priority'           => 'media',
            'number'             => '9001',
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Joana Martins',
            'email'               => 'joana@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ]);
        $holder->save();

        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id'  => $proposal->id,
            // O portão conta titulares, não linhas (LF-100147); em produção
            // nenhuma via de criação deixa este campo a null.
            'account_holder_id' => $holder->id,
            'client_name'  => 'Joana Martins',
            'client_email' => 'joana@teste.pt',
            'client_nif'   => '245678913',
            'token'        => bin2hex(random_bytes(16)),
            'sent_at'      => now()->subDay(),
            'signed_at'    => now()->subHours(2),
        ])->save();

        return [$proposal->fresh(), $consent->fresh()];
    }
}
