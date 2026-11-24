<?php

namespace Tests\Feature;

use App\Models\EmailAiSummary;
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
     * `proposal_id` e sem nenhuma destas colunas, passava por esta rede. Desde
     * o LF-100199 há uma segunda: test_every_free_text_column_is_classified,
     * por TIPO de coluna (texto e JSON), que é onde essas tabelas caem.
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
        'rgpd_withdrawal_erasures' => "DB::table('rgpd_withdrawal_erasures')->where('proposal_id', \$proposal->id)->delete();",
        'mida_message_fragments' => 'MidaFragmentStore::class',
        'account_holders' => 'AccountHolder::where',
        'bank_fines' => 'BankFine::where',
        'bank_send_drafts' => 'BankSendDraft::where',
        // LF-1712: entradas de agenda ligadas ao processo e às leads que o originaram.
        'agenda_entries' => "\$p->where('subject_type', 'processo')->where('subject_id', \$proposal->id)",
        'documents' => 'Document::where',
        // LF-1101: os pedidos «Outros documentos» de um processo (proposal_id).
        'funding_required_documents' => "FundingRequiredDocument::where('proposal_id', \$proposal->id)",
        'fine_extractions' => 'FineExtraction::where',
        'funding_proposals' => "DB::table('funding_proposals')",
        'funding_simulation_maps' => "DB::table('funding_simulation_maps')->where('proposal_id', \$proposal->id)->delete();",
        // LF-1560 — auditoria do robô dos portais (ids, estados, hashes dos PDFs).
        'portal_robot_runs' => "DB::table('portal_robot_runs')->where('proposal_id', \$proposal->id)->delete();",
        // LF-101089 — as chamadas da Mida ao telefone (conversa cifrada, titular verificado).
        'mida_phone_calls' => "DB::table('mida_phone_calls')->where('proposal_id', \$proposal->id)->delete();",
        // LF-1560 fatia 2 — sessões de login transmitido (ids, portal, estados, códigos).
        'portal_robot_sessions' => "DB::table('portal_robot_sessions')->where('proposal_id', \$proposal->id)->delete();",
        'lead_activities' => "DB::table('lead_activities')",
        'lead_credit_simulations' => "DB::table('lead_credit_simulations')",
        'leads' => "DB::table('leads')",
        'marketing_consents' => 'MarketingConsent::query',
        'mida_conversations' => 'MidaConversation::whereIn',
        'lead_people' => "DB::table('lead_people')",
        'mida_messages' => 'MidaMessage::whereIn',
        // LF-1661 — anexos do chat da Mida: o CC ligado a um titular do processo e
        // os ficheiros das mensagens do plano (applyMidaPurgePlan, o caminho da
        // retirada e da eliminação).
        // Fora do expurgo: com a conversa (MidaConversation::booted), aos 30 dias
        // (mida:purge-attachments) e com a conta (User::deleting).
        'mida_attachments' => 'MidaAttachmentStore::purgeForProposal($proposalId);',
        'mida_memories' => "DB::table('mida_memories')",
        'notifications' => "'notifications'",
        'simulations' => "DB::table('simulations')->whereIn('id'",
        'process_notes' => "DB::table('process_notes')->where('proposal_id', \$proposal->id)->update([",
        'proposal_client_reports' => 'ProposalClientReport::where',
        'proposal_email_logs' => "'proposal_email_logs'",
        'proposal_rgpd_consents' => 'ProposalRgpdConsent::where',
        'proposal_status_histories' => "'proposal_status_histories'",
        'proposals' => "DB::table('proposals')",
        'real_estate_leads' => "DB::table('real_estate_leads')",
        'scheduled_bank_sends' => 'ScheduledBankSend::where',
        'support_tickets' => "SupportTicket::whereIn('id',\$ids)->update([",
        'support_ticket_comments' => "SupportTicketComment::whereIn('support_ticket_id',\$ids)",
        'whatsapp_messages' => "'whatsapp_messages'",
        'whatsapp_unmatched_messages' => "DB::table('whatsapp_unmatched_messages')",
        // LF-100372 / LF-100393 — email dos processos, anexos e resumos por IA.
        'process_emails' => "DB::table('process_emails')",
        'process_email_attachments' => "DB::table('process_email_attachments')",
        'process_email_summaries' => "DB::table('process_email_summaries')->where('proposal_id', \$proposal->id)->delete();",
        'email_ai_summaries' => '\\App\\Models\\EmailAiSummary::purgeProposal((int) $proposal->id);',
        'email_ai_summary_sources' => '\\App\\Models\\EmailAiSummary::purgeProposal((int) $proposal->id);',
        // LF-1459 — email ao cliente a partir do processo (purgeFor, chamado por purgeDocuments).
        'process_client_emails' => 'ProcessClientEmailService::purgeFor($proposal)',
        'process_client_email_links' => 'ProcessClientEmailService::purgeFor($proposal)',
        'process_client_email_attachments' => 'ProcessClientEmailService::purgeFor($proposal)',
        // LF-100455 — derivados de resumos de emails: retirada de um processo
        // apaga o summary inteiro e todos os seus links, incluindo summaries
        // mistos; summaries independentes ficam intactos.
        'email_ai_summaries' => 'EmailAiSummary::purgeProposal',
        'email_ai_summary_sources' => 'EmailAiSummary::purgeProposal',
        // LF-100456 — a triagem dos emails perdidos: na retirada
        // (purgeProcessEmails) a sugestão perde o processo e fica `none`.
        'process_email_suggestions' => 'ProcessEmailSuggestion::forgetProposal(',
    ];

    /**
     * Ficheiros no disco que vivem fora de qualquer tabela e que o expurgo
     * apaga por diretoria. Sem esta lista, apagar uma destas chamadas não
     * mexia em nenhuma tabela e passava despercebido ao inventário.
     */
    private const FILE_PURGES = [
        'anexos de email aos bancos' => 'purgeBankEmailAttachments',
        'simulação de seguro do relatório' => 'purgeClientReportInsurance',
        'FINEs (submetidas e analisadas)' => 'ProcessManagementController::purgeFines',
        'anexos dos emails dos processos' => 'AttachmentStore::purgeFilesFor',
        'anexos carregados nos emails ao cliente (LF-1459)' => 'ProcessClientEmailService::purgeFor($proposal)',
        'ficheiros da conversa WhatsApp (LF-100371)' => 'WhatsAppMediaService::purgeFilesFor((int) $proposal->id)',
        'anexos do chat da Mida nas mensagens do processo (LF-1661)' => "MidaAttachmentStore::purgeForMessages(\$plan['message_ids']);",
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
        'deleteAgendaEntries',
        'purgeClientReport',
        'anonymiseProcessFreeText',
        'anonymiseOriginatingLeads',
        'anonymiseProcessNotes',
        'anonymiseStatusHistories',
        'deleteSimulationMaps',
        'deletePortalRobotRuns',
        'deleteMidaPhoneCalls',
        'anonymiseSupportTickets',
        'deleteStaffNotifications',
        'anonymiseWhatsAppMessages',
        'purgeProcessEmails',
    ];

    /**
     * Tabelas que ainda NÃO existem nesta base de dados mas cuja classificação
     * já está escrita, para o inventário não chegar tarde.
     *
     * Vazia desde a reconciliação com o main (28/09): a única que aqui esteve,
     * `lead_people` (#286, LF-1137), já existe e é verificada como as outras —
     * o teste do fundo desta classe obriga a tirá-la daqui no dia em que aparece.
     */
    private const PENDING_TABLES = [];

    /** Tabela => porquê não há nada a expurgar (uma linha). */
    private const ALLOWLIST = [
        'mida_email_source_lifecycles' => 'durable email-source revision metadata without email content; rejects stale writers',
        'mida_email_fragment_sources' => 'email provenance links only, deleted explicitly with dependent fragments',
        'mida_process_lifecycles' => 'durable revocation/version metadata and SHA-256 hashes of randomized encrypted receipts (revoked_receipts), without customer text/query/name/value; retained to reject stale writers and late provider turns (policy: ProjectsTasks LF-100444)',
        'mida_memory_lifecycles' => 'durable memory source revocation/version metadata without private key/value; retained to reject stale writers (policy: ProjectsTasks LF-100444)',
        'mida_write_action_targets' => 'index of the process/lead/real-estate process ids each mida_write_actions row touches (ids only); deleted with its action (MidaWriteGate::deleteActions: conversation delete, process/lead withdrawal, real-estate purge LF-1913) and by mida:prune-write-actions when orphaned',
        'mida_write_actions' =>'write-confirmation gate: APP_KEY-keyed HMACs of tool+arguments, of the preview, of the rendered action block and of the post-write state, a short reference, process/lead ids and timestamps, never arguments or customer text; deleted with the conversation (model event), by MidaFragmentStore::purge for the process and by purgeLeadEvidence for the lead; mida:prune-write-actions (daily) deletes unconsumed rows one day after their 10-minute expiry and rows whose conversation or user is gone; consumed rows live as long as their conversation',
        // LF-100443: conhecimento interno partilhado, sem documentos de clientes/processos.
        'mida_internal_documents' => 'PDFs de conhecimento interno partilhado; path privado sem associacao a um processo, nao destinado a documentos de clientes',

        // --- ligadas ao processo, sem dados do titular ---
        'mida_message_proposals' => 'metadados de proveniência mensagem→processo, sem texto do cliente; links mantidos até o expurgo completo terminar, depois apagados explicitamente',
        'proposal_bank_managers' => 'contacto profissional do gestor DO BANCO, não do titular',
        'proposal_bank_responses' => 'só banco + datas de resposta; nenhum dado da pessoa',
        // --- retenção legal que se sobrepõe ao Art. 17 ---
        'fundings' => 'crédito concretizado: withdraw() faz a retirada PARCIAL (LF-252: marketing, WhatsApp e Mida param) e não expurga nada (AML 7a / fiscal 10a)',
        // LF-252 — o registo das retiradas que não apagam o processo.
        'rgpd_withdrawal_requests' => 'registo das retiradas parciais (crédito escriturado) e do imobiliário: só ids, o tipo, a lista do que parou e datas; nenhum dado da pessoa. É a prova do pedido e o que mantém a Mida/WhatsApp/marketing parados',
        'commission_policies' => 'base de comissões sobre apólices concretizadas — retenção fiscal',
        'commission_receipts' => 'recibo de comissão do consultor (documento interno/fiscal)',
        // LF-1656 — o pacote mensal para a contabilidade: faturas, recibos e
        // extratos da EMPRESA (ficheiro cifrado, nome original, entidade/NIF e
        // número lidos pela IA), sem ligação a um processo de crédito. Retenção
        // fiscal de 10 anos (art. 123.º CIRC, art. 52.º CIVA —
        // AccountingDocument::RETENTION_YEARS); sem expurgo automático.
        // LF-1657 — mais os anexos de faturação captados das caixas de email
        // de quem tem a Contabilidade (email_from/email_subject/email_message_id:
        // de onde veio a fatura). Os que a IA ou ela põem de fora perdem o
        // ficheiro e todos esses campos (AccountingEmailCapture::forget).
        'accounting_documents' => 'documentos de contabilidade da empresa (faturas, recibos, extratos; LF-1657: também captados das caixas de email, com remetente/assunto/Message-ID, que saem quando o documento é rejeitado ou descartado) — retenção fiscal 10 anos (AccountingDocument::RETENTION_YEARS), sem expurgo automático — LF-1656',
        'rvs_snapshot_receipts' => 'importação de recibos da RVS (apólices concretizadas) — retenção fiscal',
        // --- outro setor: a retirada de consentimento é por processo de CRÉDITO ---
        'insurance_proposals' => 'proposta do setor Seguros; uma proposta pertence a um setor só — retenção dos seguros é o LF-100135',
        'insured_people' => 'pessoa segura de uma proposta de seguro (setor Seguros) — LF-100135',
        'policyholders' => 'tomador de uma proposta de seguro (setor Seguros) — LF-100135',
        'policies' => 'apólice = contrato concretizado (setor Seguros), retenção 10 anos',
        'reminder_logs' => 'ledger de lembretes chaveado por NIF de apólice, sem ligação a um processo de crédito — LF-100135',
        'real_estate_rgpd_consents' => 'consentimento de um processo IMOBILIÁRIO (outro setor); a retirada do crédito não o alcança — retenção do imobiliário é o LF-100135',
        // LF-1113 fase 1b — consentimento por pessoa e auditoria das correções nas propostas de SEGURO.
        'insurance_rgpd_consents' => 'seguro: a retirada do crédito não o alcança; retenção do seguro é decisão à parte (LF-1113 P3 / LF-100135)',
        'insurance_person_edits' => 'seguro: a retirada do crédito não o alcança; guarda o valor antigo e o novo do nome / data de nascimento corrigidos, retenção do seguro é decisão à parte (LF-1113 P3 / LF-100135)',
        // --- outro registo, fora do processo ---
        'academy_candidates'      => 'candidato da academia, não titular de um processo — LF-100185 / LF-100129; os documentos do candidato não inscrito (currículo, cópia do CC, certidões: linhas em `documents` com `candidate_id`) são apagados pelo `academy:purge-candidate-cvs` ao fim da janela — LF-319 / LF-100803; os de um candidato com formando ficam (pergunta 1 do LF-100803)',

        'academy_consultant_contracts' => 'contrato de consultor de um formando da Academia, não titular de um processo de crédito; a cópia do BI/CC apaga-se na decisão ou pelo `academy:purge-contract-id-documents` — LF-100185 (o resto do contrato: LF-1159)',
        'business_partners' => 'parceiro de negócio (entidade), não titular',
        'users' => 'colaboradores da L&F, não clientes',
        // LF-100455 — marcador de última visita da própria colaboradora;
        // metadata operacional, sem corpo de cliente e sem TTL adicional.
        'email_mailbox_visits' => 'metadata operacional da colaboradora (user_id/visited_at), equivalente a estado da caixa; não é dado do titular nem cópia de emails',
        'consultant_contracts' => 'contrato do próprio consultor (colaborador), não de um cliente',
        // --- nada de cliente, apanhadas pela heurística de ficheiro ---
        'academy_module_videos' => 'vídeo de formação interno',
        'house_images' => 'fotografias de imóveis',
        'manual_images' => 'imagens do manual do utilizador',
        'real_estate_statistics' => 'imagens/números do site imobiliário',
        'vouchers' => 'vouchers atribuídos a colaboradores',
    ];

    /**
     * Tabela DO processo que ainda guarda dados do cliente depois da retirada.
     * Cada uma tem de dizer o quê e para onde vai a decisão.
     */
    private const GAPS = [
        // As três lacunas do #291 fecharam no LF-1158 (`funding_proposals.notes`,
        // o texto do relatório ao cliente e a lead de origem). A que a rede
        // varchar trouxe à superfície, `credit_simulation_leads`, fechou com o
        // #286 (LF-1137): a tabela desapareceu e as leads do simulador vivem no
        // Centro de Leads — `leads`, `lead_people` e `lead_credit_simulations`,
        // que o anonymiseOriginatingLeads() alcança quando a lead originou o
        // processo. Vazia na reconciliação com o main de 28/09.
    ];

    /**
     * LF-100199 — a segunda rede, por TIPO de coluna.
     *
     * A primeira (PROCESS_FOREIGN_KEYS + CLIENT_COLUMNS) procura ligações a um
     * processo e colunas de identificadores/ficheiros. Não vê texto livre sem
     * chave para o processo: foi assim que as conversas da Mida, a linha do
     * tempo das leads, a justificação de rejeição de cada documento e a nota de
     * devolução da documentação escaparam. Esta procura TODAS as colunas de
     * texto e JSON. Uma coluna nova desse tipo faz o teste falhar até ser
     * classificada: coluna a coluna nas tabelas que o expurgo alcança (porque
     * uma tabela expurgada pode ter uma coluna esquecida — foi o caso do
     * `documents.review_note`), tabela a tabela nas que não guardam dados de um
     * titular.
     */
    private const FREE_TEXT_TYPES = ['tinytext', 'text', 'mediumtext', 'longtext', 'json', 'varchar', 'char'];

    private const PURGED_TEXT = 'expurgada';

    /** `tabela.coluna` => o que lhe acontece na retirada de consentimento. */
    private const FREE_TEXT_COLUMNS = [
        'rgpd_withdrawal_erasures.mida_plan' => 'apenas IDs técnicos de descoberta; linha apagada depois de toda a limpeza, incluindo logs tardios',
        'mida_messages.content_format' => 'mantida: discriminador técnico legacy/fragments, sem conteúdo do titular',
        'mida_message_fragments.content' => 'expurgada: MidaFragmentStore::purge e MidaEmailLifecycle::purgeFragment passam o conteúdo a NULL',
        'mida_message_fragments.state' => 'mantida: estado técnico active/purged, sem texto do titular; o expurgo marca purged',
        'bank_send_drafts.document_ids' => 'linha apagada (deleteBankSendDrafts)',
        // LF-1712 — agenda de trabalho: nas entradas de um processo de crédito (e das leads que o originaram) a linha é apagada na retirada.
        'agenda_entries.title' => 'linha apagada (deleteAgendaEntries) nas entradas de um processo ou da lead que o originou; título curto escrito pela equipa, sem campo de notas',
        'agenda_entries.location' => 'linha apagada (deleteAgendaEntries) nas entradas de um processo ou da lead que o originou; local do compromisso (ex.: cartório)',
        'agenda_entries.type' => 'mantida: tipo técnico (reuniao, chamada, …), sem dados do titular',
        'agenda_entries.subject_type' => 'mantida: chave técnica do registo ligado (lead, processo, imovel)',
        'agenda_entries.source' => 'mantida: origem técnica (manual, mida, sistema)',
        'agenda_entries.status' => 'mantida: estado técnico (proposta, confirmada, feita, cancelada)',
        'bank_send_drafts.note' => 'linha apagada (deleteBankSendDrafts)',
        'bank_send_drafts.recipients' => 'linha apagada (deleteBankSendDrafts)',
        'documents.review_note' => self::PURGED_TEXT.' (purgeDocuments)',
        // LF-1101 — a lista de documentos pedidos: as linhas dos tipos são
        // referência; as de um processo têm o título escrito pela gestora.
        'funding_required_documents.title' => self::PURGED_TEXT.' (purgeDocuments) nas linhas de um processo (pedidos «Outros documentos»); nas da lista dos tipos é texto de referência',
        'funding_required_documents.subtitle' => self::PURGED_TEXT.' (purgeDocuments) nas linhas de um processo; nas da lista dos tipos é texto de referência',
        'funding_required_documents.financing_type' => 'mantida: o tipo de financiamento (ou o marcador #processo), sem dados do titular',
        'funding_required_documents.kind' => 'mantida: discriminador técnico (cc, imovel, extra), sem dados do titular',
        // LF-1792 — o formulário que a gestora anexa a um pedido «Outros documentos» (pode vir preenchido com dados do cliente).
        'funding_required_documents.template_path' => 'expurgada (purgeDocuments): o ficheiro é apagado do disco e o caminho anulado',
        'funding_required_documents.template_name' => 'expurgada (purgeDocuments): o nome original do ficheiro, anulado',
        'fine_extractions.confidence' => self::PURGED_TEXT.' (purgeFines)',
        'fine_extractions.error_message' => self::PURGED_TEXT.' (purgeFines)',
        'fine_extractions.extracted' => self::PURGED_TEXT.' (purgeFines)',
        'fine_extractions.mapped' => self::PURGED_TEXT.' (purgeFines)',
        'fine_extractions.raw_response' => self::PURGED_TEXT.' (purgeFines)',
        'fine_extractions.scenarios' => self::PURGED_TEXT.' (purgeFines)',
        'funding_proposals.notes' => self::PURGED_TEXT.' (anonymiseProcessFreeText)',
        // LF-1494: the company a «Crédito Empresarial (Hipotecário)» process is for. A company's name/NIF/email are not a natural
        // person's data in themselves, but on a small company the email is often the managing partner's own address and the name
        // can carry a surname: the withdrawal purges the three (name → placeholder, NIF/email → null), with the account holders.
        'funding_proposals.company_name' => self::PURGED_TEXT.' (anonymiseAccountHolders)',
        'funding_proposals.company_nif' => self::PURGED_TEXT.' (anonymiseAccountHolders)',
        'funding_proposals.company_email' => self::PURGED_TEXT.' (anonymiseAccountHolders)',
        'lead_activities.meta' => 'mantida SEM as chaves da pessoa: saem birth_date_1/2 e submitted_contacts das submissões do simulador (anonymiseOriginatingLeads, LEAD_ACTIVITY_PERSONAL_META_KEYS); ficam estados, origem, ids/nomes da equipa, montantes e número da proposta',
        'mida_memories.value' => 'linha apagada (deleteMidaMemories) quando cita o número do processo, ou o nome completo de um titular nas memórias de quem teve conversas do processo',
        'mida_memories.key' => 'linha apagada com o value (deleteMidaMemories)',
        'mida_memories.source' => 'linha apagada com o value (deleteMidaMemories)',
        'lead_activities.note' => self::PURGED_TEXT.' (anonymiseOriginatingLeads)',
        'leads.notes' => self::PURGED_TEXT.' (anonymiseOriginatingLeads)',
        'marketing_consents.consent_text' => 'linha apagada (deleteMarketingConsents)',
        'mida_messages.content' => self::PURGED_TEXT.' (purgeMidaMessages)',
        // LF-1661 — anexos do chat da Mida: a linha inteira sai (ficheiro primeiro).
        'mida_attachments.original_name' => 'linha apagada (MidaAttachmentStore::purge, via applyMidaPurgePlan); cifrada; um delete de disco recusado deixa-a «Removido»',
        'mida_attachments.extracted_text' => 'linha apagada (MidaAttachmentStore::purge); cifrada; um delete de disco recusado passa-a a NULL',
        'mida_attachments.path' => 'linha apagada com o ficheiro; caminho aleatório sem nome do cliente, fica só se o disco recusar o delete (nova tentativa diária)',
        'mida_attachments.sha256' => 'linha apagada com o ficheiro (impressão digital do documento)',
        'mida_attachments.mime' => 'mantida até a linha sair: tipo técnico (PDF/JPEG/PNG)',
        'mida_attachments.detected_type' => 'mantida até a linha sair: tipo provável enumerado, sem texto do cliente',
        'mida_messages.tool_calls' => self::PURGED_TEXT.' (purgeMidaMessages)',
        'simulations.simulation_type' => 'linha apagada quando ligada à lead de origem (anonymiseOriginatingLeads, como o LeadController::purgeLinkedSimulations)',
        'simulations.email' => 'linha apagada quando ligada à lead de origem (anonymiseOriginatingLeads, como o LeadController::purgeLinkedSimulations)',
        'simulations.phone' => 'linha apagada quando ligada à lead de origem (anonymiseOriginatingLeads, como o LeadController::purgeLinkedSimulations)',
        'simulations.form_data' => 'linha apagada quando ligada à lead de origem (anonymiseOriginatingLeads, como o LeadController::purgeLinkedSimulations)',
        'simulations.api_response' => 'linha apagada quando ligada à lead de origem (anonymiseOriginatingLeads, como o LeadController::purgeLinkedSimulations)',
        'simulations.capital' => 'linha apagada quando ligada à lead de origem (anonymiseOriginatingLeads, como o LeadController::purgeLinkedSimulations)',
        'simulations.deadline' => 'linha apagada quando ligada à lead de origem (anonymiseOriginatingLeads, como o LeadController::purgeLinkedSimulations)',
        'simulations.public_token' => 'linha apagada quando ligada à lead de origem (anonymiseOriginatingLeads, como o LeadController::purgeLinkedSimulations)',
        'notifications.data' => 'linha apagada (deleteStaffNotifications: as do processo; anonymiseOriginatingLeads: as da lead de origem e das simulações dela)',
        'process_notes.delivery_channels' => 'mantida: por que canal a nota foi entregue (email/app)',
        'process_notes.note' => self::PURGED_TEXT.' (anonymiseProcessNotes)',
        'proposal_client_reports.ai_draft' => self::PURGED_TEXT.' (purgeClientReport)',
        'proposal_client_reports.ai_draft_recommendation' => self::PURGED_TEXT.' (purgeClientReport)',
        'proposal_client_reports.body' => self::PURGED_TEXT.' (purgeClientReport)',
        'proposal_email_logs.context' => self::PURGED_TEXT.' (anonymiseEmailLogs: só as chaves de EMAIL_LOG_KEEP_CONTEXT_KEYS)',
        'proposal_status_histories.description' => self::PURGED_TEXT.' (anonymiseStatusHistories); na remoção de um 2.º titular acrescentado só o nome/email dele é trocado pelo placeholder nas linhas que o nomeiam (LF-100488, SecondHolderService::purgeHistoryAndEmailLogs)',
        'proposals.docs_last_rejection_note' => self::PURGED_TEXT.' (anonymiseProcessFreeText)',
        'proposals.process_notes' => self::PURGED_TEXT.' (anonymiseProcessFreeText)',
        'real_estate_leads.notes' => self::PURGED_TEXT.' (anonymiseOriginatingLeads, quando originou a lead do processo)',
        'real_estate_leads.user_agent' => self::PURGED_TEXT.' (anonymiseOriginatingLeads, quando originou a lead do processo)',
        'scheduled_bank_sends.attachments' => self::PURGED_TEXT.' (purgeDocuments)',
        'scheduled_bank_sends.document_ids' => 'mantida: ids de linhas de `documents`, já expurgadas',
        'scheduled_bank_sends.error' => self::PURGED_TEXT.' (purgeDocuments)',
        'scheduled_bank_sends.note' => self::PURGED_TEXT.' (purgeDocuments)',
        'scheduled_bank_sends.recipients' => 'mantida: contactos profissionais dos bancos',
        'whatsapp_messages.body' => self::PURGED_TEXT.' (anonymiseWhatsAppMessages)',
        'whatsapp_messages.transcription' => self::PURGED_TEXT.' (anonymiseWhatsAppMessages; LF-1465: o que o cliente disse numa nota de voz, transcrito a pedido; também em WhatsAppMediaService::PURGED_COLUMNS e SecondHolderService)',
        'whatsapp_messages.transcription_status' => 'expurgada (anonymiseWhatsAppMessages/PURGED_COLUMNS/SecondHolderService): estado técnico da tentativa',
        'whatsapp_messages.transcription_attempt' => 'expurgada (anonymiseWhatsAppMessages/PURGED_COLUMNS/SecondHolderService): UUID de fencing, sem conteúdo',
        'whatsapp_messages.transcription_error' => 'expurgada (anonymiseWhatsAppMessages/PURGED_COLUMNS/SecondHolderService): código normalizado, nunca texto remoto',
        'whatsapp_messages.error' => self::PURGED_TEXT.' (anonymiseWhatsAppMessages: fica só o código do erro da Meta; o texto da resposta pode citar o número e os parâmetros do template)',
        'whatsapp_unmatched_messages.body' => self::PURGED_TEXT.' (anonymiseWhatsAppMessages, pelo telefone de um titular)',

        // LF-100455 — derivados de resumos: classificação coluna a coluna.
        // Não são allowlisted como dados do processo; o purge remove a linha
        // do summary e todos os links quando uma fonte do processo sai.
        'email_ai_summaries.type' => self::PURGED_TEXT.' (EmailAiSummary::purgeProposal/forgetUser)',
        'email_ai_summaries.cache_key' => self::PURGED_TEXT.' (EmailAiSummary::purgeProposal/forgetUser)',
        'email_ai_summaries.fingerprint' => self::PURGED_TEXT.' (EmailAiSummary::purgeProposal/forgetUser)',
        'email_ai_summaries.prompt_version' => self::PURGED_TEXT.' (EmailAiSummary::purgeProposal/forgetUser)',
        'email_ai_summaries.model' => self::PURGED_TEXT.' (EmailAiSummary::purgeProposal/forgetUser)',
        'email_ai_summaries.criteria' => self::PURGED_TEXT.' (EmailAiSummary::purgeProposal/forgetUser)',
        'email_ai_summaries.coverage' => self::PURGED_TEXT.' (EmailAiSummary::purgeProposal/forgetUser)',
        'email_ai_summaries.status' => self::PURGED_TEXT.' (EmailAiSummary::purgeProposal/forgetUser)',
        'email_ai_summaries.generation' => self::PURGED_TEXT.' (EmailAiSummary::purgeProposal/forgetUser)',
        'email_ai_summaries.summary' => self::PURGED_TEXT.' (EmailAiSummary::purgeProposal/forgetUser)',
        'email_ai_summary_sources.source_type' => self::PURGED_TEXT.' (EmailAiSummary::purgeProposal/forgetUser)',
        'email_ai_summary_sources.version' => self::PURGED_TEXT.' (EmailAiSummary::purgeProposal/forgetUser)',

        // LF-100456 — a triagem dos emails perdidos guarda só ids, números e
        // códigos de listas fechadas (nunca assunto, remetente nem prompt).
        'process_email_suggestions.status' => self::PURGED_TEXT.' (purgeProcessEmails: forgetProposal tira o processo): código fixo none/pending/confirmed/rejected/failed',
        'process_email_suggestions.source' => self::PURGED_TEXT.' (purgeProcessEmails: forgetProposal tira o processo): código fixo rules/llm',
        'process_email_suggestions.reason' => self::PURGED_TEXT.' (purgeProcessEmails: forgetProposal tira o processo): código de uma lista fechada (ProcessEmailSuggestion::REASONS), nunca texto do modelo',
        'process_email_suggestions.prompt_version' => self::PURGED_TEXT.' (purgeProcessEmails: forgetProposal tira o processo): versão do prompt, sem pessoas',
        'process_email_suggestions.model' => self::PURGED_TEXT.' (purgeProcessEmails: forgetProposal tira o processo): nome do deployment do modelo, sem pessoas',

        // --- colunas varchar/char (a rede passou a olhar para elas em 11/09) ---
        'account_holders.name' => 'expurgada (anonymiseAccountHolders)',
        'account_holders.email' => 'expurgada (anonymiseAccountHolders)',
        'account_holders.phone_number' => 'expurgada (anonymiseAccountHolders)',
        'account_holders.nif' => 'expurgada (anonymiseAccountHolders)',
        'account_holders.birth_date' => 'expurgada (anonymiseAccountHolders)',
        'account_holders.identity_document_type' => 'mantida: QUE tipo de documento foi pedido (CC/passaporte), não o documento nem a pessoa',
        'bank_fines.path' => 'expurgada (purgeFines)',
        'bank_fines.original_name' => 'expurgada (purgeFines)',
        'bank_fines.bank_name' => 'mantida: que banco apresentou a FINE',
        'bank_fines.scenario_type' => 'mantida: que cenário de taxa',
        'bank_fines.scenario_key' => 'mantida: chave opaca (ULID) do cenário extra, sem dados pessoais',
        'bank_fines.offer_label' => 'expurgada (purgeFines): nome da oferta, texto livre da GC',
        'documents.name' => 'expurgada (purgeDocuments)',
        'documents.path' => 'expurgada (purgeDocuments)',
        'documents.url' => 'expurgada (purgeDocuments)',
        'documents.review_status' => 'mantida: o facto da revisão (o texto sai em review_note)',
        'documents.document_type' => 'mantida: que papel foi pedido',
        'documents.identity_document_type' => 'mantida: que tipo de identificação foi pedido',
        'documents.category' => 'mantida: arrumação do dossiê',
        'documents.assigned_role' => 'mantida: a quem cabia entregar',
        'documents.cc_side' => 'mantida: frente/verso do CC pedido',
        'documents.document_side' => 'mantida: frente/verso',
        'documents.origin' => 'mantida: código técnico da origem do ficheiro (portal = obtido pelo robô dos portais, LF-1560), sem dado do titular',
        'mida_phone_calls.call_ref' => 'linha apagada (deleteMidaPhoneCalls)',
        'mida_phone_calls.caller_hash' => 'linha apagada (deleteMidaPhoneCalls)',
        'mida_phone_calls.match' => 'linha apagada (deleteMidaPhoneCalls)',
        'mida_phone_calls.verify_method' => 'linha apagada (deleteMidaPhoneCalls)',
        'mida_phone_calls.messages' => 'linha apagada (deleteMidaPhoneCalls); sem processo, pelo mida-phone:prune ao fim de 90 dias',
        'portal_robot_runs.source' => 'linha apagada (deletePortalRobotRuns)',
        'portal_robot_runs.status' => 'linha apagada (deletePortalRobotRuns)',
        'portal_robot_runs.refusal' => 'linha apagada (deletePortalRobotRuns)',
        'portal_robot_runs.documents' => 'linha apagada (deletePortalRobotRuns)',
        'portal_robot_sessions.uuid' => 'linha apagada (deletePortalRobotRuns)',
        'portal_robot_sessions.portal' => 'linha apagada (deletePortalRobotRuns)',
        'portal_robot_sessions.documents' => 'linha apagada (deletePortalRobotRuns)',
        'portal_robot_sessions.status' => 'linha apagada (deletePortalRobotRuns)',
        'portal_robot_sessions.reason' => 'linha apagada (deletePortalRobotRuns)',
        'portal_robot_sessions.tab_key_hash' => 'linha apagada (deletePortalRobotRuns)',
        'portal_robot_sessions.consent_version' => 'linha apagada (deletePortalRobotRuns)',
        // LF-1628 — o que o serviço disse do fim da sessão no portal (ok | failed | none)
        'portal_robot_sessions.logout_status' => 'linha apagada (deletePortalRobotRuns)',
        'fine_extractions.original_filename' => 'expurgada (purgeFines)',
        'fine_extractions.stored_path' => 'expurgada (purgeFines)',
        'fine_extractions.bank_name' => 'mantida: de que banco era a FINE',
        'fine_extractions.status' => 'mantida: se a análise correu',
        'fine_extractions.ai_provider' => 'mantida: que fornecedor de IA leu a FINE (LF-100612), sem dado do titular',
        'funding_proposals.financing_type' => 'mantida: que tipo de crédito — facto do processo',
        'funding_simulation_maps.scenario_name' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.scenario_type' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.scenario_key' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.loan_amount' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.valor_aquisicao' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.bank_name' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.mensalidade' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.prestacao' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.duracao' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.seguro_vida' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.seguro_vida_fonte' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.multirriscos' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.outras_obrigacoes' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.custos_operacao' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.impostos_escritura' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.impostos_escritura_comum' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.impostos_escritura_fonte' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.despesas_totais' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.spread' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.euribor' => 'linha apagada (deleteSimulationMaps)',
        'funding_simulation_maps.estrutura_taxa' => 'linha apagada (deleteSimulationMaps)',
        'lead_activities.event' => 'mantida: que tipo de acontecimento (criada, contactada, convertida)',
        'leads.name' => 'expurgada (anonymiseOriginatingLeads)',
        'leads.email' => 'expurgada (anonymiseOriginatingLeads)',
        'leads.phone' => 'expurgada (anonymiseOriginatingLeads)',
        'leads.phone_normalized' => 'expurgada (anonymiseOriginatingLeads)',
        'leads.source' => 'mantida: origem da lead — número do funil',
        'leads.contact_outcome' => 'mantida: resultado da tentativa de contacto, sem texto',
        'marketing_consents.email' => 'linha apagada (deleteMarketingConsents)',
        'marketing_consents.name' => 'linha apagada (deleteMarketingConsents)',
        'marketing_consents.source' => 'linha apagada (deleteMarketingConsents)',
        'marketing_consents.confirmed_ip' => 'linha apagada (deleteMarketingConsents)',
        'marketing_consents.confirmed_user_agent' => 'linha apagada (deleteMarketingConsents)',
        'marketing_consents.ip_address' => 'linha apagada (deleteMarketingConsents)',
        'marketing_consents.user_agent' => 'linha apagada (deleteMarketingConsents)',
        'marketing_consents.token' => 'linha apagada (deleteMarketingConsents)',
        'marketing_consents.unsubscribe_token' => 'linha apagada (deleteMarketingConsents)',
        'marketing_consents.consentable_type' => 'linha apagada (deleteMarketingConsents)',
        'mida_conversations.channel' => 'mantida: o canal por onde a conversa chegou (discord/whatsapp/telegram), sem texto livre; a conversa é expurgada como as outras',
        'mida_conversations.title' => 'expurgada (purgeMidaMessages) quando a conversa é deste processo',
        'mida_messages.role' => 'mantida: quem falou (utilizador/assistente)',
        'mida_messages.tool_call_id' => 'mantida: id técnico da chamada, sem conteúdo',
        'notifications.id' => 'linha apagada (deleteStaffNotifications)',
        'notifications.type' => 'linha apagada (deleteStaffNotifications)',
        'notifications.notifiable_type' => 'linha apagada (deleteStaffNotifications)',
        'process_notes.assigned_to' => 'mantida: a quem a nota se dirige (consultor/cliente/ambos)',
        'proposal_client_reports.insurance_pdf_path' => 'expurgada (purgeClientReportInsurance)',
        'proposal_client_reports.insurance_pdf_name' => 'expurgada (purgeClientReportInsurance)',
        'proposal_client_reports.ai_draft_model' => 'mantida: que modelo escreveu o rascunho — auditoria',
        'proposal_client_reports.status' => 'mantida: se o relatório chegou a ser enviado',
        'proposal_email_logs.recipient_email' => 'expurgada (anonymiseEmailLogs) quando o destinatário é o titular e em todas as linhas do email ao cliente (LF-1459, incl. a cópia ao consultor); num banco é contacto profissional Na remoção de um 2.º titular acrescentado (LF-100488, SecondHolderService::purgeHistoryAndEmailLogs) saem o nome/endereço dele nas linhas a ele endereçadas, de qualquer tipo; as linhas ficam.',
        'proposal_email_logs.recipient_name' => 'expurgada (anonymiseEmailLogs) quando o destinatário é o titular e em todas as linhas do email ao cliente (LF-1459, incl. a cópia ao consultor) Na remoção de um 2.º titular acrescentado (LF-100488, SecondHolderService::purgeHistoryAndEmailLogs) saem o nome/endereço dele nas linhas a ele endereçadas, de qualquer tipo; as linhas ficam.',
        'proposal_email_logs.subject' => 'expurgada (anonymiseEmailLogs); na remoção de um 2.º titular, só o nome dele no assunto das linhas que lhe foram endereçadas (LF-100488)',
        'proposal_email_logs.email_type_key' => 'mantida: que email foi',
        'proposal_email_logs.message_id' => 'mantida: identificador técnico (lf.{processo}.{hash}), sem dados da pessoa',
        'proposal_email_logs.dedupe_key' => 'mantida: chave de ids do ledger de lembretes, sem dados da pessoa',
        'proposal_rgpd_consents.client_name' => 'expurgada (anonymiseAllConsents)',
        'proposal_rgpd_consents.client_email' => 'expurgada (anonymiseAllConsents)',
        'proposal_rgpd_consents.client_nif' => 'expurgada (anonymiseAllConsents)',
        'proposal_rgpd_consents.client_phone' => 'expurgada (anonymiseAllConsents)',
        // LF-1494: the company frozen on each managing partner's consent at signing; purged with the partner's own data.
        'proposal_rgpd_consents.company_name' => 'expurgada (anonymiseAllConsents)',
        'proposal_rgpd_consents.company_nif' => 'expurgada (anonymiseAllConsents)',
        'proposal_rgpd_consents.company_email' => 'expurgada (anonymiseAllConsents)',
        'proposal_rgpd_consents.signed_user_agent' => 'expurgada (anonymiseAllConsents)',
        'proposal_rgpd_consents.signed_ip' => 'mantida: prova legal de que a aceitação aconteceu (Art. 7)',
        'proposal_rgpd_consents.rejected_ip' => 'mantida: prova legal de que a RETIRADA aconteceu',
        'proposal_rgpd_consents.rejected_user_agent' => 'mantida: prova legal da retirada — escrita no próprio momento em que o titular a pede',
        'proposal_rgpd_consents.token' => 'mantida: chave do comprovativo, identifica a folha e não a pessoa',
        'proposals.docs_request_token' => 'expurgada (anonymiseProcessFreeText): é a chave do link público dos documentos',
        'proposals.bank_choice_token' => 'expurgada (anonymiseProcessFreeText): chave do link público da escolha de banco',
        'proposals.bank_selected_confirmed_ip' => 'expurgada (anonymiseProcessFreeText): o IP do titular ao escolher o banco',
        'proposals.number' => 'mantida: o número do processo',
        'proposals.stage' => 'mantida: a etapa (fica em Recusado RGPD)',
        'proposals.client_notification_channel' => 'mantida: o canal escolhido pela GC (email / email_whatsapp, LF-1164), um valor fixo sem dados da pessoa',
        'proposals.docs_stage_before_invalidation' => 'mantida: nome da etapa memorizada ao invalidar um documento validado (LF-1097), sem dados da pessoa',
        'proposals.selected_bank_name' => 'mantida: que banco foi escolhido (o nome de uma oferta a mais fica reduzido ao banco — purgeFines, LF-100380)',
        'proposals.bank_choice_scenario_fingerprint' => 'expurgada (anonymiseProcessFreeText, LF-100522): num cenário sem tipo era o nome livre do separador, que pode ser o do cliente',
        'proposals.bank_selected_scenario_fingerprint' => 'expurgada (anonymiseProcessFreeText, LF-100522): idem',
        'proposals.banks_daily_reminder_time' => 'mantida: a que horas corre o lembrete aos bancos',
        'real_estate_leads.name' => 'expurgada (anonymiseOriginatingLeads)',
        'real_estate_leads.email' => 'expurgada (anonymiseOriginatingLeads)',
        'real_estate_leads.phone' => 'expurgada (anonymiseOriginatingLeads)',
        'real_estate_leads.ip_address' => 'expurgada (anonymiseOriginatingLeads)',
        'real_estate_leads.source' => 'mantida: por onde entrou o pedido',
        'scheduled_bank_sends.subject' => 'expurgada (purgeDocuments)',
        'scheduled_bank_sends.status' => 'mantida: se a mensagem chegou a sair',

        // --- LF-100391: caixa de tickets (anonymiseSupportTickets, só os tickets LIGADOS ao processo) ---
        'support_tickets.title'                      => 'expurgada (anonymiseSupportTickets)',
        'support_tickets.description'                => 'expurgada (anonymiseSupportTickets)',
        'support_tickets.mida_suggestion'            => 'expurgada (anonymiseSupportTickets): rascunho interno MIDA',
        'support_tickets.mida_automation'            => 'expurgada (anonymiseSupportTickets): decisão e auditoria da primeira linha MIDA',
        'support_tickets.page_url'                   => 'expurgada (anonymiseSupportTickets): o URL pode trazer uma pesquisa pelo nome do cliente',
        'support_tickets.attachment_path'            => 'expurgada (anonymiseSupportTickets): o ficheiro é apagado do disco',
        'support_tickets.attachment_name'            => 'expurgada (anonymiseSupportTickets)',
        'support_tickets.category'                   => 'mantida: de que tipo era o pedido',
        'support_tickets.status'                     => 'mantida: em que estado ficou',
        'support_tickets.process_reference'          => 'mantida: o número do processo, como proposals.number',
        'support_tickets.user_agent'                 => 'mantida: o browser do COLABORADOR que abriu o ticket, não do cliente',
        'support_tickets.author_role'                => 'mantida: o cargo de quem abriu o ticket',
        'support_tickets.projectstasks_task_id'      => 'mantida: id do card no quadro (o card só leva referência, categoria, estado, cargo do autor e link — nenhum texto do autor)',
        'support_tickets.projectstasks_synced_status' => 'mantida: último estado confirmado pelo quadro',
        'support_tickets.projectstasks_card_mode'    => 'mantida: código fechado (immediate/on_escalation) de quando o card é criado, nenhum texto do autor',
        'support_tickets.closure_reason'             => 'mantida: código fechado do encerramento automático (p. ex. no_reply), nenhum texto do autor',
        'support_tickets.escalation_reason'          => 'mantida: código fechado do motivo de escalamento (TicketEscalation::REASONS), nenhum texto do autor',
        'support_ticket_comments.body'               => 'expurgada (anonymiseSupportTickets)',
        'support_ticket_comments.mida_provenance'    => 'expurgada (anonymiseSupportTickets): proveniência da resposta MIDA',
        'support_ticket_comments.mida_key'           => 'mantida: hash técnico de idempotência, sem texto do ticket',
        'support_ticket_comments.status_from'        => 'mantida: mudança de estado, sem texto',
        'support_ticket_comments.status_to'          => 'mantida: mudança de estado, sem texto',


        // --- reconciliação com o main (28/09): WhatsApp, Centro de Leads (#286) ---
        'account_holders.whatsapp_opt_in_source' => 'expurgada (anonymiseAccountHolders): a prova vai com o consentimento que prova',
        'account_holders.whatsapp_opt_in_text' => 'expurgada (anonymiseAccountHolders)',
        'account_holders.whatsapp_opt_in_ip' => 'expurgada (anonymiseAccountHolders)',
        'lead_credit_simulations.financing_type' => 'mantida: que tipo de financiamento foi simulado — número do funil (as datas de nascimento saem em anonymiseOriginatingLeads)',
        'lead_people.name' => 'expurgada (anonymiseLeadPeople)',
        'lead_people.email' => 'expurgada (anonymiseLeadPeople)',
        'lead_people.phone' => 'expurgada (anonymiseLeadPeople)',
        'lead_people.phone_normalized' => 'expurgada (anonymiseLeadPeople)',
        'leads.capture_channel' => 'mantida: por que formulário entrou a lead — metadado, sem a pessoa',
        'leads.financing_type' => 'mantida: que tipo de crédito foi pedido — facto do funil',
        'whatsapp_messages.phone' => 'expurgada (anonymiseWhatsAppMessages)',
        'whatsapp_messages.direction' => 'mantida: entrada/saída',
        'whatsapp_messages.wa_message_id' => 'mantida: identificador técnico da Meta, sem dados da pessoa',
        'whatsapp_messages.type_key' => 'mantida: que notificação foi',
        'whatsapp_messages.template_name' => 'mantida: que modelo aprovado foi usado',
        'whatsapp_messages.status' => 'mantida: se foi entregue/lida',
        // LF-100389 fase 2 — a conversa das equipas de Seguros e Imobiliário na mesma tabela.
        'whatsapp_messages.sector' => 'mantida: de que conversa é (credito/seguros/imobiliario), sem a pessoa; as de uma proposta de seguro são expurgadas pelo proposal_id (InsuranceRgpdErasure → anonymiseWhatsAppMessages) e apagadas com ela (Proposal::deleting → WhatsAppLedgerCleanup::proposal); as de uma apólice sem proposta ou de um processo de imobiliário saem com o registo (WhatsAppLedgerCleanup::subject) — retenção dos seguros e do imobiliário = LF-100135',
        'whatsapp_messages.subject_type' => 'mantida: o tipo do registo de uma mensagem sem proposta (apólice sem proposta / processo de imobiliário), sem a pessoa',
        'whatsapp_unmatched_messages.phone' => 'expurgada (anonymiseWhatsAppMessages) quando é o número de um titular do processo',
        'whatsapp_unmatched_messages.wa_message_id' => 'mantida: identificador técnico da Meta',
        'whatsapp_unmatched_messages.message_type' => 'mantida: texto/imagem/…',
        'whatsapp_unmatched_messages.reason' => 'mantida: porque ficou retida (código fixo do webhook)',

        // --- LF-100372 / LF-100393: email dos processos ---
        'process_emails.subject' => self::PURGED_TEXT.' (purgeProcessEmails)',
        'process_emails.body_text' => self::PURGED_TEXT.' (purgeProcessEmails); sem processo (LF-100454): nunca guardada (só índice) — ::MAILBOX_RETENTION',
        'process_emails.from_name' => self::PURGED_TEXT.' (purgeProcessEmails)',
        'process_emails.from_email' => self::PURGED_TEXT.' (purgeProcessEmails) num email recebido; fica quando é de um banco (contacto profissional) ou num enviado (a própria gestora)',
        'process_emails.to' => self::PURGED_TEXT.' (purgeProcessEmails)',
        'process_emails.cc' => self::PURGED_TEXT.' (purgeProcessEmails)',
        'process_emails.message_id' => self::PURGED_TEXT.' (purgeProcessEmails)',
        'process_emails.in_reply_to' => self::PURGED_TEXT.' (purgeProcessEmails)',
        'process_emails.references' => self::PURGED_TEXT.' (purgeProcessEmails)',
        'process_emails.message_id_hash' => 'mantida: sha1 do Message-ID, só para um email expurgado não voltar a entrar',
        'process_emails.direction' => 'mantida: entrada/saída',
        'process_emails.folder' => 'mantida: pasta da caixa (INBOX/enviados/plataforma), sem dados da pessoa',
        'process_emails.matched_by' => 'mantida: como foi ligado ao processo (token/resposta/plataforma)',
        'process_emails.bank_name' => 'mantida: que banco escreveu',
        'process_email_attachments.original_name' => self::PURGED_TEXT.' (purgeProcessEmails)',
        'process_email_attachments.path' => self::PURGED_TEXT.' (purgeProcessEmails: o ficheiro sai do disco com a pasta do processo); sem processo (LF-100454): nunca guardado — ::MAILBOX_RETENTION',
        'process_email_attachments.sha256' => self::PURGED_TEXT.' (purgeProcessEmails)',
        'process_email_attachments.mime' => 'mantida: que tipo de ficheiro era',
        'process_email_attachments.status' => 'mantida: fica «purged»',
        'process_email_attachments.refusal_reason' => 'mantida: código fixo do motivo da recusa',
        'process_email_summaries.summary' => 'linha apagada (purgeProcessEmails)',
        'process_email_summaries.status' => 'linha apagada (purgeProcessEmails); estado fixo do resumo por lotes (LF-1550)',
        'process_email_summaries.generation' => 'linha apagada (purgeProcessEmails); uuid técnico da geração (LF-1550)',
        'process_email_summaries.coverage' => 'linha apagada (purgeProcessEmails); contagens e ids dos emails não lidos, sem texto (LF-1550)',
        'process_email_summaries.content_hash' => 'linha apagada (purgeProcessEmails); sha256 da impressão do dia, sem texto (LF-100590)',
        'email_ai_summaries.criteria' => 'linha apagada (EmailAiSummary::purgeProposal)',
        'email_ai_summaries.coverage' => 'linha apagada (EmailAiSummary::purgeProposal)',
        'email_ai_summaries.summary' => 'linha apagada (EmailAiSummary::purgeProposal)',
        'email_ai_summaries.type' => 'linha apagada (EmailAiSummary::purgeProposal)',
        'email_ai_summaries.cache_key' => 'linha apagada (EmailAiSummary::purgeProposal)',
        'email_ai_summaries.fingerprint' => 'linha apagada (EmailAiSummary::purgeProposal)',
        'email_ai_summaries.prompt_version' => 'linha apagada (EmailAiSummary::purgeProposal)',
        'email_ai_summaries.model' => 'linha apagada (EmailAiSummary::purgeProposal)',
        'email_ai_summaries.status' => 'linha apagada (EmailAiSummary::purgeProposal)',
        'email_ai_summaries.generation' => 'linha apagada (EmailAiSummary::purgeProposal)',
        'email_ai_summary_sources.source_type' => 'linha apagada (EmailAiSummary::purgeProposal)',
        'email_ai_summary_sources.version' => 'linha apagada (EmailAiSummary::purgeProposal)',
        'mida_message_fragments.email_dependencies' => 'mantida: identificadores, hashes e versões para rejeitar resurrection; nunca contém corpo de email',
        // --- LF-1459: email ao cliente a partir do processo ---
        'process_client_emails.subject' => self::PURGED_TEXT.' (ProcessClientEmailService::purgeFor): fica o marcador de expurgo',
        'process_client_emails.body' => 'expurgada (purgeFor): passa a NULL',
        'process_client_emails.recipients' => 'expurgada (purgeFor): passa a NULL (emails e nomes dos destinatários, titulares e consultor)',
        'process_client_emails.status' => 'mantida: sending/sent/failed, o facto do envio',
        'process_client_emails.error' => 'expurgada (purgeFor): passa a NULL (o erro do SMTP pode citar o endereço)',
        'process_client_emails.message_id' => 'mantida: identificador técnico (lf.{processo}.{aleatório}@domínio), sem dados da pessoa — só serve para uma resposta antiga voltar ao processo',
        // LF-1469: por onde saiu e de que remetente — o endereço e o nome de quem trabalha na L&F, nunca do cliente.
        'process_client_emails.sent_via' => 'mantida: mailbox/platform, o canal do envio',
        'process_client_emails.sent_from' => 'mantida: o endereço @lfimovida.pt (ou dos financiamentos) que ficou no From — da equipa, não do titular',
        'process_client_emails.sent_from_name' => 'mantida: o nome da pessoa da equipa em cujo nome saiu — não do titular',
        'process_client_email_links.recipient_email' => self::PURGED_TEXT.' (purgeFor)',
        'process_client_email_links.recipient_name' => self::PURGED_TEXT.' (purgeFor)',
        'process_client_email_links.status' => 'mantida: sending/sent/failed, o facto do envio',
        'process_client_email_links.error' => 'expurgada (purgeFor): passa a NULL',
        'process_client_email_links.message_id' => 'mantida: identificador técnico (lf.{processo}.{aleatório}@domínio), sem dados da pessoa',
        'process_client_email_links.token' => 'expurgada (purgeFor): passa a NULL — sem token a página /docs de resposta deixa de existir; o link fica também fechado (closed_at)',
        'process_client_email_attachments.source' => 'mantida: upload/document/reply, de onde veio o ficheiro',
        'process_client_email_attachments.path' => self::PURGED_TEXT.' (purgeFor: passa a NULL; o ficheiro carregado sai do disco com a pasta do processo, deleteFilesFor)',
        'process_client_email_attachments.original_name' => self::PURGED_TEXT.' (purgeFor: passa a NULL)',
        'process_client_email_attachments.mime' => 'mantida: que tipo de ficheiro era',
        // --- ficheiros da conversa WhatsApp (LF-100371) ---
        'whatsapp_messages.media_path' => 'expurgada (anonymiseWhatsAppMessages; o ficheiro sai com WhatsAppMediaService::purgeFilesFor)',
        'whatsapp_messages.media_original_name' => 'expurgada (anonymiseWhatsAppMessages): o nome que o cliente deu ao ficheiro',
        'whatsapp_messages.media_sha256' => 'expurgada (anonymiseWhatsAppMessages): a impressão digital de um documento pessoal',
        'whatsapp_messages.media_id' => 'expurgada (anonymiseWhatsAppMessages): com ele e o token, a Meta devolvia o ficheiro durante 30 dias',
        'whatsapp_messages.media_error' => 'expurgada (anonymiseWhatsAppMessages); de qualquer modo só guarda códigos nossos',
        'whatsapp_messages.media_type' => 'mantida: imagem/documento/voz/vídeo — o facto, sem o ficheiro',
        'whatsapp_messages.media_mime' => 'mantida: o tipo do ficheiro (image/jpeg, application/pdf)',
        'whatsapp_messages.media_status' => 'mantida: passa a «purged» na retirada',
    ];

    private const ACADEMIA = 'Academia/pós-formação: formandos e colaboradores, não titulares de um processo (LF-100185 / LF-100129)';

    private const CONFIG = 'configuração da plataforma, sem pessoas';

    private const SEGUROS = 'setor Seguros; a retirada de consentimento é do processo de crédito (retenção dos seguros = LF-100135)';

    private const SITE = 'conteúdo editorial do site/manual/base de conhecimento';

    private const IMOBILIARIO = 'setor Imobiliário (proprietário/imóvel, LF-1148); a retirada de consentimento é do processo de crédito — retenção do imobiliário = LF-100135';

    private const MIDA_VISUAL = 'versões dos modelos 3D da Mida (ficheiros, cena, notas internas), sem titulares (LF-1437)';

    private const REFERENCIA_LEGAL = 'documentos públicos de referência da Mida (DRE, entidades oficiais), sem pessoas';

    /**
     * LF-100512 — as reuniões da Mida não pertencem a um processo (a retirada de
     * consentimento por processo não as alcança): têm retenção própria, por
     * tempo, garantida pelo mida-meetings:purge diário — ver
     * ::MIDA_MEETINGS_RETENTION. A transcrição pode ouvir um nome de cliente
     * dito na reunião; por isso dura 90 dias. A ata não tem prazo (André,
     * 09/10): é o registo de negócio da reunião e fica enquanto a reunião
     * existir (só sai à mão, com a reunião).
     */
    private const MIDA_REUNIOES = 'reuniões da Mida (LF-100512): retenção própria pelo mida-meetings:purge diário — gravação 30 d, transcrição/eventos/participantes/link e a conversa da Mida na reunião (LF-100582) 90 d; a ata é o registo de negócio da reunião e fica enquanto a reunião existir (apagada só à mão)';

    private const MAIL_GUARD = 'travão de logins de email (LF-100521): dados pessoais pseudonimizados das contas de email da equipa (sha256 sem sal do endereço na chave; valores: horas, ids aleatórios, pool), nunca de um titular; expurgo por expiração (contagens 1 h, versões 400 dias) e pelo mail-guard:prune diário';

    /**
     * LF-1558 — o Estúdio de Marketing: pedidos de imagens de cada colaborador
     * (prompt, parâmetros, caminhos dos PNG gerados). Não pertence a um
     * processo; o prompt pode nomear uma casa ou uma pessoa, por isso tem
     * retenção própria por tempo — ver ::MARKETING_STUDIO_RETENTION.
     */
    private const ESTUDIO_MARKETING = 'Estúdio de Marketing (LF-1558): pedidos de imagens por IA de cada colaborador, sem ligação a um processo; retenção própria pelo marketing-studio:purge diário (MARKETING_STUDIO_RETENTION_DAYS, 365 d) — linha e ficheiros saem juntos, e pastas sem linha (pessoa apagada) também; apagar no histórico tira os ficheiros, o prompt e a casa e deixa só as contagens da quota (soft delete) até ao purge';

    /** Tabelas com texto livre que não guardam dados de um titular de crédito. */
    private const FREE_TEXT_ALLOWLIST = [
        // LF-1784 (a) — uso de IA por chamada: user_id interno, classe do
        // consumidor, fornecedor/modelo e contagens de tokens; nunca texto do
        // pedido ou da resposta nem dados de um titular. Dado pessoal do
        // colaborador: sai aos 90 dias (MidaAiUsageRecorder::prune) e com a conta.
        'mida_ai_usage' => 'LF-1784: métricas técnicas de uso de IA por colaborador (ids, modelo, tokens), sem conteúdo nem dados de clientes; 90 dias + User::deleting',
        'marketing_studio_generations' => self::ESTUDIO_MARKETING,
        // LF-100521 — o travão de logins de email e o disjuntor (MailGuardStore).
        // Dados pessoais PSEUDONIMIZADOS: as chaves levam um sha256 sem sal do
        // endereço de cada conta (quem tem a lista de endereços reverte-o);
        // nenhum endereço em claro. Não há titular de crédito; saem por tempo.
        'mail_guard_state' => self::MAIL_GUARD,
        'mail_guard_locks' => self::MAIL_GUARD,
        // LF-100054 — caixa de entrada do webhook dos lead ads da Meta: só ids
        // da Meta (leadgen/página/formulário/anúncio), estado e um código de erro
        // técnico; os dados da pessoa vão da Graph API diretamente para `leads`.
        'meta_lead_events' => 'avisos do webhook da Meta (LF-100054): só ids da Meta, estado e código técnico, nunca nome/email/telefone; apagados 90 dias depois de tratados pelo meta-leads:process',
        // LF-324 — rascunhos da emissão na conta de quem os gravou. Ainda não
        // há processo (nem proposal_id): a retirada de consentimento de um
        // processo não os alcança; têm retenção própria (::PROPOSAL_DRAFTS_RETENTION).
        'proposal_drafts' => 'rascunho do assistente de emissão (LF-324): payload cifrado (APP_KEY) com dados de clientes ainda sem processo, nunca ficheiros; só o dono o vê; apagado 30 dias após a última gravação pelo proposals:purge-expired-drafts diário, ao emitir a proposta e com a conta',
        // LF-100571 — o último número de processo usado por âmbito (credit, …),
        // para não reutilizar o número de um processo apagado. Só contadores.
        'process_number_sequences' => 'contador de numeração por âmbito; sem dados de titulares',
        // LF-100443: configuracao e conhecimento partilhado, nao contexto de processos.
        'mida_data_sources'                   => 'catalogo e estado operacional das fontes; sem dados de titulares de processos',
        'mida_data_source_audits'             => 'auditoria administrativa das fontes e autoria por colaborador; sem conteudo dos PDFs ou dados de processos',
        'mida_internal_document_chunks'      => 'texto e embeddings de conhecimento interno partilhado; nao destinado a documentos de clientes/processos',

        // LF-1437 — releases dos modelos 3D da Mida: metadados dos ficheiros GLB,
        // configuração da cena e notas/motivos da equipa sobre a versão.
        'mida_visual_releases' => self::MIDA_VISUAL,
        'mida_visual_activation_events' => self::MIDA_VISUAL,
        'academy_module_evaluations' => self::ACADEMIA,
        // LF-100445 — guiões dos vídeos de formação pedidos à Mida (conteúdo
        // da formação; quem pediu é um id de colaborador, não um titular).
        'academy_video_generations' => self::ACADEMIA,
        'academy_modules' => self::ACADEMIA,
        'academy_quiz_attempt_answers' => self::ACADEMIA,
        'academy_quiz_draft_question_options' => self::ACADEMIA,
        'academy_quiz_draft_questions'        => self::ACADEMIA,
        'academy_quiz_draft_sections'         => self::ACADEMIA,
        'academy_quiz_drafts'                 => self::ACADEMIA,
        'academy_quiz_questions'              => self::ACADEMIA,
        'academy_quiz_sections'               => self::ACADEMIA,
        'academy_quizzes'                     => self::ACADEMIA,
        'academy_schedules'                   => self::ACADEMIA,
        'academy_video_feedback'              => self::ACADEMIA,
        'academy_video_notes'                 => self::ACADEMIA,
        'academy_video_questions'             => self::ACADEMIA,
        'candidate_notes'                     => self::ACADEMIA,
        'post_training_form_answers'          => self::ACADEMIA,
        'post_training_form_submissions'      => self::ACADEMIA,
        'post_training_notes'                 => self::ACADEMIA,
        'post_training_question_sets'         => self::ACADEMIA,
        'post_training_questions'             => self::ACADEMIA,
        'bank_contacts'                       => 'horário do balcão do banco',
        // LF-1102 — o contacto habitual de uma gestora para um banco: o gestor
        // DO BANCO (profissional), por colaboradora; sem titular nem processo.
        'user_bank_contacts'                  => 'contacto profissional do gestor do banco, por colaboradora; nenhum dado de titular',
        'commission_setting_audits'           => self::CONFIG,
        'commission_settings'                 => self::CONFIG,
        'credit_simulator_setting_audits'     => self::CONFIG,
        'credit_simulator_settings'           => self::CONFIG,
        // LF-1404 — histórico do simulador de crédito interno: o consultor e o
        // resumo (tipo de financiamento, montante, valor do imóvel, prazo,
        // titulares); sem rendimento, nascimento, nome ou contacto. PSEUDÓNIMO,
        // não anónimo: montante + data + consultor podem apontar para um
        // cliente. Retenção: credit-simulator:purge-internal-history
        // (CREDIT_SIM_INTERNAL_RETENTION_MONTHS; desligada até a LF-100135
        // fixar o prazo, como as leads do simulador).
        'internal_credit_simulations'         => 'pseudónimo: resumo das simulações internas da equipa por consultor; retenção em PurgeInternalCreditSimulations',
        'external_setting_observations'       => self::CONFIG . ' — fontes financeiras/legislativas públicas, sem dados de clientes',
        'dynamic_setting_change_proposals'    => self::CONFIG . ' — decisões internas sobre settings, com decisor auditável',

        'email_notification_settings'         => self::CONFIG . ' (destinatários internos)',
        'email_notification_types'            => self::CONFIG,
        // LF-1737 — NÃO só configuração: `mida_history_text` (texto livre com nomes
        // de pessoas da equipa) e a fotografia da equipa em `storage/app/mida-history/`
        // (chave `mida_history_photo`) são dados pessoais de colaboradores. Não são de
        // clientes (o RGPD de titulares/processos não os alcança); apagam-se à mão em
        // Admin → Mida (substituir/remover) e acabam com a campanha do evento.
        'general_settings'                    => self::CONFIG.' — EXCEPTO mida_history_text e a fotografia mida-history/ (LF-1737): nomes e foto da equipa, apagados à mão em Admin → Mida',
        'real_estate_settings'                => self::CONFIG,
        'home_life_proposals'                 => self::SEGUROS,
        'import_conflicts'                    => self::SEGUROS . ' — conflitos da importação de apólices',
        'policy_status_histories'             => self::SEGUROS,
        'rvs_syncs'                           => self::SEGUROS . ' — execuções da sincronização RVS',
        'houses'                              => 'imóveis do site imobiliário',
        // LF-1554 — visitas virtuais 360°: nome da visita/divisão, tipo, link
        // Kuula/Matterport/CloudPano e caminhos das imagens re-codificadas (sem
        // EXIF). Imagens do imóvel, como `house_images`, não de um titular.
        'house_virtual_tours'                 => 'visitas virtuais de imóveis (nome, tipo, link externo, capa) — LF-1554',
        'house_virtual_tour_scenes'           => 'divisões das visitas virtuais de imóveis (nome, caminhos das imagens 360°) — LF-1554',
        'manual_article_chunks'               => self::SITE,
        'manual_article_tombstones'           => self::SITE . ' — slugs do manual apagados no admin (LF-100441)',
        'manual_articles'                     => self::SITE,
        'mida_document_chunks'                => self::SITE . ' (documentos de produto RVS)',
        'news'                                => self::SITE,
        'news_categories'                     => self::SITE,
        'performance_analyses'                => 'avaliação de desempenho de colaboradores',
        'role_history'                        => 'histórico de funções de colaboradores',
        'salary_payments'                     => 'pagamentos a colaboradores',
        // LF-1393 — só o nome do interruptor (varchar), valores sim/não, mês e quem mudou.
        'user_pay_flag_changes'               => 'histórico de «recebe comissões»/«recebe salário» de colaboradores (LF-1393)',

        // --- tabelas que entraram com a rede varchar/char (11/09) ---
        'academy_classes' => self::ACADEMIA,
        'academy_module_sections' => self::ACADEMIA,
        'academy_quiz_question_options' => self::ACADEMIA,
        'academy_schedule_attendances' => self::ACADEMIA,
        'academy_trainers' => self::ACADEMIA,
        'bank_rates' => 'tabela de taxas por banco, sem pessoas',
        'banks' => 'tabela de referência: nomes de estados/tipos/planos, sem pessoas',
        'business_sectors' => 'tabela de referência: nomes de estados/tipos/planos, sem pessoas',
        'cancellation_debt_balances' => 'dívida de comissões de apólices canceladas — retenção fiscal',
        'commission_adjustments' => 'base de comissões sobre apólices concretizadas — retenção fiscal',
        'commission_fundings' => 'base de comissões sobre apólices concretizadas — retenção fiscal',
        'commission_statuses' => 'tabela de referência: nomes de estados/tipos/planos, sem pessoas',
        'commission_team_overrides' => 'dados de colaboradores da L&F, não de titulares',
        'commission_types' => 'tabela de referência: nomes de estados/tipos/planos, sem pessoas',
        'family_relationships' => 'tabela de referência: nomes de estados/tipos/planos, sem pessoas',
        'feature_visits' => 'telemetria de utilização por colaborador',
        // LF-1553 — a chave da visita guiada (da config) e visto/saltado; sem titular.
        'guided_tour_progress' => 'progresso do colaborador nas visitas guiadas (chave da config e estado)',
        'full_life_proposals' => self::SEGUROS,
        'genders' => 'tabela de referência: nomes de estados/tipos/planos, sem pessoas',
        'home_life_insurance_types' => 'tabela de referência: nomes de estados/tipos/planos, sem pessoas',
        'insurance_coverages' => 'tabela de referência: nomes de estados/tipos/planos, sem pessoas',
        'insurance_plans' => 'tabela de referência: nomes de estados/tipos/planos, sem pessoas',
        'insurance_risks' => 'tabela de referência: nomes de estados/tipos/planos, sem pessoas',
        'insurance_types' => 'tabela de referência: nomes de estados/tipos/planos, sem pessoas',
        'mida_documents' => self::SITE.' (documentos de produto RVS)',
        'mida_channel_identities' => 'LF-1843: contas externas (Discord/WhatsApp/Telegram) ligadas a um colaborador da L&F, não a um titular; apagadas com o utilizador (User::deleting)',
        'model_has_permissions' => 'papéis e permissões (Spatie), sem pessoas',
        'model_has_roles' => 'papéis e permissões (Spatie), sem pessoas',
        'months' => 'tabela de referência: nomes de estados/tipos/planos, sem pessoas',
        'payment_options' => 'tabela de referência: nomes de estados/tipos/planos, sem pessoas',
        'payment_splittings' => 'tabela de referência: nomes de estados/tipos/planos, sem pessoas',
        'permissions' => 'papéis e permissões (Spatie), sem pessoas',
        'policy_number_changes' => self::SEGUROS,
        'policy_payments' => self::SEGUROS,
        'policy_price_history' => self::SEGUROS,
        'policy_statuses' => 'tabela de referência: nomes de estados/tipos/planos, sem pessoas',
        'proposal_statuses' => 'tabela de referência: nomes de estados/tipos/planos, sem pessoas',
        'roles' => 'papéis e permissões (Spatie), sem pessoas',
        'wallet_threshold_history' => 'dados de colaboradores da L&F, não de titulares',
        // --- reconciliação com o main (28/09) ---
        'lead_deletions' => 'ledger de apagamentos de leads (ex-credit_simulation_lead_deletions): email MASCARADO, quem apagou e o motivo — prova do Art. 17, não o dado apagado; mida_memory_ids são só ids (LF-100644)',
        'mida_meetings' => self::MIDA_REUNIOES,
        'mida_meeting_events' => self::MIDA_REUNIOES,
        'mida_meeting_quotes' => self::MIDA_REUNIOES.' (métricas e snapshots técnicos, sem transcrição; limpeza explícita ao eliminar a reunião)',
        'mida_tariffs' => self::SITE.' (referência de tarifas e proveniência, sem dados de clientes/processos)',
        'mida_finance_imports' => 'LF-100513: importações exclusivamente sintéticas e normalizadas, sem documento bruto/transcrição; fora do expurgo por processo. Reclassificar antes de aceitar documentos reais do fornecedor',
        'mida_finance_records' => 'LF-100513: métricas, IDs técnicos, períodos e valores financeiros sintéticos; payload limitado pelo importador, sem dados de clientes/processos',
        'mida_finance_reconciliations' => 'LF-100513: snapshots de reconciliação financeira por período, sem conteúdo das reuniões ou dados de clientes/processos',
        'mida_finance_alerts' => 'LF-100513: avaliação financeira e identidade dos limites/eventos, sem conteúdo das reuniões; entrega desativada',
        'mida_finance_alert_attempts' => 'LF-100513: IDs de utilizadores internos autorizados e erros técnicos enumerados de preparação, sem emails de clientes, conteúdo das reuniões ou envio real',
        'mida_dre_document_chunks' => self::REFERENCIA_LEGAL,
        'mida_dre_documents' => self::REFERENCIA_LEGAL,
        'mida_external_document_chunks' => self::REFERENCIA_LEGAL,
        'mida_external_documents' => self::REFERENCIA_LEGAL,
        'policy_risk_alerts' => self::SEGUROS.' — idempotência do aviso «apólice em risco» (número da apólice + consultor)',
        'property_checklist_confirmations' => self::CONFIG.' — quem da equipa confirmou a checklist de documentos do imóvel',
        'property_required_documents' => self::CONFIG.' — checklist de documentos do imóvel',
        'real_estate_campaigns' => self::IMOBILIARIO,
        // LF-100244 (F5). The buyer who goes on to a credit process becomes a
        // credit client, but a consent withdrawal on that credit process does
        // not reach their offer here: retention of real-estate data is LF-100135.
        'real_estate_cpcv_signature_requests' => self::IMOBILIARIO.' — pedido do CPCV assinado (nome/email de quem assina, prova do envio)',
        'real_estate_cpcvs' => self::IMOBILIARIO.' — cláusulas do CPCV, o negócio em que assentam e os elementos das partes (morada, documento de identificação, estado civil)',
        'real_estate_offer_choice_requests' => self::IMOBILIARIO.' — escolha do proprietário (propostas enviadas, prova da escolha)',
        'real_estate_offer_links' => self::IMOBILIARIO.' — link público de propostas (token)',
        'real_estate_offers' => self::IMOBILIARIO.' — propostas de compra (dados do comprador); a retirada de consentimento no crédito não as alcança',
        'real_estate_flyers' => self::IMOBILIARIO,
        // LF-100460 — publicações para redes sociais: o mesmo criativo dos flyers (imóvel + contacto do consultor).
        'real_estate_social_posts' => self::IMOBILIARIO,
        'real_estate_listing_contract_requests' => self::IMOBILIARIO,
        'real_estate_process_notes' => self::IMOBILIARIO,
        'team_meetings' => 'reuniões marcadas nas Comunicações de uma proposta de seguro, de uma apólice ou de um processo de imobiliário (LF-1772 fatia 2): plataforma, ligação (encriptada), hora, email do convite; apagadas com o registo (TeamMeetings::forgetSubject, chamado por WhatsAppLedgerCleanup nos deletes de Proposal, Policy e RealEstateProcess); as de uma proposta de seguro perdem a ligação e o email do convite no apagamento RGPD (InsuranceRgpdErasure → TeamMeetings::anonymise) — retenção dos seguros e do imobiliário = LF-100135',
        // LF-1773 — autorização de contacto (email/WhatsApp) do cliente de seguros.
        'client_contact_consents' => 'autorização de contacto por email e WhatsApp do tomador de seguros (LF-1773; o imobiliário entra no LF-1774): resposta, texto exato da pergunta, quem registou, nota, IP e user-agent (a prova, art. 7.º, 1); histórico só de acréscimo, apagado com o tomador (Policyholder::booted) — retenção dos seguros = LF-100135, prazo a confirmar pelo DPO',
        'insurance_client_email_logs' => 'emails automáticos ao tomador de seguros (LF-1773): tipo, endereço, enviado/retido/falhado e motivo; apagado com a apólice e com o tomador (Policy::booted, Policyholder::booted) — retenção dos seguros = LF-100135',
        'team_recording_consents' => 'consentimento do cliente para a Mida gravar as reuniões de um registo (LF-1772 fatia 2): token, datas, IP e user-agent da aceitação (a prova, art. 7.º, 1); apagado com o registo (TeamMeetings::forgetSubject); o de uma proposta de seguro perde o user-agent no apagamento RGPD e guarda datas, token e IP como prova (InsuranceRgpdErasure → TeamMeetings::anonymise) — retenção dos seguros e do imobiliário = LF-100135',
        'real_estate_process_stage_histories' => self::IMOBILIARIO,
        'real_estate_processes' => self::IMOBILIARIO,
        'real_estate_property_docs_requests' => self::IMOBILIARIO,
        'real_estate_reminder_logs' => self::IMOBILIARIO,
        'rvs_cancelled_receipts' => self::SEGUROS.' — recibos anulados vistos na RVS',
        // LF-100372 — a caixa da própria colaboradora (endereço dela, palavra-passe
        // cifrada, estado da leitura). Não guarda nada de um titular; desligar
        // a caixa apaga a linha.
        'user_mailboxes' => 'caixa de email da própria gestora (credencial cifrada e estado da leitura), não dados de um titular',
    ];

    public function test_every_free_text_column_is_classified(): void
    {
        $tableLevel = self::ALLOWLIST + self::GAPS + self::FREE_TEXT_ALLOWLIST;
        $unclassified = [];

        foreach ($this->freeTextColumns() as $table => $columns) {
            if (array_key_exists($table, $tableLevel)) {
                continue;
            }
            foreach ($columns as $column) {
                if (! array_key_exists("{$table}.{$column}", self::FREE_TEXT_COLUMNS)) {
                    $unclassified[] = "{$table}.{$column}";
                }
            }
        }

        $this->assertSame(
            [],
            $unclassified,
            "Coluna(s) de texto livre por classificar no inventário de retenção RGPD (LF-100199).\n"
            ."Numa tabela que o expurgo alcança: acrescentar a ::FREE_TEXT_COLUMNS, dizendo se é expurgada ou porque fica.\n"
            ."Numa tabela sem dados de um titular: acrescentar a tabela a ::FREE_TEXT_ALLOWLIST.\n"
            .implode("\n", $unclassified),
        );
    }

    /**
     * LF-100522: a classificação de uma coluna dada como «expurgada (método)» é
     * verificada contra o serviço — o método existe e escreve mesmo essa coluna.
     * Sem isto, voltar o texto a «mantida» (ou deixar o texto a mentir) passava.
     */
    public function test_a_column_classified_as_purged_by_a_method_is_written_by_that_method(): void
    {
        $source = file_get_contents(app_path('Services/RgpdConsentWithdrawalService.php'));
        $checked = 0;

        foreach (['proposals.bank_choice_scenario_fingerprint', 'proposals.bank_selected_scenario_fingerprint'] as $entry) {
            $text = self::FREE_TEXT_COLUMNS[$entry] ?? '';
            $this->assertMatchesRegularExpression('/^expurgada \((\w+)/', $text, "`{$entry}` tem de estar classificada como expurgada.");
            preg_match('/^expurgada \((\w+)/', $text, $m);
            $this->assertSame(1, preg_match('/function '.$m[1].'\(.*?\n    }\n/s', $source, $body), "O método {$m[1]} não existe.");
            [, $column] = explode('.', $entry, 2);
            $this->assertStringContainsString("'{$column}'", $body[0], "{$m[1]} não escreve `{$column}`.");
            $checked++;
        }

        $this->assertSame(2, $checked);
    }

    /**
     * A classificação por coluna não pode ficar a mentir: uma coluna dada como
     * expurgada tem de pertencer a uma tabela que o serviço alcança, e uma
     * coluna/tabela que já não existe sai da lista.
     */
    public function test_the_free_text_classification_has_no_stale_or_orphan_entries(): void
    {
        $existing = $this->freeTextColumns();

        foreach (array_keys(self::FREE_TEXT_COLUMNS) as $entry) {
            [$table, $column] = explode('.', $entry, 2);
            if (array_key_exists($table, self::PENDING_TABLES)) {
                continue;
            }
            $this->assertContains($column, $existing[$table] ?? [], "O inventário classifica `{$entry}`, que já não é uma coluna de texto livre.");
            $this->assertArrayHasKey($table, self::PURGED, "`{$entry}` está classificada coluna a coluna, mas `{$table}` não está em ::PURGED.");
        }

        foreach (array_keys(self::FREE_TEXT_ALLOWLIST) as $table) {
            $this->assertArrayHasKey($table, $existing, "O inventário dispensa `{$table}`, que já não tem colunas de texto livre.");
        }
    }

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
            ."Cada uma tem uma ligação a um processo ou uma coluna com identificador/ficheiro do cliente.\n"
            ."Decidir e acrescentar a RgpdRetentionInventoryTest::PURGED, ::ALLOWLIST ou ::GAPS:\n"
            .json_encode($unclassified, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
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
                if (array_key_exists($table, self::PENDING_TABLES)) {
                    // Classificada de propósito antes de existir — ver PENDING_TABLES.
                    continue;
                }

                $this->assertContains(
                    $table,
                    $existing,
                    "O inventário classifica `{$table}`, que já não existe na base de dados.",
                );
            }
        }

        // E o contrário: uma tabela «à espera» que JÁ apareceu sai da lista, para
        // o inventário não continuar a dispensá-la de verificações.
        foreach (array_keys(self::PENDING_TABLES) as $table) {
            $this->assertNotContains(
                $table,
                $existing,
                "`{$table}` já existe: tire-a de ::PENDING_TABLES para voltar a ser verificada como as outras.",
            );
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

        // Comparação sem espaços: o marcador é um pedaço do CORPO do método, para
        // que esvaziar o método (e não só apagar a chamada) fique vermelho — e
        // assim a quebra de linha do código não tem de ser copiada para aqui.
        $flat = preg_replace('/\s+/', '', $source);

        foreach (self::PURGED as $table => $marker) {
            $this->assertStringContainsString(
                preg_replace('/\s+/', '', $marker),
                $flat,
                "O inventário diz que `{$table}` é expurgada, mas o RgpdConsentWithdrawalService já não a toca ({$marker}).",
            );
        }

        foreach (self::FILE_PURGES as $what => $marker) {
            $this->assertStringContainsString(
                preg_replace('/\s+/', '', $marker),
                $flat,
                "O expurgo dos ficheiros no disco ({$what}) deixou de ser chamado pela retirada de consentimento.",
            );
        }
    }

    public function test_email_summary_purge_deletes_affected_summaries_and_all_links_but_preserves_independent_ones(): void
    {
        $now = now();
        $affected = DB::table('email_ai_summaries')->insertGetId([
            'requested_by' => 101,
            'type' => 'period',
            'cache_key' => hash('sha256', 'affected'),
            'fingerprint' => hash('sha256', 'affected-fingerprint'),
            'prompt_version' => 'test',
            'model' => null,
            'criteria' => json_encode(['from' => '2026-01-01']),
            'coverage' => json_encode(['total' => 1]),
            'status' => 'completed',
            'generation' => (string) \Illuminate\Support\Str::uuid(),
            'started_at' => null,
            'summary' => 'synthetic test summary',
            'generated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $independent = DB::table('email_ai_summaries')->insertGetId([
            'requested_by' => 101,
            'type' => 'single_email',
            'cache_key' => hash('sha256', 'independent'),
            'fingerprint' => hash('sha256', 'independent-fingerprint'),
            'prompt_version' => 'test',
            'model' => null,
            'criteria' => json_encode(['source_id' => 2]),
            'coverage' => json_encode(['total' => 1]),
            'status' => 'completed',
            'generation' => (string) \Illuminate\Support\Str::uuid(),
            'started_at' => null,
            'summary' => 'independent synthetic test summary',
            'generated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('email_ai_summary_sources')->insert([
            ['summary_id' => $affected, 'proposal_id' => 9001, 'source_type' => 'process_email', 'source_id' => 1, 'version' => hash('sha256', 'one')],
            ['summary_id' => $affected, 'proposal_id' => 9001, 'source_type' => 'proposal_email_log', 'source_id' => 2, 'version' => hash('sha256', 'two')],
            ['summary_id' => $independent, 'proposal_id' => 9002, 'source_type' => 'process_email', 'source_id' => 3, 'version' => hash('sha256', 'three')],
        ]);

        EmailAiSummary::purgeProposal(9001);

        $this->assertDatabaseMissing('email_ai_summaries', ['id' => $affected]);
        $this->assertDatabaseMissing('email_ai_summary_sources', ['summary_id' => $affected]);
        $this->assertDatabaseHas('email_ai_summaries', ['id' => $independent]);
        $this->assertDatabaseHas('email_ai_summary_sources', ['summary_id' => $independent, 'proposal_id' => 9002]);
    }

    /** Preserve reachability checks when cleanup runs after the legal decision. */
    public function test_every_purge_step_is_reached_from_transactional_recovery(): void
    {
        // LF-100642: withdraw() confirma o NIF e entrega a withdrawConfirmed(), que faz a retirada;
        // LF-100646: com o token do link, que withdrawConfirmed() volta a verificar.
        $this->assertStringContainsString('return self::withdrawConfirmed($consent, $request, $expectedToken);', $this->withdrawalMethod('withdraw'));
        $this->assertStringContainsString('self::reconcileWithdrawal((int) $proposal->id, false);', $this->withdrawalMethod('withdrawConfirmed'));
        preg_match_all('/DB::transaction\(function[^{]*\{(.*?)\n +\}, 3\);/s', $this->withdrawalMethod('reconcileWithdrawal'), $transactions);
        $this->assertCount(2, $transactions[1], 'a recuperação tem de conservar as fases transacionais primária e auxiliar');
        $this->assertStringContainsString('self::cleanupWithdrawal($proposal, $consent);', $transactions[1][0]);
        $cleanup = $this->withdrawalMethod('cleanupWithdrawal');
        foreach (self::WITHDRAWAL_STEPS as $step) {
            $this->assertStringContainsString(
                "self::{$step}(",
                $step === 'purgeMidaMessages' ? $transactions[1][1] : $cleanup,
                "O passo de limpeza {$step} deixou de ser alcançado pela recuperação transacional.",
            );
        }

    }

    public function test_withdrawal_and_recovery_lock_the_process_before_mutation(): void
    {
        $withdraw = $this->withdrawalMethod('withdrawConfirmed');
        $lock = strpos($withdraw, 'Proposal::whereKey($proposal->id)->lockForUpdate()');
        $rejection = strpos($withdraw, 'self::markConsentRejected(');
        $this->assertNotFalse($lock);
        $this->assertNotFalse($rejection);
        $this->assertLessThan($rejection, $lock);

        preg_match_all('/DB::transaction\(function[^{]*\{(.*?)\n +\}, 3\);/s', $this->withdrawalMethod('reconcileWithdrawal'), $transactions);
        $this->assertCount(2, $transactions[1]);
        foreach (['self::cleanupWithdrawal(', '$store->retryWithdrawalPurge('] as $position => $call) {
            $body = $transactions[1][$position];
            $lock = strpos($body, 'Proposal::whereKey($proposalId)->lockForUpdate()');
            $mutation = strpos($body, $call);
            $this->assertNotFalse($lock);
            $this->assertNotFalse($mutation);
            $this->assertLessThan($mutation, $lock);
        }
        $retry = new \ReflectionMethod(\App\Services\Mida\MidaFragmentStore::class, 'retryWithdrawalPurge');
        $source = implode('', array_slice(file($retry->getFileName()), $retry->getStartLine() - 1, $retry->getEndLine() - $retry->getStartLine() + 1));
        $this->assertStringContainsString('DB::transaction(fn () => RgpdConsentWithdrawalService::applyMidaPurgePlan($id, $plan, true));', $source);
    }

    private function withdrawalMethod(string $name): string
    {
        $method = new \ReflectionMethod(\App\Services\RgpdConsentWithdrawalService::class, $name);

        return implode('', array_slice(file($method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
    }

    /**
     * A MESMA ordem de bloqueio em todo o lado: a linha do processo primeiro, os
     * titulares depois. O SecondHolderService fazia o contrário (titulares
     * primeiro, processo no fim), o que com a retirada fecha um ciclo de
     * deadlock — o InnoDB desfaz uma das duas, e se a vítima for a retirada o
     * apagamento falha.
     *
     * Isto é uma verificação de ORDEM NO CÓDIGO, não uma prova de ausência de
     * deadlocks: a concorrência não se reproduz num só processo PHP. É o mesmo
     * que dizer o corpo do PR.
     */
    public function test_the_process_row_is_locked_before_the_holders_everywhere(): void
    {
        $source = file_get_contents(app_path('Services/SecondHolderService.php'));

        preg_match_all('/DB::transaction\(function [^{]*\{(.*?)\n        \}\)/s', $source, $matches);
        $this->assertNotEmpty($matches[1], 'não foi possível delimitar as transações do SecondHolderService');

        foreach ($matches[1] as $body) {
            $holders = strpos($body, 'accountHolders()->lockForUpdate()');
            if ($holders === false) {
                continue;
            }

            $proposalLock = strpos($body, 'Proposal::whereKey($proposal->id)->lockForUpdate()');
            $this->assertNotFalse($proposalLock, 'a transação bloqueia os titulares sem bloquear o processo');
            $this->assertLessThan($holders, $proposalLock, 'o processo tem de ser bloqueado ANTES dos titulares');
        }
    }

    /** E a retirada repete a transação se o InnoDB a escolher como vítima. */
    public function test_the_withdrawal_retries_on_deadlock(): void
    {
        $source = file_get_contents(app_path('Services/RgpdConsentWithdrawalService.php'));

        $start = strpos($source, 'DB::transaction(');
        $end = strpos($source, '}, 3);', $start);

        $this->assertNotFalse($end, 'a transação da retirada tem de correr com tentativas (deadlock retry)');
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
     * LF-100454 — a OUTRA retenção de process_emails: as linhas de ÍNDICE da
     * caixa da gestora (proposal_id NULL). Regra do André (07/10): a
     * plataforma não é uma cópia da caixa — um email sem processo guarda só
     * pasta, UID, hash do Message-ID, remetente, destinatários, data, assunto,
     * lido, tem anexos e tamanho; nunca texto nem anexos (esses vêm do
     * servidor de email quando ela o abre). Um email que aponta para um
     * processo retirado ou apagado nem índice deixa (refusedForRgpd). O índice:
     *  - 90 dias (mailbox_retention_days), ou até ela desligar a caixa, ou até
     *    perder o acesso; as entradas do sino desses emails vão com ele;
     *  - só linhas de índice (sem texto, sem expurgo): nada que outro fluxo ou
     *    o expurgo RGPD tenha deixado;
     *  - garantido pela limpeza DIÁRIA, para todas as caixas, em qualquer estado.
     * Marcador => ficheiro onde tem de estar.
     */
    private const MAILBOX_RETENTION = [
        "return \$query->whereNull('proposal_id')->whereNull('body_text')->whereNull('purged_at');" => 'app/Models/ProcessEmail.php',
        "->indexOnly()->where('sent_at','<',now()->subDays(\$days))" => 'app/Services/ProcessEmail/MailboxRetention.php',
        "->whereIn('data->data->email_id',\$gone)->delete();" => 'app/Services/ProcessEmail/MailboxRetention.php',
        // LF-100456 — a triagem de um email do índice vai com ele.
        "DB::table('process_email_suggestions')->whereIn('process_email_id',\$gone)->delete();" => 'app/Services/ProcessEmail/MailboxRetention.php',
        'if(!ProcessEmailAccess::eligible($user)){' => 'app/Services/ProcessEmail/MailboxRetention.php',
        "Schedule::command('process-email:sweep-mailboxes')->dailyAt(" => 'routes/console.php',
        'MailboxRetention::forgetMailbox((int)$user->id);' => 'app/Http/Controllers/ProcessEmailController.php',
        '$this->matcher->refusedForRgpd($headerMap)' => 'app/Services/ProcessEmail/MailboxPoller.php',
        // O índice nunca leva texto nem anexos.
        "returnProcessEmail::create(\$index+['proposal_id'=>null,'matched_by'=>null]);" => 'app/Services/ProcessEmail/ProcessEmailRecorder.php',
    ];

    public function test_the_mailbox_copy_has_its_own_retention_and_it_is_scheduled(): void
    {
        foreach (self::MAILBOX_RETENTION as $marker => $file) {
            $flat = preg_replace('/\s+/', '', file_get_contents(base_path($file)));
            $this->assertStringContainsString(
                preg_replace('/\s+/', '', $marker),
                $flat,
                "A retenção do índice da caixa (LF-100454) perdeu um passo em {$file}: {$marker}",
            );
        }
    }

    /**
     * LF-100512 — a retenção das reuniões da Mida, passo a passo. Marcador =>
     * ficheiro onde tem de estar. Os comportamentos estão provados em
     * MidaMeetingsTest (test_the_purge_command_respects_each_retention); isto garante que o comando continua agendado e que
     * nenhum passo desaparece em silêncio.
     */
    private const MIDA_MEETINGS_RETENTION = [
        "Schedule::command('mida-meetings:purge')->dailyAt(" => 'routes/console.php',
        '$endedBefore($finished(),$recordingCutoff)' => 'app/Console/Commands/PurgeMidaMeetings.php',
        "\$artifacts->deleteCopies(\$m, 'recording')" => 'app/Console/Commands/PurgeMidaMeetings.php',
        "\$artifacts->deleteCopies(\$m, 'transcript')" => 'app/Console/Commands/PurgeMidaMeetings.php',
        '$endedBefore($finished(),$transcriptCutoff)' => 'app/Console/Commands/PurgeMidaMeetings.php',
        "\$counts['events']+=\$events->delete();" => 'app/Console/Commands/PurgeMidaMeetings.php',
        // LF-100582 B1: a conversa da Mida na reunião sai com a transcrição e com a reunião.
        '$m->eraseAssistantConversation();' => 'app/Console/Commands/PurgeMidaMeetings.php',
        '$meeting->eraseAssistantConversation();' => 'app/Models/MidaMeeting.php',
        '->deleteConversation($conversation,purgeOwnerQuarantine:false);' => 'app/Models/MidaMeeting.php',
    ];

    /** LF-1558 — a retenção do Estúdio de Marketing, passo a passo (marcador => ficheiro). */
    private const MARKETING_STUDIO_RETENTION = [
        "Schedule::command('marketing-studio:purge')->dailyAt(" => 'routes/console.php',
        "config('services.marketing_studio.retention_days',365)" => 'app/Console/Commands/PurgeMarketingStudio.php',
        'MarketingStudioGeneration::withTrashed()->where(\'created_at\',\'<\',$cutoff)' => 'app/Console/Commands/PurgeMarketingStudio.php',
        '$row->forceDeleteWithFiles()' => 'app/Console/Commands/PurgeMarketingStudio.php',
        '$this->sweepOrphans($dry)' => 'app/Console/Commands/PurgeMarketingStudio.php',
        "'retention_days'=>max(1,(int)EnvDefault::get('MARKETING_STUDIO_RETENTION_DAYS',365))" => 'config/services.php',
    ];

    public function test_the_marketing_studio_has_its_own_retention_and_it_is_scheduled(): void
    {
        foreach (self::MARKETING_STUDIO_RETENTION as $marker => $file) {
            $flat = preg_replace('/\s+/', '', file_get_contents(base_path($file)));
            $this->assertStringContainsString(
                preg_replace('/\s+/', '', $marker),
                $flat,
                "A retenção do Estúdio de Marketing (LF-1558) perdeu um passo em {$file}: {$marker}",
            );
        }
    }

    /**
     * LF-324 — a retenção dos rascunhos da emissão, passo a passo. Marcador =>
     * ficheiro. Os comportamentos estão provados em ProposalDraftAccountTest;
     * isto garante que nenhum passo desaparece em silêncio.
     */
    private const PROPOSAL_DRAFTS_RETENTION = [
        "Schedule::command('proposals:purge-expired-drafts')->dailyAt(" => 'routes/console.php',
        '$expired->delete();' => 'app/Console/Commands/PurgeExpiredProposalDrafts.php',
        "'payload' => 'encrypted:array'," => 'app/Models/ProposalDraft.php',
        "'expires_at' => now()->addDays(self::RETENTION_DAYS)," => 'app/Models/ProposalDraft.php',
        "FILE_KEYS = ['cc_documents', 'important_document'," => 'app/Models/ProposalDraft.php',
        "ProposalDraft::query()->where('user_id', \$user->getKey())->delete();" => 'app/Models/User.php',
        '\\App\\Models\\ProposalDraft::forgetSessionDraft(' => 'app/Http/Controllers/FundingProposalEmissionController.php',
        "ProposalDraft::forgetSessionDraft(Auth::id(), session()->get('proposal', []));" => 'app/Http/Controllers/InsuranceProposalEmissionController.php',
    ];

    public function test_proposal_drafts_have_their_own_retention_and_it_is_scheduled(): void
    {
        foreach (self::PROPOSAL_DRAFTS_RETENTION as $marker => $file) {
            $flat = preg_replace('/\s+/', '', file_get_contents(base_path($file)));
            $this->assertStringContainsString(
                preg_replace('/\s+/', '', $marker),
                $flat,
                "A retenção dos rascunhos da emissão (LF-324) perdeu um passo em {$file}: {$marker}",
            );
        }
        $this->assertSame(30, \App\Models\ProposalDraft::RETENTION_DAYS, 'decisão do André (26/10): 30 dias');
    }

    public function test_mida_meetings_have_their_own_retention_and_it_is_scheduled(): void
    {
        foreach (self::MIDA_MEETINGS_RETENTION as $marker => $file) {
            $flat = preg_replace('/\s+/', '', file_get_contents(base_path($file)));
            $this->assertStringContainsString(
                preg_replace('/\s+/', '', $marker),
                $flat,
                "A retenção das reuniões da Mida (LF-100512) perdeu um passo em {$file}: {$marker}",
            );
        }

        // E a ata nunca é tocada pelo expurgo (decisão do André, 09/10).
        $purge = file_get_contents(base_path('app/Console/Commands/PurgeMidaMeetings.php'));
        $code = preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $purge);
        $this->assertStringNotContainsString("'minutes'", $code, 'o mida-meetings:purge não pode mexer na ata');
        $this->assertStringNotContainsString('->delete()', str_replace('$events->delete()', '', $code), 'o mida-meetings:purge só apaga eventos, nunca a reunião');
    }

    /**
     * LF-100644 — os outros apagamentos RGPD (não a retirada por processo)
     * também têm de alcançar as cópias da pessoa, e pelo código, nunca pela
     * cascata da FK (MyISAM em dev). Tabela => [ficheiro, marcador].
     * O comportamento está em RgpdErasureCopiesTest; isto é a rede contra
     * apagar a chamada.
     */
    private const OTHER_ERASURE_PURGES = [
        'real_estate_leads (apagamento no Centro de Leads)' => ['app/Http/Controllers/LeadController.php', "\$this->anonymiseRealEstateSource(\$lead);"],
        'mida_messages / mida_message_fragments (apagamento no Centro de Leads)' => ['app/Http/Controllers/LeadController.php', "\$this->purgeMidaLeadEvidence(\$lead, \$deletion);"],
        'mida_messages / mida_message_fragments (repetição a partir de lead_deletions)' => ['app/Console/Commands/ReconcileMidaErasures.php', '$store->purgeLeadEvidence($messageIds, [$leadId])'],
        'mida_memories (repetição a partir de lead_deletions)' => ['app/Console/Commands/ReconcileMidaErasures.php', '$row->eraseMidaMemories()'],
        'candidate_notes (apagar candidato)' => ['app/Models/AcademyCandidate.php', "CandidateNote::where('candidate_id', \$candidate->id)->delete();"],
        'academy_email_history (apagar candidato)' => ['app/Models/AcademyCandidate.php', "AcademyEmailHistory::where('candidate_id', \$candidate->id)->delete();"],
    ];

    public function test_lead_and_candidate_erasures_reach_every_copy_in_code(): void
    {
        foreach (self::OTHER_ERASURE_PURGES as $what => [$file, $marker]) {
            $this->assertStringContainsString(
                preg_replace('/\s+/', '', $marker),
                preg_replace('/\s+/', '', file_get_contents(base_path($file))),
                "O apagamento deixou de alcançar {$what} em {$file}: {$marker}",
            );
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
     * @return array<string, array<int, string>> tabela => colunas de texto/JSON
     */
    private function freeTextColumns(): array
    {
        $rows = DB::select(
            'SELECT table_name AS t, column_name AS c, data_type AS d, column_type AS ct FROM information_schema.columns WHERE table_schema = ?',
            [DB::connection()->getDatabaseName()]
        );

        $tables = [];
        foreach ($rows as $row) {
            // O MariaDB guarda `json` como `longtext`; o MySQL como `json`.
            if (in_array(strtolower($row->d), self::FREE_TEXT_TYPES, true)) {
                $tables[$row->t][] = $row->c;
            }
        }

        return array_intersect_key($tables, $this->allTables());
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
