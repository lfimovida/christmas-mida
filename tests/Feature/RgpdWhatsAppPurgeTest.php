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
use Tests\TestCase;

/**
 * The RGPD withdrawal has to reach the WhatsApp channel (LF-152).
 *
 * WhatsApp is the newest place client data lands and it lands there in the two
 * worst forms: the mobile number on every row, and — since Phase 2 made the
 * conversation two-way — whatever the client typed himself. Free text on
 * WhatsApp is exactly where a NIF, a salary or an IBAN turns up, because that
 * is how people answer "manda-me os teus dados". A withdrawal that walked
 * `documents` and `proposal_email_logs` and stopped there reported a complete
 * erasure while the whole conversation stayed readable on the process detail.
 *
 * The rule mirrors anonymiseEmailLogs: the row survives as proof that a message
 * happened, the personal content does not.
 */
class RgpdWhatsAppPurgeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    public function test_withdrawal_strips_the_whatsapp_conversation_but_keeps_the_audit_trail(): void
    {
        [$proposal, $consent, $holder] = $this->makeConsentedProcess();

        // What the client wrote with his own thumbs — the worst case, and the
        // ordinary one: an income figure and an IBAN in plain text.
        DB::table('whatsapp_messages')->insert([
            'direction'         => 'inbound',
            'sector'            => 'credito',
            'wa_message_id'     => 'wamid.IN-RGPD',
            'phone'             => '+351912345678',
            'type_key'          => null,
            'template_name'     => null,
            'body'              => 'Ganho 1.850€ e o meu IBAN é PT50 0002 0123 1234 5678 9015 4.',
            'status'            => 'received',
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'created_at'        => now()->subDay(),
            'updated_at'        => now()->subDay(),
        ]);

        // And what we sent him — an outbound row quotes the client back at
        // himself just as readily.
        DB::table('whatsapp_messages')->insert([
            'direction'         => 'outbound',
            'sector'            => 'credito',
            'wa_message_id'     => 'wamid.OUT-RGPD',
            'phone'             => '+351912345678',
            'type_key'          => 'rgpd_consent_request',
            'template_name'     => 'rgpd_consent_request',
            'body'              => 'Joana Martins, confirme o consentimento do processo 9001.',
            'status'            => 'read',
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'created_at'        => now()->subDays(2),
            'updated_at'        => now()->subDays(2),
        ]);

        // A failed send: `error` holds Meta's raw response, which can quote the
        // recipient number and the template parameters (the client's name).
        DB::table('whatsapp_messages')->insert([
            'direction'         => 'outbound',
            'sector'            => 'credito',
            'wa_message_id'     => null,
            'phone'             => '+351912345678',
            'type_key'          => 'docs_request',
            'template_name'     => 'docs_request',
            'body'              => 'Joana Martins, faltam documentos.',
            'status'            => 'failed',
            'error'             => '{"error":{"message":"(#131030) Recipient phone number not in allowed list","type":"OAuthException","code":131030,"error_data":{"messaging_product":"whatsapp","details":"Recipient +351912345678 (Joana Martins) not in allowed list"}}}',
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'created_at'        => now()->subDays(2),
            'updated_at'        => now()->subDays(2),
        ]);
        DB::table('whatsapp_messages')->insert([
            'direction'         => 'outbound',
            'sector'            => 'credito',
            'wa_message_id'     => null,
            'phone'             => '+351912345678',
            'type_key'          => 'docs_request',
            'template_name'     => 'docs_request',
            'body'              => 'Joana Martins, faltam documentos.',
            'status'            => 'failed',
            'error'             => 'cURL error 28: timeout contacting graph.facebook.com for +351912345678',
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'created_at'        => now()->subDays(2),
            'updated_at'        => now()->subDays(2),
        ]);

        // A held message from the SAME client, written before the process could
        // recognise his number. It carries no proposal_id — that is what makes
        // it unmatched — so the only reach into it is the phone number.
        DB::table('whatsapp_unmatched_messages')->insert([
            'wa_message_id' => 'wamid.HELD-RGPD',
            'phone'         => '+351912345678',
            'message_type'  => 'text',
            'body'          => 'Bom dia, sou a Joana Martins, NIF 245678913.',
            'reason'        => 'unmatched_phone',
            'created_at'    => now()->subDays(3),
            'updated_at'    => now()->subDays(3),
        ]);

        // Someone else's held message must be untouched by this withdrawal.
        DB::table('whatsapp_unmatched_messages')->insert([
            'wa_message_id' => 'wamid.HELD-OTHER',
            'phone'         => '+351963111222',
            'message_type'  => 'text',
            'body'          => 'Enganei-me no número, desculpe.',
            'reason'        => 'unmatched_phone',
            'created_at'    => now()->subDays(3),
            'updated_at'    => now()->subDays(3),
        ]);

        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        $rows = DB::table('whatsapp_messages')->where('proposal_id', $proposal->id)->get();
        $this->assertCount(4, $rows, 'The rows themselves survive — only their content is erased.');

        foreach ($rows as $row) {
            $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $row->phone);
            $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $row->body);
            $this->assertStringNotContainsString('912345678', (string) $row->phone);
            $this->assertStringNotContainsString('IBAN', (string) $row->body);
            $this->assertStringNotContainsString('Joana', (string) $row->body);
        }

        // The audit trail of what happened survives: direction, delivery state,
        // which template, and when — the same facts kept for the email channel,
        // none of them about the person.
        $outbound = $rows->firstWhere('direction', 'outbound');
        $this->assertSame('read', $outbound->status);
        $this->assertSame('rgpd_consent_request', $outbound->template_name);
        $this->assertNotNull($outbound->created_at);
        $this->assertSame('received', $rows->firstWhere('direction', 'inbound')->status);

        // A failed send keeps WHY it failed (Meta's error code), never the text
        // of the response.
        $failed = $rows->where('status', 'failed')->pluck('error')->sort()->values()->all();
        $this->assertSame(['Meta #131030', RgpdConsentWithdrawalService::PURGED_PLACEHOLDER], $failed);

        // The held message from this client's own number goes with the rest.
        $held = DB::table('whatsapp_unmatched_messages')->where('wa_message_id', 'wamid.HELD-RGPD')->first();
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $held->phone);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $held->body);

        // A stranger's held message is nobody else's to erase.
        $other = DB::table('whatsapp_unmatched_messages')->where('wa_message_id', 'wamid.HELD-OTHER')->first();
        $this->assertSame('+351963111222', $other->phone);
        $this->assertSame('Enganei-me no número, desculpe.', $other->body);
    }

    /**
     * The opt-in is a consent flag and the client has just withdrawn his
     * consent. Leaving it standing would be a stored permission to contact a
     * person whose phone number is now the string "Removido".
     */
    public function test_withdrawal_clears_the_whatsapp_opt_in(): void
    {
        [, $consent, $holder] = $this->makeConsentedProcess(optIn: true);

        RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        $fresh = $holder->fresh();
        $this->assertFalse((bool) $fresh->whatsapp_opt_in);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $fresh->phone_number);
        $this->assertNull($fresh->whatsapp_opt_in_at);
        $this->assertNull($fresh->whatsapp_opt_in_by);
        $this->assertNull($fresh->whatsapp_opt_in_source);
        $this->assertNull(
            $fresh->whatsapp_opt_in_text,
            'a frase do consentimento é o que sobraria a dizer que o «Removido» autorizou WhatsApp'
        );
        $this->assertNull($fresh->whatsapp_opt_in_ip);
    }

    /** A process that never used WhatsApp must not break the withdrawal. */
    public function test_withdrawal_still_succeeds_with_no_whatsapp_history(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();

        $this->assertSame(
            RgpdConsentWithdrawalService::RESULT_OK,
            RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'))
        );
        $this->assertSame(0, DB::table('whatsapp_messages')->where('proposal_id', $proposal->id)->count());
    }

    /** @return array{0: Proposal, 1: ProposalRgpdConsent, 2: AccountHolder} */
    private function makeConsentedProcess(bool $optIn = true): array
    {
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

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Joana Martins',
            'email'               => 'joana@teste.pt',
            'phone_number'        => '912 345 678',
            'whatsapp_opt_in'     => $optIn,
            // A prova completa do consentimento, para a purga ter tudo o que
            // tem de limpar — em especial o texto, a única coluna que sobrando
            // continuaria a afirmar POR PALAVRAS que o titular autorizou.
            'whatsapp_opt_in_at'     => $optIn ? now()->subDay() : null,
            'whatsapp_opt_in_source' => $optIn ? AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE : null,
            'whatsapp_opt_in_text'   => $optIn ? AccountHolder::WHATSAPP_CONSENT_TEXT : null,
            'whatsapp_opt_in_ip'     => $optIn ? '198.51.100.7' : null,
            'first_holder'        => true,
        ])->save();

        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id'  => $proposal->id,
            'client_name'  => 'Joana Martins',
            'client_email' => 'joana@teste.pt',
            'client_nif'   => '245678913',
            'token'        => bin2hex(random_bytes(16)),
            'sent_at'      => now()->subDay(),
            'signed_at'    => now()->subHours(2),
        ])->save();

        return [$proposal->fresh(), $consent->fresh(), $holder->fresh()];
    }
}
