<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\PortalRobotRun;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Notifications\FundingPortalDocumentsObtainedNotification;
use App\Services\PortalRobot\PortalRobotImportService;
use App\Services\PortalRobot\PortalRobotRefused;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesPropertyDocsProcesses;
use Tests\TestCase;

/**
 * LF-1560 (fase B, fatia 1) — o resultado do robô dos portais entra nos
 * documentos do titular como um carregamento do cliente: mesmo espaço, mesmo
 * armazenamento, mesmas guardas, origem «obtido automaticamente do portal»;
 * o que falhou fica marcado; a gestora é avisada pelas Definições de Email;
 * cada import deixa uma linha de auditoria. Com a flag desligada, nada.
 */
class PortalRobotImportTest extends TestCase
{
    use MakesPropertyDocsProcesses;
    use RefreshDatabase;

    /** The holder's NIF; the robot's portal account is the holder's unless a test says otherwise. */
    private const HOLDER_NIF = '245678913';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPropertyDocs();
        config(['portal_robot.enabled' => true]);
        $this->withoutVite(); // the 404 page of the public link renders the app layout
        $this->dir = sys_get_temp_dir() . '/lf1560-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    // -- helpers ----------------------------------------------------------

    /** A credit process in the document phase, «Financiamento a 100%» (asks for every AT certificate). */
    private function docsPhaseProcess(array $attributes = [], bool $consentSigned = true): Proposal
    {
        return $this->makeProcess(
            stage: 'Documentos requisitados',
            financingType: 'Financiamento a 100%',
            consentSigned: $consentSigned,
            attributes: $attributes + ['docs_submitted_at' => null, 'docs_approved_at' => null],
        );
    }

    private function holder(Proposal $proposal): AccountHolder
    {
        return $proposal->proposalDetails()->first()->accountHolders()->first();
    }

    private static function pdf(string $label): string
    {
        return "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n% {$label}\n%%EOF\n";
    }

    /**
     * Writes the robot's output: manifest.json + PDFs, like `run.mjs --out`.
     * $results: doc (or doc#part) => status, or => [status, overrides] where
     * overrides may set the file's bytes, the manifest's sha256 or file name.
     */
    private function robotOutput(array $results, ?string $portalNif = self::HOLDER_NIF): void
    {
        $rows = [];
        foreach ($results as $key => $spec) {
            [$status, $over] = is_array($spec) ? $spec : [$spec, []];
            $row = ['doc' => preg_replace('/#\d+$/', '', $key), 'status' => $status, 'note' => ''];
            if (preg_match('/#(\d+)$/', $key, $m)) {
                $row['part'] = (int) $m[1];
            }
            if ($status === 'ok') {
                $file = $over['file'] ?? (str_replace('#', '_', $key) . '.pdf');
                $bytes = $over['bytes'] ?? self::pdf($key);
                if (! isset($over['file'])) {
                    file_put_contents($this->dir . '/' . $file, $bytes);
                }
                $row += ['file' => $file, 'sha256' => $over['sha256'] ?? hash('sha256', $bytes), 'pages' => 1];
            }
            $rows[] = $row;
        }
        file_put_contents($this->dir . '/manifest.json', json_encode([
            'schema'       => 'lf1560-portal-robot/1',
            'generated_at' => now()->toIso8601String(),
            'allow_issue'  => false,
            'results'      => $rows,
            // MED-2: whose portal account the robot was logged into, as sha256("<salt>:<NIF>")
            'identity'     => $portalNif === null ? ['salt' => str_repeat('ab', 16)] : [
                'salt' => str_repeat('ab', 16),
                'at'   => hash('sha256', str_repeat('ab', 16) . ':' . $portalNif),
                'ss'   => hash('sha256', str_repeat('ab', 16) . ':' . $portalNif),
            ],
        ]));
    }

    private function import(Proposal $proposal, ?AccountHolder $holder = null)
    {
        $holder ??= $this->holder($proposal);
        if ($holder->nif === null) {
            $holder->forceFill(['nif' => self::HOLDER_NIF])->save();
        }

        return $this->artisan('portal-robot:import', [
            'process' => (string) $proposal->id,
            'holder'  => (string) $holder->id,
            'dir'     => $this->dir,
            '--by'    => (string) $this->creditManager->id,
        ]);
    }

