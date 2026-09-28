<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * O inventário de retenção do LF-100135, executável.
 *
 * Três achados do mesmo feitio em dois dias — as FINEs (LF-100183), o BI/CC do
 * formando (LF-100185) e o rascunho da nota aos bancos (LF-100186) — tinham
 * todos a mesma causa: uma tabela nova com dados do cliente entrou no sistema e
 * ninguém foi ver se o expurgo RGPD a alcançava. `grep -c BankFine
 * RgpdConsentWithdrawalService.php` dava 0 e nada no sistema o dizia.
 *
 * Este teste tira a lista do `information_schema` NO MOMENTO EM QUE CORRE, não
 * de uma constante escrita à mão: qualquer tabela nova com ligação a um
 * processo, ou com um identificador/ficheiro de cliente, entra automaticamente
 * na lista e faz este teste FALHAR até alguém a classificar numa das três
 * gavetas abaixo. A classificação é a decisão; o teste só garante que ela é
 * tomada.
 *
 *  - PURGED     — o RgpdConsentWithdrawalService alcança a tabela.
 *  - ALLOWLIST  — não há nada a expurgar (dados do processo/banco/equipa, ou
 *                 outro registo que a retirada por processo não cobre, ou
 *                 retenção legal que se sobrepõe ao Art. 17).
 *  - GAPS       — tabela DO processo que ainda guarda dados do cliente e o
 *                 expurgo não alcança. Cada linha aponta para a decisão que
 *                 falta. Esta gaveta existe para o buraco ficar escrito, não
 *                 para o esconder.
 */
class RgpdRetentionInventoryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Colunas que ligam uma tabela a um processo de crédito.
     */
    private const PROCESS_FOREIGN_KEYS = ['proposal_id', 'funding_proposal_id'];

    /**
     * Colunas que denunciam um identificador ou um ficheiro do cliente. Não é
     * uma heurística de "texto livre" (essa apanharia `months.name`): são
     * colunas que só existem para guardar a pessoa ou os papéis dela.
     *
     * O PREÇO dessa escolha, medido na revisão adversarial de 06/09 com uma
     * tabela-sonda com a forma do `mida_messages` (`conversation_id` +
     * `content`): uma tabela que guarda dados do cliente em TEXTO LIVRE, sem
     * `proposal_id` e sem nenhuma destas colunas, entra no sistema sem fazer
     * este teste falhar. É o caso real do `mida_messages`/`mida_conversations`
     * (a resposta da Mida repete as notas do processo) e do `lead_activities`.
     * Está no LF-1158 para a L&F decidir; até lá, esta rede apanha tabelas
     * ligadas ao processo e ficheiros — não conversas.
     */
    private const CLIENT_COLUMNS = [
        'nif', 'client_nif', 'taxpayer_number', 'iban', 'client_email', 'client_name',
        'holder_name', 'path', 'stored_path', 'file_path', 'attachments',
        'insurance_pdf_path', 'original_name', 'original_filename',
    ];

    /**
     * Tabelas que o expurgo alcança => marca no código que o prova. Apagar a
     * chamada faz este teste ficar vermelho, além do teste próprio de cada uma.
     */
    private const PURGED = [
        'account_holders'           => 'AccountHolder::where',
        'bank_fines'                => 'BankFine::where',
        'bank_send_drafts'          => 'BankSendDraft::where',
        'documents'                 => 'Document::where',
        'fine_extractions'          => 'FineExtraction::where',
        'funding_simulation_maps'   => "'funding_simulation_maps'",
        'marketing_consents'        => 'MarketingConsent::query',
        'notifications'             => "'notifications'",
        'process_notes'             => "'process_notes'",
        'proposal_email_logs'       => "'proposal_email_logs'",
        'proposal_rgpd_consents'    => 'ProposalRgpdConsent::where',
        'proposal_status_histories' => "'proposal_status_histories'",
        'scheduled_bank_sends'      => 'ScheduledBankSend::where',
        'whatsapp_messages'         => "'whatsapp_messages'",
    ];

    /**
     * Ficheiros no disco que vivem fora de qualquer tabela e que o expurgo
     * apaga por diretoria. Sem esta lista, apagar uma destas chamadas não
     * mexia em nenhuma tabela e passava despercebido ao inventário.
     */
    private const FILE_PURGES = [
        'anexos de email aos bancos'     => 'purgeBankEmailAttachments',
        'simulação de seguro do relatório' => 'purgeClientReportInsurance',
        'FINEs (submetidas e analisadas)' => 'ProcessManagementController::purgeFines',
    ];

    /**
     * Os passos que a transação do `withdraw()` tem de chamar.
     *
     * O marcador de cada tabela (::PURGED) é uma procura de texto no ficheiro
     * INTEIRO — continua a encontrar `BankFine::where` dentro de um
     * `purgeFines()` que já ninguém invoca. Mutação verificada na revisão
     * adversarial de 06/09: apagar a linha `self::purgeFines($proposal);` da
     * transação deixava este inventário VERDE (só o RgpdFinePurgeTest a
     * apanhava). Esta lista fecha essa porta: o passo tem de existir E de ser
     * chamado de dentro da transação.
     */
    private const WITHDRAWAL_STEPS = [
        'deleteMarketingConsents',
        'anonymiseAllConsents',
        'anonymiseEmailLogs',
        'anonymiseAccountHolders',
        'purgeDocuments',
        'purgeFines',
        'deleteBankSendDrafts',
        'anonymiseProcessNotes',
        'anonymiseStatusHistories',
        'deleteSimulationMaps',
        'deleteStaffNotifications',
        'anonymiseWhatsAppMessages',
    ];

    /** Tabela => porquê não há nada a expurgar (uma linha). */
    private const ALLOWLIST = [
        // --- ligadas ao processo, sem dados do titular ---
        'proposal_bank_managers'  => 'contacto profissional do gestor DO BANCO, não do titular',
        'proposal_bank_responses' => 'só banco + datas de resposta; nenhum dado da pessoa',
        // --- retenção legal que se sobrepõe ao Art. 17 ---
        'fundings'                => 'crédito concretizado: withdraw() devolve BLOCKED_FUNDING e não expurga nada (AML 7a / fiscal 10a)',
        'commission_policies'     => 'base de comissões sobre apólices concretizadas — retenção fiscal',
        'commission_receipts'     => 'recibo de comissão do consultor (documento interno/fiscal)',
        'rvs_snapshot_receipts'   => 'importação de recibos da RVS (apólices concretizadas) — retenção fiscal',
        // --- outro setor: a retirada de consentimento é por processo de CRÉDITO ---
        'insurance_proposals'     => 'proposta do setor Seguros; uma proposta pertence a um setor só — retenção dos seguros é o LF-100135',
        'insured_people'          => 'pessoa segura de uma proposta de seguro (setor Seguros) — LF-100135',
        'policyholders'           => 'tomador de uma proposta de seguro (setor Seguros) — LF-100135',
        'policies'                => 'apólice = contrato concretizado (setor Seguros), retenção 10 anos',
        'reminder_logs'           => 'ledger de lembretes chaveado por NIF de apólice, sem ligação a um processo de crédito — LF-100135',
        'real_estate_rgpd_consents' => 'consentimento de um processo IMOBILIÁRIO (outro setor); a retirada do crédito não o alcança — retenção do imobiliário é o LF-100135',
        // --- outro registo, fora do processo ---
        'academy_candidates'      => 'candidato da academia, não titular de um processo — LF-100185 / LF-100129',
        'business_partners'       => 'parceiro de negócio (entidade), não titular',
        'users'                   => 'colaboradores da L&F, não clientes',
        'consultant_contracts'    => 'contrato do próprio consultor (colaborador), não de um cliente',
        // --- nada de cliente, apanhadas pela heurística de ficheiro ---
        'academy_module_videos'   => 'vídeo de formação interno',
        'house_images'            => 'fotografias de imóveis',
        'manual_images'           => 'imagens do manual do utilizador',
        'real_estate_statistics'  => 'imagens/números do site imobiliário',
        'vouchers'                => 'vouchers atribuídos a colaboradores',
    ];

    /**
     * Tabela DO processo que ainda guarda dados do cliente depois da retirada.
     * Cada uma tem de dizer o quê e para onde vai a decisão.
     */
    private const GAPS = [
        'funding_proposals'       => 'a coluna `notes` (texto livre da equipa sobre o processo) não é expurgada — decisão no LF-100135',
        'proposal_client_reports' => 'o PDF da simulação já é expurgado (LF-1146), mas `body` e `ai_draft` — o relatório que a GC escreve sobre o cliente — não',
        'leads'                   => 'o lead que originou o processo mantém nome/email/telefone/notas; registo próprio de CRM, decisão no LF-100135',
    ];

    /**
     * O inventário: toda a tabela ligada a um processo, ou com um
     * identificador/ficheiro de cliente, está classificada.
     */
    public function test_every_table_reachable_from_a_process_is_classified(): void
    {
        $unclassified = [];
        $classified = self::PURGED + self::ALLOWLIST + self::GAPS;

        foreach ($this->inventory() as $table => $columns) {
            if (! array_key_exists($table, $classified)) {
                $unclassified[$table] = implode(', ', $columns);
            }
        }

        $this->assertSame(
            [],
            $unclassified,
            "Tabela(s) por classificar no inventário de retenção RGPD (LF-100135).\n"
            . "Cada uma tem uma ligação a um processo ou uma coluna com identificador/ficheiro do cliente.\n"
            . "Decidir e acrescentar a RgpdRetentionInventoryTest::PURGED, ::ALLOWLIST ou ::GAPS:\n"
            . json_encode($unclassified, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
        );
    }

    /**
     * A classificação também não pode apodrecer: uma tabela que já não existe
     * (renomeada, removida) deixa uma entrada a mentir no inventário.
     */
    public function test_the_inventory_has_no_entries_for_tables_that_no_longer_exist(): void
    {
        $existing = array_keys($this->allTables());

        foreach ([self::PURGED, self::ALLOWLIST, self::GAPS] as $bucket) {
            foreach (array_keys($bucket) as $table) {
                $this->assertContains(
                    $table,
                    $existing,
                    "O inventário classifica `{$table}`, que já não existe na base de dados.",
                );
            }
        }
    }

    /**
     * E cada tabela dada como expurgada tem mesmo de ser tocada pelo serviço.
     * É a rede contra a mutação óbvia: apagar a chamada de expurgo e ver a
     * suite passar à mesma.
     */
    public function test_each_purged_table_is_actually_reached_by_the_service(): void
    {
        $source = file_get_contents(app_path('Services/RgpdConsentWithdrawalService.php'));

        foreach (self::PURGED as $table => $marker) {
            $this->assertStringContainsString(
                $marker,
                $source,
                "O inventário diz que `{$table}` é expurgada, mas o RgpdConsentWithdrawalService já não a toca ({$marker}).",
            );
        }

        foreach (self::FILE_PURGES as $what => $marker) {
            $this->assertStringContainsString(
                $marker,
                $source,
                "O expurgo dos ficheiros no disco ({$what}) deixou de ser chamado pela retirada de consentimento.",
            );
        }
    }

    /**
     * E tocada de DENTRO da transação da retirada. O teste acima é um `strpos`
     * no ficheiro todo: um método de expurgo que ninguém chama continua a
     * conter o seu marcador. Aqui olha-se só para o corpo da transação.
     */
    public function test_every_purge_step_is_called_inside_the_withdrawal_transaction(): void
    {
        $source = file_get_contents(app_path('Services/RgpdConsentWithdrawalService.php'));

        $start = strpos($source, 'DB::transaction(');
        $this->assertNotFalse($start, 'o withdraw() já não corre dentro de uma transação.');

        $end = strpos($source, "\n        });", $start);
        $this->assertNotFalse($end, 'não foi possível delimitar o corpo da transação do withdraw().');

        $body = substr($source, $start, $end - $start);

        foreach (self::WITHDRAWAL_STEPS as $step) {
            $this->assertStringContainsString(
                "self::{$step}(",
                $body,
                "O passo `{$step}()` deixou de ser chamado dentro da transação da retirada de consentimento.",
            );
        }
    }

    /**
     * Cada gaveta com um motivo escrito — uma entrada vazia é uma classificação
     * que ninguém pensou.
     */
    public function test_every_allowlisted_or_deferred_table_carries_a_reason(): void
    {
        foreach ([self::ALLOWLIST, self::GAPS] as $bucket) {
            foreach ($bucket as $table => $reason) {
                $this->assertNotSame('', trim((string) $reason), "`{$table}` está classificada sem motivo.");
            }
        }
    }

    /**
     * @return array<string, array<int, string>> tabela => colunas que a fizeram entrar
     */
    private function inventory(): array
    {
        $inventory = [];

        foreach ($this->allTables() as $table => $columns) {
            $hit = array_values(array_intersect(
                $columns,
                array_merge(self::PROCESS_FOREIGN_KEYS, self::CLIENT_COLUMNS)
            ));

            if ($hit !== []) {
                $inventory[$table] = $hit;
            }
        }

        return $inventory;
    }

    /**
     * O esquema real, lido no momento em que o teste corre.
     *
     * @return array<string, array<int, string>>
     */
    private function allTables(): array
    {
        $rows = DB::select(
            'SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = ?',
            [DB::connection()->getDatabaseName()]
        );

        $tables = [];
        foreach ($rows as $row) {
            $tables[$row->t][] = $row->c;
        }

        // Tabelas de infraestrutura do Laravel: não são dados de negócio e a
        // heurística apanharia `jobs`/`cache` por acaso.
        unset(
            $tables['migrations'], $tables['jobs'], $tables['job_batches'], $tables['failed_jobs'],
            $tables['cache'], $tables['cache_locks'], $tables['sessions'], $tables['password_reset_tokens'],
            $tables['personal_access_tokens'], $tables['telescope_entries'], $tables['pulse_entries'],
        );

        ksort($tables);

        return $tables;
    }
}
