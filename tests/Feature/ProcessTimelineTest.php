<?php

namespace Tests\Feature;

use App\Models\ProcessEmail;
use App\Models\ProcessNote;
use App\Models\ProposalEmailLog;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\ProcessEmail\AttachmentStore;
use App\Services\RgpdConsentWithdrawalService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-100452 — a timeline única do processo: cada fonte com o seu acesso (a
 * regra do cartão antigo), filtros, cursor, estados vazios, retirada de RGPD e
 * custo constante em queries.
 */
class ProcessTimelineTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    private array $lastQueries = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Storage::fake('private');
        foreach (['OperationsDirector', 'NationalCoordinator'] as $r) {
            \Spatie\Permission\Models\Role::findOrCreate($r, 'web');
        }
    }

    private function url($proposal, array $query = []): string
    {
        return route('process.timeline', ['processId' => $proposal->id] + $query);
    }

    private function tl(User $user, $proposal, array $query = [])
    {
        return $this->actingAs($user)->getJson($this->url($proposal) . ($query ? '?' . http_build_query($query) : ''));
    }

    /** Quatro fontes, instantes distintos e conhecidos. */
    private function populate($proposal, User $author): array
    {
        $t = Carbon::parse('2026-09-20 10:00:00');
        $note = ProcessNote::create(['proposal_id' => $proposal->id, 'user_id' => $author->id, 'note' => 'Nota interna sobre o IBAN']);
        $note->forceFill(['created_at' => $t->copy()->addMinutes(1)])->saveQuietly();

        $waIn = WhatsAppMessage::create(['direction' => 'inbound', 'phone' => '351912345678', 'body' => 'Bom dia, envio o IRS hoje', 'status' => 'delivered', 'proposal_id' => $proposal->id]);
        $waIn->forceFill(['created_at' => $t->copy()->addMinutes(2)])->saveQuietly();
        $waOut = WhatsAppMessage::create(['direction' => 'outbound', 'phone' => '351912345678', 'body' => 'Obrigado! Assine em https://lf.test/rgpd/SEGREDO123', 'type_key' => 'rgpd_request', 'status' => 'read', 'proposal_id' => $proposal->id, 'user_id' => null]);
        $waOut->forceFill(['created_at' => $t->copy()->addMinutes(3)])->saveQuietly();

        $mailIn = ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $author->id, 'direction' => 'in', 'message_id' => 'a@x.test',
            'message_id_hash' => ProcessEmail::hashMessageId('a@x.test'), 'from_email' => 'gestor@bpi.test', 'from_name' => 'Gestor BPI',
            'to' => [['email' => $author->email, 'name' => null]], 'subject' => 'Re: simulação', 'body_text' => 'Segue a simulação aprovada',
            'matched_by' => 'token', 'bank_name' => 'BPI', 'sent_at' => $t->copy()->addMinutes(4),
        ]);
        AttachmentStore::storeFor($mailIn, [['filename' => 'fine.pdf', 'mime' => 'application/pdf', 'content' => $this->pdfBytes('x')]]);
        $mailOut = ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $author->id, 'direction' => 'out', 'message_id' => 'b@x.test',
            'message_id_hash' => ProcessEmail::hashMessageId('b@x.test'), 'from_email' => $author->email,
            'to' => [['email' => 'gestor@bpi.test', 'name' => null]], 'subject' => 'Pedido de FINE', 'body_text' => 'Pode enviar a FINE?',
            'matched_by' => 'platform', 'sent_at' => $t->copy()->addMinutes(5),
        ]);

        $log = ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank', 'recipient_email' => 'gestor@bpi.test',
            'recipient_name' => 'Gestor BPI', 'subject' => 'Documentação do processo', 'context' => ['body_preview' => 'Segue a documentação'],
            'sent_at' => $t->copy()->addMinutes(6),
        ]);

        return compact('note', 'waIn', 'waOut', 'mailIn', 'mailOut', 'log');
    }

    private function keys($response): array
    {
        return collect($response->json('items'))->pluck('key')->all();
    }

    // ------------------------------------------------------------------
    // Acesso por fonte (matriz por cargo)
    // ------------------------------------------------------------------

    public function test_each_role_gets_exactly_the_sources_its_old_cards_showed(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $rows = $this->populate($proposal, $gc);
        // LF-1469: + os emails que uma pessoa enviou ao cliente e as respostas
        // pelo link (o acesso do detalhe, como em «Automáticos» antes).
        $all = ['note', 'whatsapp', 'email', 'client_email', 'client_reply', 'platform', 'portal_robot', 'whatsapp_consent'];

        $consultant = $this->staff('Consultant', 'co@lfimovida.pt');
        $proposal->forceFill(['creator_id' => $consultant->id])->save();

        $matrix = [
            // papel => fontes que vê
            'CEO'           => $all,
            'CreditManager' => $all,
            'Consultant'    => ['note', 'whatsapp', 'client_email', 'client_reply', 'platform', 'portal_robot', 'whatsapp_consent'], // criador do processo; sem a caixa (ProcessEmailAccess)
        ];
        // Os filtros do ecrã (decisão 3): «Emails» para os três cargos, com as
        // fontes que cada um vê — o consultor sem os fios da caixa.
        $chips = [
            'CEO'           => ['note' => ['note'], 'whatsapp' => ['whatsapp', 'whatsapp_consent'], 'email' => ['email', 'client_email', 'client_reply'], 'platform' => ['platform', 'portal_robot']],
            'CreditManager' => ['note' => ['note'], 'whatsapp' => ['whatsapp', 'whatsapp_consent'], 'email' => ['email', 'client_email', 'client_reply'], 'platform' => ['platform', 'portal_robot']],
            'Consultant'    => ['note' => ['note'], 'whatsapp' => ['whatsapp', 'whatsapp_consent'], 'email' => ['client_email', 'client_reply'], 'platform' => ['platform', 'portal_robot']],
        ];
        $populated = ['note', 'whatsapp', 'email', 'platform'];

        foreach ($matrix as $role => $expected) {
            $user = $role === 'Consultant' ? $consultant : $this->staff($role, strtolower($role) . '@lfimovida.pt');
            $response = $this->tl($user, $proposal, ['limit' => 50])->assertOk();

            $this->assertSame($expected, array_column($response->json('sources'), 'key'), $role . ': fontes');
            $seen = array_values(array_unique(array_column($response->json('items'), 'source')));
            sort($seen);
            $want = array_values(array_intersect($expected, $populated));
            sort($want);
            $this->assertSame($want, $seen, $role . ': itens por fonte');
            $this->assertCount(in_array('email', $expected, true) ? 6 : 4, $response->json('items'), $role . ': nº de itens');
            $this->assertEqualsCanonicalizing($expected, array_keys($response->json('counts')), $role . ': contagens só das fontes permitidas');
            $this->assertSame($chips[$role], array_column($response->json('chips'), 'sources', 'key'), $role . ': filtros');
            $this->assertSame(['Notas', 'WhatsApp', 'Emails', 'Automáticos'], array_column($response->json('chips'), 'label'), $role . ': nomes dos filtros');
        }
        $this->assertNotNull($rows['mailIn']);
    }

    public function test_asking_for_a_source_the_role_cannot_see_returns_nothing_not_an_error(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $this->populate($proposal, $gc);
        $consultant = $this->staff('Consultant', 'co@lfimovida.pt');
        $proposal->forceFill(['creator_id' => $consultant->id])->save();

        // Âncora: o mesmo pedido de um cargo com acesso devolve emails.
        $this->assertNotEmpty($this->tl($this->staff('CEO', 'ceo@lfimovida.pt'), $proposal, ['sources' => ['email']])->json('items'));

        $response = $this->tl($consultant, $proposal, ['sources' => ['email']])->assertOk();
        $this->assertSame([], $response->json('items'));
        $this->assertNull($response->json('email'));
    }

    /**
     * LF-100578: o resumo do dia da MIDA vai no contexto do email da timeline
     * (só para quem vê o email do processo), com o aviso e o «desatualizado».
     */
    public function test_the_day_summaries_ride_with_the_email_context_only(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7002');
        $made = $this->populate($proposal, $gc);
        \App\Models\ProcessEmailSummary::create(['proposal_id' => $proposal->id, 'day' => '2026-09-20',
            'summary' => 'O BPI enviou a simulação.', 'generated_by' => $gc->id,
            'email_count' => 2, 'last_email_id' => $made['mailOut']->id]);
        $consultant = $this->staff('Consultant', 'co@lfimovida.pt');
        $proposal->forceFill(['creator_id' => $consultant->id])->save();

        $response = $this->tl($gc, $proposal)->assertOk();
        $this->assertSame('O BPI enviou a simulação.', $response->json('email.summaries.2026-09-20.text'));
        $this->assertFalse($response->json('email.summaries.2026-09-20.stale'));
        $this->assertTrue($response->json('email.summaries.2026-09-20.requires_review'));
        $this->assertSame(\App\Http\Controllers\ProcessEmailController::AI_NOTICE, $response->json('email.ai_notice'));

        // Um email novo nesse dia deixa-o desatualizado, como no fio antigo.
        ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $gc->id, 'direction' => 'in', 'message_id' => 'c@x.test',
            'message_id_hash' => ProcessEmail::hashMessageId('c@x.test'), 'from_email' => 'gestor@bpi.test',
            'to' => [['email' => $gc->email, 'name' => null]], 'subject' => 'Mais um', 'body_text' => 'Mais um',
            'matched_by' => 'token', 'sent_at' => Carbon::parse('2026-09-20 18:00:00'),
        ]);
        $this->assertTrue($this->tl($gc, $proposal)->json('email.summaries.2026-09-20.stale'));

        // Sem acesso ao email do processo: nem contexto, nem resumos.
        $other = $this->tl($consultant, $proposal)->assertOk();
        $this->assertNull($other->json('email'));
        $this->assertStringNotContainsString('O BPI enviou a simulação.', $other->getContent());
    }

    public function test_a_gestora_only_gets_the_timeline_of_her_own_processes(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        $other = $this->staff('CreditTeamManager', 'outra@lfimovida.pt');
        [$mine] = $this->creditProcess($gc, '7001');
        [$theirs] = $this->creditProcess($other, '7002');
        $this->populate($theirs, $other);

        $this->tl($gc, $theirs)->assertNotFound();
        $this->tl($gc, $mine)->assertOk();
        // Um processo nunca traz linhas de outro.
        $this->populate($mine, $gc);
        $this->assertCount(6, $this->tl($gc, $mine, ['limit' => 50])->json('items'));
    }

    public function test_the_file_is_hidden_from_who_cannot_see_the_process_documents(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $consultant = $this->staff('Consultant', 'co@lfimovida.pt');
        $proposal->forceFill(['creator_id' => $consultant->id])->save();
        $msg = WhatsAppMessage::create([
            'direction' => 'inbound', 'phone' => '351912345678', 'body' => null, 'status' => 'delivered', 'proposal_id' => $proposal->id,
            'media_type' => 'document', 'media_status' => 'stored', 'media_mime' => 'application/pdf', 'media_size' => 10,
            'media_path' => 'whatsapp-media/x.bin', 'media_original_name' => 'IRS 2025.pdf',
        ]);

        $media = fn (User $u) => $this->tl($u, $proposal)->json('items.0.meta.media');

        $seen = $media($this->staff('CEO', 'ceo@lfimovida.pt'));
        $this->assertFalse($seen['hidden']);
        $this->assertSame(route('process.whatsapp.media', ['proposalId' => $proposal->id, 'messageId' => $msg->id]), $seen['url']);

        $hidden = $media($consultant);
        $this->assertTrue($hidden['hidden']);
        $this->assertArrayNotHasKey('url', $hidden);
        $this->assertArrayNotHasKey('name', $hidden);
    }

    public function test_the_coordination_roles_get_no_phone_and_no_holder_name_on_whatsapp(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal, $holder] = $this->creditProcess($gc, '7001', 'Joana Martins');
        WhatsAppMessage::create(['direction' => 'inbound', 'phone' => '351912345678', 'body' => 'Olá', 'status' => 'delivered', 'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id]);

        $item = fn (User $u) => $this->tl($u, $proposal)->assertOk()->json('items.0');

        // Âncora: quem vê os dados do cliente vê o telefone e o nome.
        $seen = $item($this->staff('CEO', 'ceo@lfimovida.pt'));
        $this->assertSame('351912345678', $seen['meta']['phone']);
        $this->assertStringContainsString('Joana Martins', $seen['author']['name']);

        $coord = $this->staff('NationalCoordinator', 'nc@lfimovida.pt');
        $proposal->forceFill(['creator_id' => $coord->id])->save();
        $masked = $item($coord);
        $this->assertSame('N/A', $masked['meta']['phone']);
        $this->assertStringNotContainsString('Joana', json_encode($masked));
        $this->assertStringNotContainsString('351912345678', json_encode($masked));
    }

    public function test_outbound_whatsapp_links_are_hidden_but_inbound_text_is_kept(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $this->populate($proposal, $gc);

        $items = collect($this->tl($gc, $proposal, ['sources' => ['whatsapp']])->json('items'))->keyBy('direction');
        $this->assertStringNotContainsString('SEGREDO123', json_encode($items['out']));
        $this->assertStringContainsString('[ligação]', $items['out']['body']);
        $this->assertSame('Bom dia, envio o IRS hoje', $items['in']['body']);
    }

    public function test_search_cannot_be_used_to_guess_the_links_the_screen_hides(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $consultant = $this->staff('Consultant', 'co@lfimovida.pt');
        $proposal->forceFill(['creator_id' => $consultant->id])->save();
        $this->populate($proposal, $gc);

        $find = fn (string $q) => $this->tl($consultant, $proposal, ['q' => $q, 'sources' => ['whatsapp']])->assertOk();

        // Âncora: o texto visível encontra-se (e a contagem do separador também).
        $this->assertCount(1, $find('Obrigado')->json('items'));
        $this->assertSame(1, $find('Obrigado')->json('counts.whatsapp'));
        // O que está escondido não: nem a ligação, nem o início do seu token.
        foreach (['rgpd/SEG', 'SEGREDO123', 'https://lf.test'] as $guess) {
            $r = $find($guess);
            $this->assertSame([], $r->json('items'), $guess);
            $this->assertSame(0, $r->json('counts.whatsapp'), $guess);
        }
        // O texto recebido do cliente continua pesquisável tal como chegou.
        $this->assertCount(1, $find('IRS hoje')->json('items'));
    }

    public function test_the_people_filter_only_lists_authors_of_sources_the_role_can_see(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        $consultant = $this->staff('Consultant', 'co@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $proposal->forceFill(['creator_id' => $consultant->id])->save();
        $this->populate($proposal, $gc); // a GC escreveu nota E email

        $names = fn (User $u) => array_column($this->tl($u, $proposal)->json('people'), 'name');
        $emailer = $this->staff('CreditManager', 'sgc@lfimovida.pt');
        $mail = ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $emailer->id, 'direction' => 'out', 'message_id' => 'z@x.test',
            'message_id_hash' => ProcessEmail::hashMessageId('z@x.test'), 'from_email' => 'a@b.pt', 'to' => [['email' => 'c@d.pt']],
            'subject' => 's', 'body_text' => 'b', 'matched_by' => 'platform', 'sent_at' => now(),
        ]);

        // Âncora: quem vê o email vê o autor do email.
        $this->assertContains($emailer->name, $names($this->staff('CEO', 'ceo@lfimovida.pt')));
        // O Consultor não vê a fonte, logo também não o nome de quem só escreveu emails.
        $this->assertNotContains($emailer->name, $names($consultant));
        $this->assertNotNull($mail);
    }

    public function test_counts_come_with_the_first_page_only(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $this->populate($proposal, $gc);

        $first = $this->tl($gc, $proposal, ['limit' => 2])->assertOk();
        $this->assertNotNull($first->json('counts'));
        $second = $this->tl($gc, $proposal, ['limit' => 2, 'cursor' => $first->json('next_cursor')])->assertOk();
        $this->assertNull($second->json('counts'));
        $this->assertNull($second->json('sources'));
    }

    public function test_the_timeline_can_be_switched_off_per_environment(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $this->tl($gc, $proposal)->assertOk();

        config(['process_timeline.enabled' => false]);
        $this->tl($gc, $proposal)->assertNotFound();
    }

    public function test_an_anonymous_visitor_gets_nothing(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $this->getJson($this->url($proposal))->assertUnauthorized();
    }

    // ------------------------------------------------------------------
    // Forma, ordem, cursor
    // ------------------------------------------------------------------

    public function test_items_are_newest_first_with_a_normalised_shape(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $rows = $this->populate($proposal, $gc);

        $response = $this->tl($gc, $proposal, ['limit' => 50])->assertOk();
        $this->assertSame(
            ['platform:' . $rows['log']->id, 'email:' . $rows['mailOut']->id, 'email:' . $rows['mailIn']->id,
                'whatsapp:' . $rows['waOut']->id, 'whatsapp:' . $rows['waIn']->id, 'note:' . $rows['note']->id],
            $this->keys($response)
        );

        foreach ($response->json('items') as $item) {
            foreach (['key', 'id', 'source', 'direction', 'at', 'at_formatted', 'day', 'author', 'title', 'preview', 'body', 'recipients', 'attachments', 'status', 'meta'] as $field) {
                $this->assertArrayHasKey($field, $item, $item['key']);
            }
            $this->assertContains($item['direction'], ['in', 'out', 'internal']);
            $this->assertArrayNotHasKey('_at', $item);
        }
        $byKey = collect($response->json('items'))->keyBy('key');
        $this->assertSame('internal', $byKey['note:' . $rows['note']->id]['direction']);
        $this->assertSame('in', $byKey['email:' . $rows['mailIn']->id]['direction']);
        $this->assertSame('bank', $byKey['email:' . $rows['mailIn']->id]['author']['kind']);
        $this->assertSame('fine.pdf', $byKey['email:' . $rows['mailIn']->id]['attachments'][0]['name']);
        $this->assertNotNull($byKey['email:' . $rows['mailIn']->id]['attachments'][0]['url']);
        $this->assertSame('documentação enviada ao banco', mb_strtolower($byKey['platform:' . $rows['log']->id]['title'])); // main seeds the type name as «…ao Banco»
        $this->assertSame('Lido', $byKey['whatsapp:' . $rows['waOut']->id]['status']['label']);
    }

    public function test_stage_emails_render_as_automatic_rows_and_person_sent_client_emails_leave_them(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7002');
        $manual = ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'process_client_email', 'recipient_email' => 'cliente@x.test',
            'recipient_name' => 'Cliente X', 'subject' => 'Processo nº 7002 — Documentos', 'sent_at' => now()->subMinutes(2),
            'context' => ['body_preview' => 'Olá, envio em anexo', 'is_manual' => true, 'cc' => true, 'client_email_id' => 1, 'attachments_count' => 1],
        ]);
        $stage = ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'funding_approved_client', 'recipient_email' => 'cliente@x.test',
            'subject' => 'Crédito aprovado', 'sent_at' => now()->subMinute(), 'context' => ['new_stage' => 'Crédito Aprovado'],
        ]);

        $items = collect($this->tl($gc, $proposal, ['limit' => 50])->assertOk()->json('items'))->keyBy('key');

        // Âncora positiva: o automático da etapa está lá, com o seu contexto e
        // o canal «sistema» (decisão 5).
        $this->assertContains('Etapa: Crédito Aprovado', $items['platform:' . $stage->id]['meta']['badges']);
        $this->assertSame('system', $items['platform:' . $stage->id]['channel']['kind']);
        $this->assertNotEmpty($items['platform:' . $stage->id]['title']);
        $this->assertStringNotContainsString('_', $items['platform:' . $stage->id]['title']);
        // LF-1469 (decisão 3): o email que uma PESSOA escreveu ao cliente não é
        // um «Automático» — vive em «Emails», uma entrada por envio
        // (ClientEmailSource, ProcessTimelineClientEmailTest).
        $this->assertArrayNotHasKey('platform:' . $manual->id, $items->all());
        $this->assertSame(1, $this->tl($gc, $proposal, ['limit' => 50])->json('counts.platform'));
    }

    // LF-1647: a retirada reutiliza os tipos recusado/expirado; a timeline lê «retirado».
    public function test_withdrawal_emails_read_withdrawn_and_other_rgpd_emails_keep_their_type_name(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7003');
        $mk = fn (string $type, string $subject, array $ctx) => ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => $type, 'recipient_email' => 'cliente@x.test',
            'subject' => $subject, 'sent_at' => now()->subMinute(), 'context' => $ctx,
        ]);
        $byReason = $mk('rgpd_consent_rejected', 'Aviso', ['reason' => 'client_withdrew_post_acceptance']);
        $bySubject = $mk('rgpd_consent_expired', 'Consentimento RGPD retirado — processo encerrado', []);
        $expired = $mk('rgpd_consent_expired', 'Consentimento expirou', ['reason' => 'timeout']);

        $items = collect($this->tl($gc, $proposal, ['limit' => 50])->assertOk()->json('items'))->keyBy('key');

        $this->assertSame('Consentimento RGPD retirado', $items['platform:' . $byReason->id]['title']);
        $this->assertSame('Consentimento RGPD retirado', $items['platform:' . $bySubject->id]['title']);
        $this->assertNotSame('Consentimento RGPD retirado', $items['platform:' . $expired->id]['title']);
    }

    // LF-100600: o payload da timeline distingue retirada (assinou e saiu) de expirado/recusado.
    public function test_timeline_payload_says_withdrawn_only_for_a_signed_then_withdrawn_consent(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$expired, , $c1] = $this->creditProcess($gc, '7004');
        [$withdrawn, , $c2] = $this->creditProcess($gc, '7005');
        $c1->forceFill(['signed_at' => null, 'rejected_at' => now()])->save();
        $c2->forceFill(['rejected_at' => now()])->save();
        foreach ([$expired, $withdrawn] as $p) {
            $p->forceFill(['stage' => 'Recusado RGPD'])->save();
        }

        $e = $this->tl($gc, $expired)->assertOk();
        $w = $this->tl($gc, $withdrawn)->assertOk();

        $this->assertTrue($e->json('withdrawn'));
        $this->assertFalse($e->json('withdrawn_signed'));
        $this->assertTrue($w->json('withdrawn_signed'));
        // sendState (composer): texto por processo.
        $this->assertSame('O consentimento RGPD deste processo expirou ou não foi dado.', $e->json('email.send.reason'));
        $this->assertSame('O titular retirou o consentimento RGPD.', $w->json('email.send.reason'));
    }

    public function test_cursor_pages_walk_every_item_exactly_once_even_with_ties_in_the_same_second(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $this->populate($proposal, $gc);
        // Quatro eventos no MESMO segundo, de fontes e ids diferentes.
        $same = Carbon::parse('2026-09-21 09:00:00');
        for ($i = 0; $i < 3; $i++) {
            $n = ProcessNote::create(['proposal_id' => $proposal->id, 'user_id' => $gc->id, 'note' => "empate $i"]);
            $n->forceFill(['created_at' => $same])->saveQuietly();
        }
        $w = WhatsAppMessage::create(['direction' => 'inbound', 'phone' => '351912345678', 'body' => 'empate wa', 'status' => 'delivered', 'proposal_id' => $proposal->id]);
        $w->forceFill(['created_at' => $same])->saveQuietly();

        $whole = $this->keys($this->tl($gc, $proposal, ['limit' => 50]));
        $this->assertCount(10, $whole);

        $walked = [];
        $cursor = null;
        $pages = 0;
        do {
            $response = $this->tl($gc, $proposal, array_filter(['limit' => 3, 'cursor' => $cursor]))->assertOk();
            $walked = array_merge($walked, $this->keys($response));
            $cursor = $response->json('next_cursor');
            $pages++;
        } while ($cursor && $pages < 10);

        $this->assertSame($whole, $walked);
        $this->assertSame(4, $pages);
        $this->assertNull($cursor);
    }

    public function test_a_forged_cursor_is_refused(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $this->tl($gc, $proposal, ['cursor' => 'nao-e-um-cursor'])->assertStatus(422);
        $this->tl($gc, $proposal, ['limit' => 500])->assertStatus(422);
        $this->tl($gc, $proposal, ['sources' => ['users']])->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // Filtros
    // ------------------------------------------------------------------

    public function test_filters_by_source_direction_person_period_and_text(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        $ana = $this->staff('CreditManager', 'ana@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $rows = $this->populate($proposal, $gc);
        $ana_note = ProcessNote::create(['proposal_id' => $proposal->id, 'user_id' => $ana->id, 'note' => 'Nota da Ana sobre 100% do capital']);
        $ana_note->forceFill(['created_at' => '2026-09-22 08:00:00'])->saveQuietly();
        $ceo = $this->staff('CEO', 'ceo@lfimovida.pt');

        $q = fn (array $query) => $this->keys($this->tl($ceo, $proposal, $query + ['limit' => 50])->assertOk());
        $k = fn (string $s, $m) => $s . ':' . $m->id;

        // fonte
        $this->assertSame([$k('note', $ana_note), $k('note', $rows['note'])], $q(['sources' => ['note']]));
        $this->assertSame([$k('platform', $rows['log'])], $q(['sources' => ['platform']]));
        // direção
        $this->assertSame([$k('email', $rows['mailIn']), $k('whatsapp', $rows['waIn'])], $q(['direction' => 'in']));
        $this->assertSame([$k('note', $ana_note), $k('note', $rows['note'])], $q(['direction' => 'internal']));
        $this->assertNotContains($k('note', $rows['note']), $q(['direction' => 'out']));
        $this->assertContains($k('platform', $rows['log']), $q(['direction' => 'out']));
        $this->assertNotContains($k('platform', $rows['log']), $q(['direction' => 'in']));
        // pessoa
        $this->assertSame([$k('note', $ana_note)], $q(['person' => $ana->id]));
        // quem ESCREVEU: o email recebido (do banco) não é da dona da caixa
        $this->assertSame([$k('email', $rows['mailOut']), $k('note', $rows['note'])], $q(['person' => $gc->id]));
        // período (inclusivo nos dois extremos)
        $this->assertSame([$k('note', $ana_note)], $q(['from' => '2026-09-22', 'to' => '2026-09-22']));
        $this->assertCount(6, $q(['from' => '2026-09-20', 'to' => '2026-09-20']));
        $this->assertSame([], $q(['from' => '2026-09-23']));
        // texto — e o % escrito é literal, não curinga
        $this->assertSame([$k('note', $ana_note)], $q(['q' => '100%']));
        $this->assertSame([$k('note', $ana_note)], $q(['q' => '%']));
        $this->assertSame([$k('email', $rows['mailOut'])], $q(['q' => 'Pode enviar']));
        $this->assertSame([$k('email', $rows['mailIn'])], $q(['q' => 'simulação aprovada']));
        $this->assertSame([$k('whatsapp', $rows['waIn'])], $q(['q' => 'IRS']));
    }

    /**
     * LF-1628 — the portal robot's entry/exit rows (process history, no user,
     * «Robô dos portais: » prefix) show under «Automáticos» as internal rows;
     * other platform history rows and people's status notes do not.
     */
    public function test_the_portal_robot_entry_and_exit_show_under_automaticos(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $statusId = $proposal->proposal_status_id ?? \App\Models\ProposalStatus::query()->value('id');
        $proposal->forceFill(['proposal_status_id' => $statusId])->save();
        $row = fn (?int $user, string $text, string $at) => tap(\App\Models\ProposalStatusHistory::create(['proposal_id' => $proposal->id, 'proposal_status_id' => $statusId, 'user_id' => $user, 'description' => $text]),
            fn ($h) => $h->forceFill(['created_at' => $at])->saveQuietly());
        $entry = $row(null, 'Robô dos portais: entrou no Portal das Finanças (titular Ana) às 20-09-2026 10:00:07.', '2026-09-20 10:00:07');
        $exit = $row(null, 'Robô dos portais: saiu do Portal das Finanças às 20-09-2026 10:01:43 — sessão no portal terminada: sim; documentos obtidos: 2 de 2.', '2026-09-20 10:01:43');
        $row(null, 'Documentação enviada automaticamente ao banco.', '2026-09-20 10:02:00');
        $row($gc->id, 'Robô dos portais: escrito por uma pessoa', '2026-09-20 10:03:00');
        $ceo = $this->staff('CEO', 'ceo@lfimovida.pt');
        $q = fn (array $query) => $this->tl($ceo, $proposal, $query + ['limit' => 50])->assertOk();

        $r = $q(['sources' => ['platform', 'portal_robot']]);
        $this->assertSame(["portal_robot:{$exit->id}", "portal_robot:{$entry->id}"], $this->keys($r));
        $item = $r->json('items.0');
        $this->assertSame('Robô dos portais', $item['title']);
        $this->assertSame('internal', $item['direction']);
        $this->assertSame('Saiu do Portal das Finanças às 20-09-2026 10:01:43 — sessão no portal terminada: sim; documentos obtidos: 2 de 2.', $item['body']);
        $this->assertSame(['name' => 'Plataforma', 'role' => 'Automático', 'kind' => 'system'], $item['author']);
        $this->assertSame(2, $r->json('counts.portal_robot'));
        $this->assertSame([], $this->keys($q(['sources' => ['portal_robot'], 'direction' => 'out'])));
        $this->assertSame([], $this->keys($q(['sources' => ['portal_robot'], 'person' => $gc->id])));
        $this->assertSame(["portal_robot:{$entry->id}"], $this->keys($q(['sources' => ['portal_robot'], 'q' => 'titular Ana'])));
    }

    /**
     * LF-1646 — the WhatsApp permission given/withdrawn (process-history rows
     * with the WhatsAppConsentHistory prefix) shows under «WhatsApp» as an
     * internal row; look-alike rows without the prefix do not.
     */
    public function test_the_whatsapp_consent_lines_show_in_the_timeline(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $statusId = $proposal->proposal_status_id ?? \App\Models\ProposalStatus::query()->value('id');
        $proposal->forceFill(['proposal_status_id' => $statusId])->save();
        $mine = \App\Services\WhatsAppConsentHistory::byClient($proposal->id, $statusId, $gc->id, true, false);
        \App\Models\ProposalStatusHistory::create(['proposal_id' => $proposal->id, 'proposal_status_id' => $statusId, 'user_id' => null, 'description' => 'O 1.º titular retirou a autorização de contacto por WhatsApp na página pública.']);
        $ceo = $this->staff('CEO', 'ceo@lfimovida.pt');

        $r = $this->tl($ceo, $proposal, ['sources' => ['whatsapp', 'whatsapp_consent'], 'limit' => 50])->assertOk();
        $this->assertSame(["whatsapp_consent:{$mine->id}"], $this->keys($r));
        $item = $r->json('items.0');
        $this->assertSame('internal', $item['direction']);
        $this->assertSame('O 1.º titular retirou a autorização de contacto por WhatsApp na página pública.', $item['body']);
        $this->assertSame(1, $r->json('counts.whatsapp_consent'));
    }

    public function test_counts_ignore_the_chosen_source_but_respect_the_other_filters(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $this->populate($proposal, $gc);

        $r = $this->tl($gc, $proposal, ['sources' => ['note'], 'direction' => 'in'])->assertOk();
        $this->assertSame([], $r->json('items'));
        $this->assertSame(['note' => 0, 'whatsapp' => 1, 'email' => 1, 'client_email' => 0, 'client_reply' => 0, 'platform' => 0, 'portal_robot' => 0, 'whatsapp_consent' => 0], $r->json('counts'));
    }

    public function test_empty_process_gives_empty_page_but_still_describes_its_sources(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');

        $r = $this->tl($gc, $proposal)->assertOk();
        $this->assertSame([], $r->json('items'));
        $this->assertNull($r->json('next_cursor'));
        $this->assertSame(['note' => 0, 'whatsapp' => 0, 'email' => 0, 'client_email' => 0, 'client_reply' => 0, 'platform' => 0, 'portal_robot' => 0, 'whatsapp_consent' => 0], $r->json('counts'));
        $this->assertSame([], $r->json('candidates'));
        $this->assertSame([], $r->json('people'));
    }

    // ------------------------------------------------------------------
    // RGPD
    // ------------------------------------------------------------------

    public function test_after_a_withdrawal_the_timeline_shows_nothing_the_purge_removed(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal, , $consent] = $this->creditProcess($gc, '7001', 'Joana Martins', '245678913');
        $this->populate($proposal, $gc);
        ProcessEmail::where('proposal_id', $proposal->id)->update(['body_text' => 'Joana Martins envia o IBAN PT50 0000', 'from_name' => 'Joana Martins']);
        $before = json_encode($this->tl($gc, $proposal, ['limit' => 50])->json('items'));
        // Âncora: antes da retirada o texto do cliente está na timeline.
        $this->assertStringContainsString('Joana Martins envia o IBAN', $before);

        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST')));

        $response = $this->tl($gc, $proposal, ['limit' => 50])->assertOk();
        $json = json_encode($response->json('items'));
        $this->assertStringNotContainsString('Joana Martins envia o IBAN', $json);
        $this->assertStringNotContainsString('PT50 0000', $json);
        $this->assertTrue($response->json('withdrawn'));
        foreach ($response->json('items') as $item) {
            if ($item['source'] === 'email') {
                $this->assertTrue($item['meta']['purged']);
                $this->assertFalse($item['meta']['can_reply']);
                $this->assertSame('', $item['body']);
                foreach ($item['attachments'] as $a) {
                    $this->assertNull($a['url']);
                    $this->assertFalse($a['can_save']);
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // Custo
    // ------------------------------------------------------------------

    public function test_query_count_does_not_grow_with_the_number_of_items(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $this->populate($proposal, $gc);

        $count = function () use ($gc, $proposal) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->tl($gc, $proposal, ['limit' => 50])->assertOk();
            $log = DB::getQueryLog();
            DB::disableQueryLog();
            $this->lastQueries = array_count_values(array_map(fn ($q) => preg_replace('/\d+|\'[^\']*\'/', '?', $q['query']), $log));
            arsort($this->lastQueries);

            return count($log);
        };
        $count(); // aquece caches
        $small = $count();

        for ($i = 0; $i < 20; $i++) {
            $other = $this->staff('CreditManager', "x$i@lfimovida.pt");
            ProcessNote::create(['proposal_id' => $proposal->id, 'user_id' => $other->id, 'note' => "n$i"]);
            WhatsAppMessage::create(['direction' => 'outbound', 'phone' => '351912345678', 'body' => "w$i", 'type_key' => 'rgpd_request', 'status' => 'sent', 'proposal_id' => $proposal->id, 'user_id' => $other->id]);
            $mail = ProcessEmail::create([
                'proposal_id' => $proposal->id, 'user_id' => $other->id, 'direction' => 'out', 'message_id' => "m$i@x.test",
                'message_id_hash' => ProcessEmail::hashMessageId("m$i@x.test"), 'from_email' => 'a@b.pt', 'to' => [['email' => 'c@d.pt']],
                'subject' => "s$i", 'body_text' => 'b', 'matched_by' => 'platform', 'sent_at' => now()->subMinutes($i),
            ]);
            AttachmentStore::storeFor($mail, [['filename' => "f$i.pdf", 'mime' => 'application/pdf', 'content' => $this->pdfBytes("$i")]]);
            ProposalEmailLog::create(['proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank', 'recipient_email' => 'g@b.pt', 'subject' => "l$i", 'context' => [], 'sent_at' => now()->subMinutes($i)]);
        }
        $this->assertCount(50, $this->tl($gc, $proposal, ['limit' => 50])->json('items'));

        $big = $count();
        $this->assertSame($small, $big, "queries: $small com 6 itens, $big com 50; repetidas: " . json_encode(array_slice(array_filter($this->lastQueries, fn ($n) => $n > 1), 0, 4)));
    }

    // ------------------------------------------------------------------
    // Ler, e a assinatura da sentinela
    // ------------------------------------------------------------------

    public function test_opening_the_timeline_reads_only_her_own_incoming_emails(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        $ceo = $this->staff('CEO', 'ceo@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $rows = $this->populate($proposal, $gc);
        $ceoMail = ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $ceo->id, 'direction' => 'in', 'message_id' => 'c@x.test',
            'message_id_hash' => ProcessEmail::hashMessageId('c@x.test'), 'from_email' => 'x@y.pt', 'subject' => 'Na caixa do CEO',
            'body_text' => 'olá', 'matched_by' => 'token', 'sent_at' => now(),
        ]);

        $r = $this->tl($gc, $proposal, ['limit' => 50])->assertOk();
        $this->assertNotNull($rows['mailIn']->fresh()->read_at);
        $this->assertNull($ceoMail->fresh()->read_at, 'o email da caixa de outra pessoa continua por ler');
        $this->assertSame(0, ProcessEmail::where('user_id', $gc->id)->where('direction', 'in')->whereNull('read_at')->count());
        $this->assertIsInt($r->json('unread'));
    }

    public function test_the_sentinel_signature_moves_on_a_new_note_or_whatsapp_status(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');
        $rev = fn () => $this->actingAs($gc)->getJson(route('process.detail.state', ['processId' => $proposal->id]))->json('revision');

        $a = $rev();
        $this->assertSame($a, $rev(), 'estável sem mudanças');

        ProcessNote::create(['proposal_id' => $proposal->id, 'user_id' => $gc->id, 'note' => 'nova']);
        $b = $rev();
        $this->assertNotSame($a, $b, 'nota nova');

        $wa = WhatsAppMessage::create(['direction' => 'inbound', 'phone' => '351912345678', 'body' => 'oi', 'status' => 'delivered', 'proposal_id' => $proposal->id]);
        $c = $rev();
        $this->assertNotSame($b, $c, 'mensagem nova');

        $wa->delete();
        $this->assertNotSame($c, $rev(), 'mensagem removida');
    }

    public function test_the_detail_page_tells_the_front_end_whether_the_timeline_is_on(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7001');

        $this->actingAs($gc)->get(route('process.detail', $proposal->id))->assertOk()
            ->assertInertia(fn ($page) => $page->where('timelineEnabled', true));
        config(['process_timeline.enabled' => false]);
        $this->actingAs($gc)->get(route('process.detail', $proposal->id))->assertOk()
            ->assertInertia(fn ($page) => $page->where('timelineEnabled', false));
    }

    public function test_a_note_sent_to_the_client_is_not_internal_and_a_whatsapp_note_shows_once(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7002');
        $t = Carbon::parse('2026-09-20 10:00:00');
        $internal = ProcessNote::create(['proposal_id' => $proposal->id, 'user_id' => $gc->id, 'note' => 'so para nos', 'assigned_to' => 'consultor']);
        $email = ProcessNote::create(['proposal_id' => $proposal->id, 'user_id' => $gc->id, 'note' => 'ao cliente por email', 'assigned_to' => 'cliente', 'delivery_channels' => ['email']]);
        $siteOnly = ProcessNote::create(['proposal_id' => $proposal->id, 'user_id' => $gc->id, 'note' => 'cliente so no site', 'assigned_to' => 'cliente', 'delivery_channels' => ['site']]);
        $wa = ProcessNote::create(['proposal_id' => $proposal->id, 'user_id' => $gc->id, 'note' => 'ao cliente por whatsapp', 'assigned_to' => 'consultor,cliente', 'delivery_channels' => ['whatsapp']]);
        foreach ([$internal, $email, $siteOnly, $wa] as $n) {
            $n->forceFill(['created_at' => $t])->saveQuietly();
        }
        $msg = WhatsAppMessage::create(['direction' => 'outbound', 'phone' => '351912345678', 'body' => 'ao cliente por whatsapp', 'type_key' => 'manual_reply', 'status' => 'read', 'proposal_id' => $proposal->id, 'user_id' => $gc->id]);
        $msg->forceFill(['created_at' => $t->copy()->addSeconds(3)])->saveQuietly();

        $all = collect($this->tl($gc, $proposal)->json('items'))->keyBy('key');
        $this->assertSame('internal', $all['note:' . $internal->id]['direction']);
        $this->assertSame('internal', $all['note:' . $siteOnly->id]['direction']);
        $this->assertSame('out', $all['note:' . $email->id]['direction']);
        $this->assertSame('out', $all['note:' . $wa->id]['direction']);
        $this->assertArrayNotHasKey('whatsapp:' . $msg->id, $all->all(), 'a mensagem da nota não aparece duas vezes');
        $this->assertSame('Lido', $all['note:' . $wa->id]['meta']['whatsapp']['label']);

        $internalKeys = $this->keys($this->tl($gc, $proposal, ['direction' => 'internal']));
        $this->assertEqualsCanonicalizing(['note:' . $internal->id, 'note:' . $siteOnly->id], $internalKeys);
        $outKeys = $this->keys($this->tl($gc, $proposal, ['direction' => 'out']));
        $this->assertContains('note:' . $email->id, $outKeys);
        $this->assertContains('note:' . $wa->id, $outKeys);
        $this->assertNotContains('note:' . $internal->id, $outKeys);

        // Só WhatsApp: a mensagem volta a aparecer sozinha (não há nota na página).
        $this->assertSame(['whatsapp:' . $msg->id], $this->keys($this->tl($gc, $proposal, ['sources' => ['whatsapp']])));
    }

    public function test_outbound_whatsapp_says_which_holder_it_was_for(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '7003');
        $proposal->loadProposalDetails();
        $holder = $proposal->proposalDetails->accountHolders->first();
        $msg = WhatsAppMessage::create(['direction' => 'outbound', 'phone' => '351912345678', 'body' => 'ola', 'type_key' => 'manual_reply', 'status' => 'sent', 'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id, 'user_id' => $gc->id]);

        $item = collect($this->tl($gc, $proposal)->json('items'))->firstWhere('key', 'whatsapp:' . $msg->id);
        $this->assertStringStartsWith($holder->first_holder ? '1.º titular' : '2.º titular', $item['meta']['to_holder']);
    }
}