    private function slotId(string $title, string $type = 'Financiamento a 100%'): int
    {
        return (int) FundingRequiredDocument::forType($type)->where('title', $title)->value('id');
    }

    // -- filing ---------------------------------------------------------------

    public function test_each_pdf_is_filed_in_the_holders_slot_like_a_client_upload_with_the_portal_origin(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess();
        $holder = $this->holder($proposal);
        $this->robotOutput([
            'at_irs'              => 'ok',
            'at_liquidacao'       => 'ok',
            'at_nao_divida'       => 'ok',
            'ss_nao_divida'       => 'ok',
            'at_domicilio'        => 'ok',
            'at_predial_negativa' => 'not_available',
            'at_caderneta'        => 'login_required',
        ]);

        $this->import($proposal)->assertExitCode(0);

        $docs = Document::where('proposal_id', $proposal->id)->get();
        $this->assertCount(5, $docs);
        $bySlot = $docs->groupBy('funding_required_document_id')->map->count();
        $this->assertSame(2, $bySlot[$this->slotId('Declaração de IRS + Nota de Liquidação')]);
        $this->assertSame(2, $bySlot[$this->slotId('Certidão de Não Dívida – AT e Segurança Social')]);
        $this->assertSame(1, $bySlot[$this->slotId('Certidão de Domicílio Fiscal – AT')]);
        $this->assertArrayNotHasKey($this->slotId('Certidão Predial Negativa – AT'), $bySlot->all());

        foreach ($docs as $doc) {
            $this->assertSame(PortalRobotImportService::ORIGIN, $doc->origin);
            $this->assertSame($holder->id, $doc->account_holder_id);
            $this->assertSame('funding_required', $doc->document_type);
            $this->assertTrue((bool) $doc->encrypted);
            // «por submeter», exactly like a client upload: the client's «Submeter documentos» publishes it
            $this->assertNull($doc->submitted_at);
            $this->assertNull($doc->created_by);
            $this->assertStringStartsWith('%PDF-', Crypt::decrypt(Storage::disk('private')->get($doc->path)));
        }
        $this->assertEqualsCanonicalizing(
            ['Comprovativo de entrega do IRS.pdf', 'Nota de liquidação do IRS.pdf', 'Certidão de não dívida (AT).pdf', 'Declaração de não dívida (Segurança Social).pdf', 'Certidão de domicílio fiscal.pdf'],
            $docs->pluck('name')->all()
        );
        $this->assertTrue($proposal->fresh()->hasPendingFundingUploads());
        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
    }

    public function test_the_audit_row_records_who_when_which_documents_and_the_result_without_login_data(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess();
        $this->robotOutput(['at_irs' => 'ok', 'at_predial_negativa' => 'unexpected_screen', 'bdp_mapa' => 'not_available']);

        $this->import($proposal)->assertExitCode(0);

        $run = PortalRobotRun::sole();
        $this->assertSame($proposal->id, $run->proposal_id);
        $this->assertSame($this->holder($proposal)->id, $run->account_holder_id);
        $this->assertSame($this->creditManager->id, $run->requested_by);
        $this->assertSame('artisan', $run->source);
        $this->assertSame('partial', $run->status);
        $this->assertNotNull($run->finished_at);
        $this->assertSame(
            [['at_irs', 'ok', 'filed'], ['at_predial_negativa', 'unexpected_screen', 'unexpected_screen'], ['bdp_mapa', 'not_available', 'not_available']],
            collect($run->documents)->map(fn ($r) => [$r['doc'], $r['robot_status'], $r['outcome']])->all()
        );
        $filed = collect($run->documents)->firstWhere('doc', 'at_irs');
        $this->assertSame(Document::where('proposal_id', $proposal->id)->value('id'), $filed['document_id']);
        // no login data, no names, no NIF: only these keys
        $this->assertSame(['doc', 'part', 'robot_status', 'outcome', 'slot_id', 'document_id', 'sha256'], array_keys($filed));
        $raw = json_encode($run->getAttributes());
        $this->assertStringNotContainsString('245678913', $raw);
        $this->assertStringNotContainsString('Ana Ferreira', $raw);
    }

    public function test_the_credit_manager_is_notified_through_the_email_settings_path_with_what_was_obtained_and_what_is_missing(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess();
        $this->robotOutput(['at_irs' => 'ok', 'at_domicilio' => 'ok', 'at_nao_divida' => 'not_available']);

        $this->import($proposal)->assertExitCode(0);

        Notification::assertSentTo($this->creditManager, FundingPortalDocumentsObtainedNotification::class, function ($n, $channels) use ($proposal) {
            $data = $n->toArray($this->creditManager)['data'];
            $this->assertContains('database', $channels); // the bell
            $this->assertContains('mail', $channels);
            $this->assertSame($proposal->id, $data['proposal_id']);
            $this->assertSame(['Comprovativo de entrega do IRS', 'Certidão de domicílio fiscal'], $data['obtained_documents']);
            $this->assertSame(['Certidão de não dívida (AT) — não está disponível no portal'], $data['failed_documents']);
            // the BdP map is a portal document too (phase 2), so it is listed as missing
            // LF-100660: the IRS slot holds two portal documents; the robot filed
            // only the IRS proof, so the settlement note is still listed
            $this->assertEqualsCanonicalizing(['Nota de liquidação do IRS', 'Certidão Predial Negativa – AT', 'Certidão de Não Dívida – AT e Segurança Social', 'Mapa de Responsabilidades do Banco de Portugal'], $data['missing_documents']);
            // the email renders
            $html = (string) $n->toMail($this->creditManager)->render();
            $this->assertStringContainsString('Certidão de domicílio fiscal', $html);
            $this->assertStringContainsString('Ainda em falta', $html);

            return true;
        });
    }

    // -- LF-100660: a slot that holds two portal documents -------------------

    /** The «Ainda em falta» list of the one notice the last import sent. */
    private function missingAfterImport(Proposal $proposal): array
    {
        $missing = null;
        Notification::assertSentTo($this->creditManager, FundingPortalDocumentsObtainedNotification::class, function ($n) use (&$missing) {
            $missing = $n->toArray($this->creditManager)['data']['missing_documents'];

            return true;
        });

        return $missing;
    }

    private function handUpload(Proposal $proposal, string $slotTitle): void
    {
        Document::create([
            'proposal_id'                  => $proposal->id,
            'account_holder_id'            => $this->holder($proposal)->id,
            'funding_required_document_id' => $this->slotId($slotTitle),
            'name'                         => 'carregado-a-mao.pdf',
            'path'                         => 'documents/carregado-a-mao.pdf',
            'submitted_at'                 => now(),
        ]);
    }

    public function test_the_social_security_declaration_never_fetched_is_still_listed_when_the_at_one_filled_the_shared_slot(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess();
        // the client fetched the AT certificate and never opened the Social Security session
        $this->robotOutput(['at_nao_divida' => 'ok']);

        $this->import($proposal)->assertExitCode(0);

        $missing = $this->missingAfterImport($proposal);
        $this->assertContains('Declaração de não dívida (Segurança Social)', $missing);
        $this->assertNotContains('Certidão de não dívida (AT)', $missing);
        $this->assertNotContains('Certidão de Não Dívida – AT e Segurança Social', $missing, 'the slot is half full: name the missing document, not the slot');
    }

    public function test_the_irs_settlement_note_never_fetched_is_still_listed_when_the_irs_proof_filled_the_shared_slot(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess();
        $this->robotOutput(['at_irs' => 'ok']);

        $this->import($proposal)->assertExitCode(0);

        $missing = $this->missingAfterImport($proposal);
        $this->assertContains('Nota de liquidação do IRS', $missing);
        $this->assertNotContains('Comprovativo de entrega do IRS', $missing);
        $this->assertNotContains('Declaração de IRS + Nota de Liquidação', $missing);
    }

    public function test_a_shared_slot_with_both_documents_from_the_portal_is_not_listed(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess();
        $this->robotOutput(['at_nao_divida' => 'ok', 'ss_nao_divida' => 'ok']);

        $this->import($proposal)->assertExitCode(0);

        $missing = $this->missingAfterImport($proposal);
        foreach (['Certidão de Não Dívida – AT e Segurança Social', 'Certidão de não dívida (AT)', 'Declaração de não dívida (Segurança Social)'] as $line) {
            $this->assertNotContains($line, $missing);
        }
    }

    public function test_a_hand_upload_in_a_shared_slot_does_not_say_which_half_it_is_so_the_slot_counts_as_filled(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess();
        // the client uploaded one file by hand; the robot then fetched the AT certificate
        $this->handUpload($proposal, 'Certidão de Não Dívida – AT e Segurança Social');
        $this->robotOutput(['at_nao_divida' => 'ok']);

        $this->import($proposal)->assertExitCode(0);

        $missing = $this->missingAfterImport($proposal);
        $this->assertNotContains('Declaração de não dívida (Segurança Social)', $missing, 'the hand-uploaded file may be the Social Security one');
        $this->assertNotContains('Certidão de Não Dívida – AT e Segurança Social', $missing);
    }

    public function test_an_empty_shared_slot_is_still_listed_by_its_title(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess();
        $this->robotOutput(['at_domicilio' => 'ok']);

        $this->import($proposal)->assertExitCode(0);

        $missing = $this->missingAfterImport($proposal);
        $this->assertContains('Certidão de Não Dívida – AT e Segurança Social', $missing);
        $this->assertContains('Declaração de IRS + Nota de Liquidação', $missing);
        $this->assertNotContains('Declaração de não dívida (Segurança Social)', $missing);
    }

    // -- LF-1816: the client's reminder asks for the missing half too ---------

    /**
     * Day 5 of the docs window, the client has submitted part of the set and
     * the robot filed `$docs` (submitted, as when the client asks on the page).
     * Returns the «documentos em falta» list of the reminder the cron sent.
     */
    private function reminderMissingAfterRobot(Proposal $proposal): array
    {
        Notification::fake();
        $this->artisan('reminders:credit-process', ['--proposal' => (string) $proposal->id])->assertExitCode(0);

        // read what the client's email actually carries (the email log keeps no list)
        $sent = [];
        Notification::assertSentOnDemand(\App\Notifications\FundingDocumentsReminderNotification::class,
            function ($notification, $channels, $notifiable) use (&$sent) {
                $sent[] = $notification->toArray($notifiable)['data']['missing_documents'] ?? null;

                return true;
            });
        $this->assertCount(1, $sent, 'exactly one day-5 reminder went out');
        $this->assertIsArray($sent[0], 'the reminder lists the missing documents');
        $this->assertNotEmpty($sent[0], 'a partial set still has documents missing');
        $this->assertSame(array_column($proposal->fresh()->fundingMissingDocumentSlots(true), 'label'), $sent[0],
            'the email lists what the staff panel shows as missing');

        return $sent[0];
    }

    private function partialProcessOnDay5(): Proposal
    {
        // Lisbon noon, far from any midnight/DST edge (as DocsReminderTest)
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-09-24 12:00', Proposal::DOCS_WINDOW_TIMEZONE)
            ->setTimezone(config('app.timezone')));

        return $this->docsPhaseProcess([
            'docs_request_sent_at' => now()->subDays(5),
            'docs_submitted_at'    => now()->subDays(4),
        ]);
    }

    private function submitRobotFiles(Proposal $proposal): void
    {
        Document::where('proposal_id', $proposal->id)->where('origin', PortalRobotImportService::ORIGIN)
            ->whereNull('submitted_at')->update(['submitted_at' => now()]);
    }

    public function test_the_client_reminder_asks_for_the_social_security_declaration_while_only_the_at_one_is_in(): void
    {
        $proposal = $this->partialProcessOnDay5();
        $this->robotOutput(['at_nao_divida' => 'ok']);
        $this->import($proposal)->assertExitCode(0);
        $this->submitRobotFiles($proposal);

        $missing = $this->reminderMissingAfterRobot($proposal);

        $this->assertContains('Declaração de não dívida (Segurança Social)', $missing);
        $this->assertNotContains('Certidão de não dívida (AT)', $missing);
        $this->assertNotContains('Certidão de Não Dívida – AT e Segurança Social', $missing, 'name the missing document, not the half-full slot');
        // the staff panel and its «Lembrar cliente» show the same list
        $this->assertContains('Declaração de não dívida (Segurança Social)',
            array_column($proposal->fresh()->fundingMissingDocumentSlots(true), 'label'));
    }

    public function test_once_the_social_security_declaration_is_in_the_client_reminder_no_longer_asks_for_it(): void
    {
        $proposal = $this->partialProcessOnDay5();
        $this->robotOutput(['at_nao_divida' => 'ok', 'ss_nao_divida' => 'ok']);
        $this->import($proposal)->assertExitCode(0);
        $this->submitRobotFiles($proposal);

        $missing = $this->reminderMissingAfterRobot($proposal);

        foreach (['Declaração de não dívida (Segurança Social)', 'Certidão de não dívida (AT)', 'Certidão de Não Dívida – AT e Segurança Social'] as $line) {
            $this->assertNotContains($line, $missing);
        }
    }

    public function test_a_hand_upload_next_to_the_at_certificate_stops_the_client_reminder_asking_for_the_social_security_one(): void
    {
        $proposal = $this->partialProcessOnDay5();
        $this->robotOutput(['at_nao_divida' => 'ok']);
        $this->import($proposal)->assertExitCode(0);
        $this->submitRobotFiles($proposal);
        // the client then uploads the Social Security declaration by hand into the same slot
        $this->handUpload($proposal, 'Certidão de Não Dívida – AT e Segurança Social');

        $missing = $this->reminderMissingAfterRobot($proposal);

        $this->assertNotContains('Declaração de não dívida (Segurança Social)', $missing);
        $this->assertNotContains('Certidão de Não Dívida – AT e Segurança Social', $missing);
    }

    public function test_a_robot_only_at_half_does_not_block_the_teams_stage_advance(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess();
        $this->robotOutput(['at_nao_divida' => 'ok']);
        $this->import($proposal)->assertExitCode(0);
        // every other slot filled by hand: only the robot's half-full shared slot is left
        foreach ($proposal->fresh()->fundingMissingDocumentSlots(false) as $slot) {
            if (empty($slot['half'])) {
                $this->handUpload($proposal, trim((string) $slot['title']));
            }
        }
        $proposal = $proposal->fresh();
        // the client-facing list still names the Social Security declaration ...
        $this->assertContains('Declaração de não dívida (Segurança Social)',
            array_column($proposal->fundingMissingDocumentSlots(false), 'title'));

        // ... but the team's advance counts whole slots, as before LF-1816
        $state = \App\Services\FundingDocumentRequestService::staffAdvanceState($proposal);
        $this->assertNotNull($state, 'the advance is on offer in «Documentos requisitados»');
        $this->assertArrayNotHasKey('missing', $state, 'no missing-document blocker');
        $this->assertDoesNotMatchRegularExpression('/documentos? obrigatórios? para avançar/', (string) $state['blocker']);
    }

    public function test_the_notification_obeys_the_email_settings_switch(): void
    {
        Notification::fake();
        \App\Models\EmailNotificationSetting::whereHas('notificationType', fn ($q) => $q->where('key', 'funding_portal_documents_obtained'))
            ->update(['is_enabled' => false]);
        $proposal = $this->docsPhaseProcess();
        $this->robotOutput(['at_irs' => 'ok']);

        $this->import($proposal)->assertExitCode(0);

        $this->assertSame(1, Document::where('proposal_id', $proposal->id)->count());
        Notification::assertNothingSent();
    }

    public function test_when_nothing_was_obtained_the_notice_says_so_instead_of_0_documents_obtained(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess();
        $this->robotOutput(['at_irs' => 'login_required', 'ss_nao_divida' => 'login_required']);

        $this->import($proposal);

        Notification::assertSentTo($this->creditManager, FundingPortalDocumentsObtainedNotification::class, function ($n) {
            $array = $n->toArray($this->creditManager);
            $this->assertStringStartsWith('Não foi possível obter documentos do portal para o processo', $array['title']);
            $this->assertSame([], $array['data']['obtained_documents']);
            $html = (string) $n->toMail($this->creditManager)->render();
            $this->assertStringContainsString('Não foi possível obter', $html);
            $this->assertStringContainsString('2 documentos não obtidos', $html);
            $this->assertStringContainsString('Tentativa em:', $html);
            $this->assertStringNotContainsString('Obtidos em:', $html);
            $this->assertStringContainsString('a sessão no portal terminou', $html);
            $this->assertStringNotContainsString('Obtidos automaticamente', $html);
            $this->assertStringNotContainsString('0 documentos', $html);

            return true;
        });
    }

    public function test_a_repeated_import_with_nothing_new_tells_nobody_again(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess();
        $this->robotOutput(['at_irs' => 'ok', 'at_domicilio' => 'ok']);
        $this->import($proposal)->assertExitCode(0);
        Notification::assertSentToTimes($this->creditManager, FundingPortalDocumentsObtainedNotification::class, 1);

        $this->import($proposal)->assertExitCode(0); // the same PDFs: both duplicate

        Notification::assertSentToTimes($this->creditManager, FundingPortalDocumentsObtainedNotification::class, 1);
    }

    public function test_a_caderneta_before_the_property_documents_were_asked_for_says_so(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess(); // property_docs_requested_at is null
        $this->robotOutput(['at_irs' => 'ok', 'at_caderneta' => 'ok']);

        $this->import($proposal)->assertExitCode(0);

        $run = PortalRobotRun::sole();
        $this->assertSame(['filed', 'property_not_requested'], collect($run->documents)->pluck('outcome')->all());
        Notification::assertSentTo($this->creditManager, FundingPortalDocumentsObtainedNotification::class, function ($n) {
            $data = $n->toArray($this->creditManager)['data'];
            $this->assertSame(['Caderneta predial — os documentos do imóvel ainda não foram pedidos'], $data['failed_documents']);

            return true;
        });
    }

    // -- the flag ---------------------------------------------------------------

    public function test_with_the_flag_off_nothing_is_written_and_nobody_is_told(): void
    {
        Notification::fake();
        config(['portal_robot.enabled' => false]);
        $proposal = $this->docsPhaseProcess();
        $this->robotOutput(['at_irs' => 'ok', 'at_domicilio' => 'ok']);

        $this->import($proposal)->assertExitCode(1);
        $this->assertNull(PortalRobotImportService::import($proposal, $this->holder($proposal), $this->dir));
        $this->assertNull((new \App\Jobs\ImportPortalRobotResult($proposal->id, $this->holder($proposal)->id, $this->dir))->handle());

        $this->assertSame(0, Document::count());
        $this->assertSame(0, PortalRobotRun::count());
        Notification::assertNothingSent();
    }

    public function test_the_flag_defaults_to_off(): void
    {
        // the three forms an env var can take (PHPUnit <env> loses to $_SERVER)
        putenv('PORTAL_ROBOT_ENABLED');
        unset($_ENV['PORTAL_ROBOT_ENABLED'], $_SERVER['PORTAL_ROBOT_ENABLED']);
        $this->assertFalse((require base_path('config/portal_robot.php'))['enabled']);

        // an empty value (what docker-compose hands over for an unset var) is off too
        putenv('PORTAL_ROBOT_ENABLED=');
        try {
            $this->assertFalse((require base_path('config/portal_robot.php'))['enabled']);
        } finally {
            putenv('PORTAL_ROBOT_ENABLED');
        }
    }

    // -- access rules (the client page's guards) -----------------------------

    public function test_approved_documentation_refuses_every_analysis_document(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess(['docs_submitted_at' => now()->subDay(), 'docs_approved_at' => now()]);
        $this->robotOutput(['at_irs' => 'ok', 'at_domicilio' => 'ok']);

        $this->import($proposal)->assertExitCode(1);

        $this->assertSame(0, Document::count());
        $run = PortalRobotRun::sole();
        $this->assertSame('refused', $run->status);
        $this->assertSame('approved', $run->refusal);
        $this->assertSame(['refused', 'refused'], collect($run->documents)->pluck('outcome')->all());
        Notification::assertNothingSent();
    }

    public function test_a_closed_process_and_a_pending_rgpd_signature_refuse_too(): void
    {
        Notification::fake();
        $closed = $this->docsPhaseProcess(['stage' => 'Cancelado']);
        $this->robotOutput(['at_irs' => 'ok']);
        $this->import($closed)->assertExitCode(1);
        $this->assertSame('closed', PortalRobotRun::where('proposal_id', $closed->id)->value('refusal'));

        $unsigned = $this->docsPhaseProcess(consentSigned: false);
        $this->import($unsigned)->assertExitCode(1);
        $this->assertSame('rgpd_pending', PortalRobotRun::where('proposal_id', $unsigned->id)->value('refusal'));

        $this->assertSame(0, Document::count());
    }

    public function test_a_withdrawn_consent_writes_nothing_at_all(): void
    {
        $proposal = $this->docsPhaseProcess();
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->update(['rejected_at' => now()]);
        $this->robotOutput(['at_irs' => 'ok']);

        try {
            PortalRobotImportService::import($proposal, $this->holder($proposal), $this->dir);
            $this->fail('expected a refusal');
        } catch (PortalRobotRefused $e) {
            $this->assertSame('rgpd_withdrawn', $e->reason);
        }
        $this->import($proposal)->assertExitCode(1);
        $this->assertSame(0, Document::count());
        $this->assertSame(0, PortalRobotRun::count());
    }

    public function test_a_holder_of_another_process_is_refused(): void
    {
        $proposal = $this->docsPhaseProcess();
        $other = $this->docsPhaseProcess();
        $this->robotOutput(['at_irs' => 'ok']);

        $this->import($proposal, $this->holder($other))->assertExitCode(1);
        $this->assertSame(0, Document::count());
        $this->assertSame(0, PortalRobotRun::count());
    }

    public function test_a_document_the_process_does_not_ask_for_is_not_filed(): void
    {
        Notification::fake();
        // «Crédito Pessoal» asks for the IRS, not for the AT certificates
        $proposal = $this->makeProcess(stage: 'Documentos requisitados', financingType: 'Crédito Pessoal', attributes: ['docs_submitted_at' => null, 'docs_approved_at' => null]);
        $this->robotOutput(['at_irs' => 'ok', 'at_domicilio' => 'ok']);

        $this->import($proposal)->assertExitCode(0);

        $this->assertSame(['filed', 'not_requested'], collect(PortalRobotRun::sole()->documents)->pluck('outcome')->all());
        $this->assertSame(1, Document::count());
    }

    public function test_the_filed_document_is_served_and_removable_by_the_client_link_like_any_upload(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess();
        $this->robotOutput(['at_irs' => 'ok']);
        $this->import($proposal)->assertExitCode(0);
        $doc = Document::sole();

        $response = $this->get(route('public.docs.view', ['token' => $proposal->docs_request_token, 'documentId' => $doc->id]));
        $response->assertOk();
        $this->assertStringStartsWith('%PDF-', $response->streamedContent());

        // another process's link does not see it
        $other = $this->docsPhaseProcess();
        $this->get(route('public.docs.view', ['token' => $other->docs_request_token, 'documentId' => $doc->id]))->assertNotFound();

        // the client can remove it before submitting, as with his own uploads
        $this->delete(route('public.docs.delete', ['token' => $proposal->docs_request_token]), ['document_id' => $doc->id])
            ->assertSessionHasNoErrors();
        $this->assertNull(Document::find($doc->id));
    }

    public function test_the_caderneta_goes_to_the_property_slot_once_the_property_documents_were_asked_for(): void
    {
        Notification::fake();
        $proposal = $this->makeProcess(stage: 'Banco Selecionado', attributes: ['property_docs_requested_at' => now()]);
        $this->robotOutput(['at_caderneta#1' => 'ok', 'at_caderneta#2' => 'ok', 'at_irs' => 'ok']);

        $this->import($proposal)->assertExitCode(0);

        $slot = FundingRequiredDocument::query()->propertySlots()->where('title', 'Caderneta Predial')->first();
        $docs = Document::where('funding_required_document_id', $slot->id)->get();
        $this->assertCount(2, $docs);
        $this->assertSame(['Caderneta predial (1).pdf', 'Caderneta predial (2).pdf'], $docs->pluck('name')->sort()->values()->all());
        // the property section's own rules: shared slot, published at once
        $this->assertNull($docs[0]->account_holder_id);
        $this->assertNotNull($docs[0]->submitted_at);
        $this->assertSame('portal', $docs[0]->origin);
        // the analysis is approved: the IRS is refused
        $this->assertSame(['filed', 'filed', 'refused'], collect(PortalRobotRun::sole()->documents)->pluck('outcome')->all());
    }

    // -- the robot's output is not trusted ---------------------------------------

    public function test_the_same_pdf_imported_twice_is_filed_once(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess();
        $this->robotOutput(['at_irs' => 'ok']);
        $this->import($proposal)->assertExitCode(0);
        $this->import($proposal)->assertExitCode(0);

        $this->assertSame(1, Document::count());
        $this->assertSame('duplicate', PortalRobotRun::orderByDesc('id')->first()->documents[0]['outcome']);
    }

    public function test_a_file_that_is_not_a_pdf_or_does_not_match_its_hash_is_not_filed(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess();
        $this->robotOutput([
            'at_irs'        => ['ok', ['bytes' => '<html>login</html>']],
            'at_domicilio'  => ['ok', ['sha256' => str_repeat('a', 64)]],
        ]);

        $this->import($proposal)->assertExitCode(1);

        $this->assertSame(0, Document::count());
        $this->assertSame(['invalid_file', 'invalid_file'], collect(PortalRobotRun::sole()->documents)->pluck('outcome')->all());
    }

    public function test_a_manifest_pointing_outside_its_folder_is_rejected(): void
    {
        $proposal = $this->docsPhaseProcess();
        $this->robotOutput(['at_irs' => ['ok', ['file' => '../../etc/passwd.pdf']]]);

        $this->import($proposal)->assertExitCode(1);
        $this->assertSame(0, PortalRobotRun::count());

        file_put_contents($this->dir . '/manifest.json', '{"schema":"other"}');
        $this->expectException(\InvalidArgumentException::class);
        PortalRobotImportService::import($proposal, $this->holder($proposal), $this->dir);
    }

    // -- MED-2 (review of #805) -------------------------------------------------

    public function test_a_portal_account_that_is_not_the_holders_files_nothing_and_the_manager_is_told_why(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess();
        $this->robotOutput(['at_irs' => 'ok', 'at_domicilio' => 'ok', 'at_nao_divida' => 'not_available'], portalNif: '123456789');
        $this->import($proposal)->assertExitCode(1);

        $this->assertSame(0, Document::count());
        $run = PortalRobotRun::firstOrFail();
        $this->assertSame('identity_mismatch', $run->refusal);
        $this->assertSame(['identity_mismatch', 'identity_mismatch', 'not_available'], array_column($run->documents, 'outcome'));
        Notification::assertSentTo($this->creditManager, FundingPortalDocumentsObtainedNotification::class, function ($n) {
            $html = (string) $n->toMail($this->creditManager)->render();
            $this->assertStringContainsString('a conta do portal não corresponde ao titular', $html);
            $this->assertStringNotContainsString('123456789', $html);
            $this->assertStringNotContainsString(self::HOLDER_NIF, $html);

            return true;
        });
    }

    public function test_a_manifest_without_the_portal_identity_or_a_holder_without_a_nif_files_nothing(): void
    {
        Notification::fake();
        $proposal = $this->docsPhaseProcess();
        $this->robotOutput(['at_irs' => 'ok'], portalNif: null);
        $this->import($proposal)->assertExitCode(1);
        $this->assertSame(['identity_unknown'], array_column(PortalRobotRun::latest('id')->first()->documents, 'outcome'));

        $other = $this->docsPhaseProcess();
        $this->holder($other)->forceFill(['nif' => '12-34'])->save();
        $this->robotOutput(['at_irs' => 'ok']);
        $this->import($other)->assertExitCode(1);
        $this->assertSame(['identity_unknown'], array_column(PortalRobotRun::latest('id')->first()->documents, 'outcome'));
        $this->assertSame(0, Document::count());
    }
}
