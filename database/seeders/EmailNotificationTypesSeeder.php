<?php

namespace Database\Seeders;

use App\Models\EmailNotificationType;
use App\Models\EmailNotificationSetting;
use Illuminate\Database\Seeder;

class EmailNotificationTypesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $notificationTypes = [
            // Leads & Simulations
            [
                'key' => 'new_lead_created',
                'name' => 'Nova Lead Criada',
                'description' => 'Quando uma simulação pública com informações de contacto é criada',
                'category' => 'leads',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['MarketingDirector', 'OperationsDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            [
                'key' => 'lead_wants_contact',
                'name' => 'Lead Quer Ser Contactado',
                'description' => 'Quando uma simulação tem a opção "Quero ser contactado" marcada',
                'category' => 'leads',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['MarketingDirector', 'OperationsDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],

            // Proposals
            [
                'key' => 'new_insurance_proposal',
                'name' => 'Nova Proposta de Seguro',
                'description' => 'Quando uma proposta de seguro é criada',
                'category' => 'proposals',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['AdministrativeCoordinator', 'FinancialDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            // LF-1113 fase 1b — consentimento RGPD por pessoa nas propostas de seguro.
            // A mesma lista vive na migração 2026_11_17_120100 (bases que só migram).
            [
                'key' => 'insurance_rgpd_consent_request',
                'name' => 'Seguros — Pedido de Consentimento RGPD à Pessoa',
                'description' => 'Email ao tomador / pessoa segura com o link público para dar (ou recusar) o consentimento RGPD de uma proposta de seguro.',
                'category' => 'proposals',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'insurance_rgpd_consent_rejected',
                'name' => 'Seguros — Consentimento RGPD Recusado ou Retirado (Notificação ao Consultor)',
                'description' => 'Avisa o criador e o responsável da proposta de seguro quando uma pessoa recusa (ou retira) o consentimento RGPD.',
                'category' => 'proposals',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            // LF-1773 — autorização de contacto do cliente de seguros.
            // A mesma lista vive na migração 2026_11_19_120000 (bases que só migram).
            [
                'key' => 'insurance_proposal_received_client',
                'name' => 'Seguros — Proposta Recebida: Falta um Passo (Cliente)',
                'description' => 'Email (e WhatsApp, com o modelo aprovado na Meta) ao tomador quando a proposta de seguro é submetida: um só link para confirmar os dados e autorizar o seu tratamento, e escolher como prefere ser contactado (email, WhatsApp ou os dois).',
                'category' => 'proposals',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            // LF-101106 — its policy variant («Reenviar pedido» after issue); also in migration 2026_11_23_120000.
            [
                'key' => 'insurance_policy_issued_client',
                'name' => 'Seguros — Apólice Emitida: Falta um Passo (Cliente)',
                'description' => 'Email (e WhatsApp, com o modelo aprovado na Meta) ao tomador quando o pedido é reenviado depois de emitida a apólice: um só link para confirmar os dados e autorizar o seu tratamento, e escolher como prefere ser contactado.',
                'category' => 'proposals',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'insurance_contact_refused_all',
                'name' => 'Seguros — Cliente Recusou Todas as Formas de Contacto (Notificação ao Consultor)',
                'description' => 'Avisa o criador e o responsável da proposta de seguro quando o cliente recusa o email e o WhatsApp: sem apólice a proposta é cancelada automaticamente; com apólice, nada é cancelado.',
                'category' => 'proposals',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            // LF-1773 (D) — the person contests the emission wizard's CC reading.
            // The same type lives in the migration 2026_11_19_210000.
            [
                'key' => 'insurance_cc_read_contested',
                'name' => 'Seguros — Pessoa Diz que Não Autorizou a Leitura do CC (Notificação ao Consultor)',
                'description' => 'Avisa o consultor que declarou a leitura automática do Cartão de Cidadão no assistente de emissão e o responsável da proposta de seguro quando a pessoa diz, na página RGPD, que não a autorizou. A cópia do CC dessa pessoa é apagada.',
                'category' => 'proposals',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'emission_cc_read_declarer_id',
                ],
            ],
            // LF-1773 (A) — 7 days without the team's erasure. Also in migration 2026_11_19_220000.
            [
                'key' => 'insurance_rgpd_erasure_reminder',
                'name' => 'Seguros — Dados por Apagar Há 7 Dias (Notificação ao Consultor)',
                'description' => 'Lembra o criador e o responsável da proposta de seguro, uma vez, 7 dias depois de uma recusa ou retirada do consentimento RGPD sem a equipa ter confirmado no cartão da proposta se já foi enviada à Real Vida e apagado os dados.',
                'category' => 'proposals',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'new_funding_proposal',
                'name' => 'Nova Proposta de Financiamento',
                'description' => 'Quando uma proposta de financiamento é criada (pública ou interna)',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['AdministrativeCoordinator', 'CreditManager', 'FinancialDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                // LF-1131 — aviso de que entrou uma lead pelo simulador de
                // crédito público (no Centro de Leads, LF-1137). Destinatários
                // por defeito: CEO + CreditManager, que já recebe o
                // new_funding_proposal das leads de crédito vindas do site.
                'key' => 'new_credit_simulation_lead',
                'name' => 'Nova Lead do Simulador de Crédito',
                'description' => 'Quando alguém faz uma simulação no simulador de crédito público e deixa contacto.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'roles',
                    'recipient_roles' => ['CEO', 'CreditManager'],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            [
                // LF-100171 — a pessoa pediu, no passo opcional de contacto do
                // simulador público, para receber a sua simulação por email.
                // Vai para o endereço do formulário (form_email).
                'key' => 'credit_simulation_sent',
                'name' => 'Simulação de Crédito Enviada ao Cliente',
                'description' => 'Quando alguém pede, no simulador de crédito público, para receber a sua simulação por email.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                // LF-100248 — the public financing form creates a lead, not a
                // process; this is its internal alert to management.
                'key' => 'new_financing_request_lead',
                'name' => 'Novo Pedido de Financiamento (site)',
                'description' => 'Quando alguém envia o formulário de financiamento do site. Entra como lead no Centro de Leads.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'roles',
                    'recipient_roles' => ['CEO', 'AdministrativeCoordinator', 'CreditManager', 'FinancialDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            [
                // LF-100054 — uma lead de um anúncio da Meta (lead ads) entrou no
                // Centro de Leads (webhook + meta-leads:process).
                'key' => 'new_meta_lead',
                'name' => 'Nova Lead da Meta (Facebook/Instagram)',
                'description' => 'Quando chega uma lead de um anúncio da Meta (lead ads). Entra como lead no Centro de Leads.',
                'category' => 'leads',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'roles',
                    'recipient_roles' => ['CEO', 'MarketingDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            [
                // LF-100054 (revisão #842) — uma lead da Meta falhou todas as
                // tentativas; o aviso leva só ids (meta-leads:retry para repetir).
                'key' => 'meta_lead_failed',
                'name' => 'Lead da Meta por Tratar (falhou)',
                'description' => 'Quando uma lead de um anúncio da Meta falha todas as tentativas de entrar no Centro de Leads. Leva só ids; tentar de novo com php artisan meta-leads:retry.',
                'category' => 'leads',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'roles',
                    'recipient_roles' => ['CEO', 'MarketingDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            [
                // LF-1131 / LF-1137 — uma lead do simulador de crédito foi
                // atribuída a alguém no Centro de Leads. O destinatário muda a
                // cada atribuição, por isso é user_related sobre
                // assigned_consultant_id (a coluna da Lead) e não uma lista de papéis.
                'key' => 'credit_simulation_lead_assigned',
                'name' => 'Lead do Simulador Atribuída',
                'description' => 'Quando uma lead do simulador de crédito é atribuída a um utilizador no Centro de Leads, avisa quem a recebeu.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => [],
                    'recipient_emails' => [],
                    'user_related_field' => 'assigned_consultant_id',
                ],
            ],
            [
                'key' => 'proposal_status_changed',
                'name' => 'Estado da Proposta Alterado',
                'description' => 'Quando o estado de uma proposta é alterado',
                'category' => 'proposals',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['AdministrativeCoordinator'],
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'proposal_approved',
                'name' => 'Proposta Aprovada',
                'description' => 'Quando uma proposta é aprovada',
                'category' => 'proposals',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => [],
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'proposal_rejected',
                'name' => 'Proposta Rejeitada',
                'description' => 'Quando uma proposta é rejeitada',
                'category' => 'proposals',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => [],
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'proposal_assigned',
                'name' => 'Proposta de Seguro Atribuída',
                'description' => 'Quando um responsável é atribuído (ou reatribuído) a uma proposta de seguro, notifica o novo responsável, o CEO e o seu superior hierárquico.',
                'category' => 'proposals',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CEO'],
                    'recipient_emails' => [],
                    'user_related_field' => 'assigned_id',
                ],
            ],

            // RGPD consent flow (funding proposals)
            [
                'key' => 'rgpd_consent_request',
                'name' => 'Pedido de Consentimento RGPD ao Cliente',
                'description' => 'Email enviado ao cliente com link para aceitar o RGPD após emissão de proposta de financiamento.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'rgpd_consent_reminder',
                'name' => 'Lembrete de Consentimento RGPD Pendente',
                'description' => 'Lembrete automático ao cliente enquanto o consentimento RGPD não é assinado: de 2 em 2 dias (dias 2, 4 e 6) e no último dia do prazo de 7 dias.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'rgpd_consent_rejected',
                'name' => 'Consentimento RGPD Recusado ou Retirado (cliente)',
                'description' => 'Email enviado ao cliente quando o consentimento RGPD é recusado, não é aceite em 7 dias ou é retirado depois de assinado.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'rgpd_consent_expired',
                'name' => 'Consentimento RGPD Recusado, Expirado ou Retirado (equipa)',
                'description' => 'Dispara quando o consentimento RGPD é recusado, expira sem aceitação (após 7 dias sem resposta do cliente) ou é retirado pelo cliente.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CreditManager', 'CEO'],
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'rgpd_consent_confirmed',
                'name' => 'Confirmação de Consentimento RGPD ao Cliente',
                'description' => 'Email enviado ao cliente como prova/recibo de que o consentimento RGPD foi registado com sucesso. Disparado individualmente por titular.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'funding_rgpd_signed',
                'name' => 'RGPD Assinado por Todos (Notificação ao Staff)',
                'description' => 'Disparado quando o último titular (ou sócio-gerente, num crédito a empresa) assina o RGPD. Notifica os responsáveis pelo processo (criador, atribuído, responsável hierárquico) e a gestão de crédito.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CreditManager', 'CEO'],
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'funding_documents_request',
                'name' => 'Pedido de Documentos ao Cliente (Pós-RGPD)',
                'description' => 'Email automático ao 1º titular com link para a página pública de upload dos documentos necessários à análise de crédito.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'funding_documents_reminder',
                'name' => 'Lembrete de Documentos em Falta',
                'description' => 'Lembrete ao cliente enquanto faltarem documentos: dias 5, 10, 15, 20 e 25 e, nos últimos 5 dias do prazo de 30 dias, um aviso diário "está a terminar" (dias 26 a 29) até ao ultimato no dia 30. Se o cliente já submeteu parte dos documentos o processo deixa de ser cancelado automaticamente, e o lembrete passa a semanal até ao dia 90, sem qualquer aviso de prazo. Também pode ser enviado à mão pela equipa a partir do processo.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'funding_documents_expired',
                'name' => 'Processo Cancelado (Documentos não recebidos)',
                'description' => 'Email enviado ao cliente quando o processo é cancelado automaticamente por não ter submetido a documentação nos 30 dias após o pedido de documentos.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'funding_documents_expired_consultant',
                'name' => 'Prazo de Documentos Expirado (Notificação ao Staff)',
                'description' => 'Notifica o consultor e a gestão de crédito quando um processo é cancelado automaticamente por documentação não recebida em 30 dias.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CreditManager', 'CEO'],
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'funding_documents_submitted',
                'name' => 'Cliente Submeteu Documentos para Validação (Notificação ao Staff)',
                'description' => 'Dispara quando o cliente clica "Submeter documentos" e a documentação fica a aguardar validação manual.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CreditManager', 'CEO'],
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'funding_bank_selected',
                'name' => 'Cliente Escolheu o Banco (Notificação ao Staff)',
                'description' => 'Dispara quando o cliente confirma a escolha do banco na página pública de Simulações e Comparações — o processo avança para "Banco Selecionado".',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CreditManager', 'CEO'],
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            // LF-1460 — o pedido dos documentos do imóvel para a avaliação
            // bancária (a migração 2026_10_04_150100 tem as mesmas linhas).
            [
                'key' => 'funding_property_documents_request',
                'name' => 'Pedido de Documentos do Imóvel ao Cliente (Avaliação)',
                'description' => 'Email ao 1.º titular quando escolhe o banco (ou quando a gestora o pede): a lista dos documentos do imóvel que o banco precisa para a avaliação e o link da página de documentos.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            // LF-1101 — «Outros documentos»: a gestora pede documentos
            // opcionais (a migração 2026_10_31_100100 tem a mesma linha).
            [
                'key' => 'funding_additional_docs_request',
                'name' => 'Pedido de Documentos Adicionais ao Cliente (Outros documentos)',
                'description' => 'Email ao 1.º titular quando a gestora acrescenta ao processo pedidos de documentos opcionais («Outros documentos»), com a lista e o link da página de documentos. Um email por gravação.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'funding_property_documents_reminder',
                'name' => 'Lembrete de Documentos do Imóvel em Falta',
                'description' => 'Lembrete ao 1.º titular, 30 dias depois do pedido dos documentos do imóvel ou quando a gestora carrega em «Lembrar cliente», só com os documentos que faltam.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                // LF-1560 — a mesma linha vive na migração 2026_10_30_150000.
                'key' => 'funding_portal_documents_obtained',
                'name' => 'Documentos Obtidos Automaticamente do Portal (Notificação ao Staff)',
                'description' => 'Dispara quando o robô dos portais (AT / Segurança Social) arquiva documentos nos documentos de um titular, com a lista do que foi obtido e do que ainda falta.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CreditManager', 'CEO'],
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                // LF-1560 (fatia 2) — a mesma linha vive na migração 2026_10_30_210000;
                // a descrição, na 2026_11_06_140000 (LF-1628).
                'key' => 'funding_portal_documents_client',
                'name' => 'Documentos Obtidos Automaticamente do Portal (Notificação ao Cliente)',
                'description' => 'Email ao titular quando termina uma sessão do robô dos portais (AT / Segurança Social) aberta na página do pedido de documentos: o que foi obtido, o que tem de carregar à mão, as horas de entrada e saída e a confirmação de que o acesso ao portal foi encerrado. Também quando a sessão é cancelada, expira ou é recusada.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'funding_property_documents_submitted',
                'name' => 'Cliente Enviou os Documentos do Imóvel (Notificação ao Staff)',
                'description' => 'Dispara quando o cliente carrega em «Enviar à gestora» na secção «Imóvel» da página de documentos.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CreditManager', 'CEO'],
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                // LF-100094: o relatório que a Gestora de Crédito envia ao cliente
                // (mapa de simulações + FINEs) passa por este portão. Semeado aqui
                // — e não só na migração 2026_08_14_130000 — para o interruptor se
                // auto-curar se a linha se perder (o entrypoint re-semeia a cada
                // boot). O envio inteiro (cliente + cópias internas) é bloqueado se
                // este tipo estiver desligado.
                'key' => 'client_report_sent',
                'name' => 'Relatório enviado ao cliente',
                'description' => 'Relatório do processo de crédito enviado ao cliente (com o mapa de simulações e as FINEs em anexo). Esta configuração define quem recebe CÓPIA além do cliente (ex.: CEO e responsável hierárquico; o consultor responsável só com a opção própria, desligada por omissão) e desligá-la impede o envio ao cliente.',
                'category' => 'financing',
                'is_active' => true,
                // LF-1526: sem consultor por omissão (a opção é include_assigned).
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CEO'],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            [
                // Recipients are the banks the Gestora de Crédito picks on each
                // process; the recipient rule here only picks internal copies
                // (LF-100188, ProcessManagementController::sendBankEmailCopies).
                'key' => 'documents_sent_to_bank',
                'name' => 'Documentação enviada ao Banco',
                'description' => 'Email da Gestora de Crédito para o banco com a documentação do processo em anexo e o pedido explícito de envio das simulações. Os destinatários são os bancos escolhidos em cada processo; aqui liga-se ou desliga-se o envio e escolhe-se quem recebe cópia interna (por omissão, ninguém).',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    // LF-100188: o banco é o destinatário principal (fixo); isto
                    // define as cópias internas — por omissão, nenhuma.
                    'is_enabled' => true,
                    'recipient_type' => 'emails',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            [
                'key' => 'bank_daily_reminder',
                'name' => 'Lembrete diário ao Banco',
                'description' => 'Lembrete automático diário aos bancos que ainda não responderam, a partir do dia seguinte ao primeiro envio da documentação. Além deste interruptor geral, a automação tem de ser ligada pela Gestora de Crédito processo a processo — por omissão está desligada. Aqui escolhe-se também quem recebe cópia interna (por omissão, ninguém).',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    // LF-100188: o banco é o destinatário principal (fixo); isto
                    // define as cópias internas — por omissão, nenhuma.
                    'is_enabled' => true,
                    'recipient_type' => 'emails',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            // LF-252 — aviso aos bancos quando o cliente retira o RGPD. LF-1598
            // (André, 04/11): LIGADO por omissão nas instalações novas; nas
            // existentes liga-o a migração 2026_11_05_110000, só se a linha
            // ainda estiver como foi semeada. A L&F revê o texto.
            [
                'key' => 'rgpd_withdrawal_bank_notice',
                'name' => 'RGPD — Aviso aos Bancos de Retirada de Consentimento',
                'description' => 'Quando um cliente retira o consentimento RGPD e os dados são apagados, avisa os bancos que receberam o dossier desse processo (RGPD art. 17.º, n.º 2, e art. 19.º) para pararem o tratamento e apagarem os dados, salvo obrigação legal. Os destinatários são os bancos a quem o processo foi enviado; aqui desliga-se o envio, se for preciso, e escolhe-se quem recebe cópia interna. Ligado por omissão.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'emails',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            [
                'key' => 'rgpd_withdrawal_code',
                'name' => 'RGPD — Código de Confirmação da Retirada de Consentimento',
                'description' => 'Código de uso único que o titular ou proprietário pede na página RGPD para confirmar a retirada do consentimento. Vai só para o próprio, sem cópias. Desligado, a página pede o NIF em vez do código, uma confirmação mais fraca.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'funding_documents_rejected',
                'name' => 'Documentação Rejeitada (Notificação ao Cliente)',
                'description' => 'Email ao cliente quando a equipa de crédito rejeita a documentação submetida. Inclui a nota explicativa para o cliente saber o que corrigir.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'funding_documents_rejected_consultant',
                'name' => 'Documentação Devolvida (Notificação ao Consultor)',
                'description' => 'Email ao consultor responsável quando a equipa de crédito devolve a documentação submetida pelo seu cliente. Cópia interna do aviso enviado ao cliente, com link para o detalhe do processo.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'funding_documents_approved',
                'name' => 'Documentação Validada (Notificação ao Cliente)',
                'description' => 'Email ao cliente quando a equipa de crédito aprova a documentação submetida, fechando o ciclo de validação positivamente.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'funding_document_removed_client',
                'name' => 'Documento Validado Removido (Notificação ao Cliente)',
                'description' => 'Email ao cliente quando a equipa de crédito elimina um documento que já tinha sido validado. Avisa o cliente, pelo nome do documento, que precisa de o reenviar (LF-100101).',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],

            // Financing
            [
                'key' => 'funding_stage_changed',
                'name' => 'Estado do Financiamento Alterado',
                'description' => 'Quando o estado de um processo de financiamento é alterado',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CreditManager'],
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'funding_created',
                'name' => 'Financiamento Criado',
                'description' => 'Quando um financiamento é escriturado e o registo Funding é criado',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CreditManager', 'FinancialDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'funding_cancelled',
                'name' => 'Financiamento Cancelado/Descontinuado (Staff)',
                'description' => 'Quando um financiamento é cancelado ou descontinuado. Notifica o consultor e os responsáveis da equipa.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CreditManager'],
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'funding_cancelled_client',
                'name' => 'Financiamento Cancelado/Descontinuado (Cliente)',
                'description' => 'Email ao cliente a informar que a sua proposta de financiamento foi cancelada ou descontinuada.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'funding_deeded',
                'name' => 'Financiamento Escriturado (Staff)',
                'description' => 'Quando um processo de financiamento é escriturado. Notifica o consultor e os responsáveis da equipa.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CreditManager'],
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'funding_approved_client',
                'name' => 'Crédito Aprovado (Cliente)',
                'description' => 'Email ao cliente a avisar que o banco aprovou o crédito e que se segue a escritura.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            // LF-1112 — escritura agendada: contactos do gestor do banco ao
            // cliente e ao consultor (também por migração, 2026_11_01_120000).
            [
                'key' => 'funding_deed_scheduled_client',
                'name' => 'Escritura Agendada — contactos do gestor do banco (Cliente)',
                'description' => 'Quando o processo passa a «Escrituras Agendada»: email ao cliente com o nome, telefone e email do gestor do banco escolhido. Sem gestor registado no processo, nada sai e a Gestora de Crédito é avisada.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false, // LF-1112: liga-se depois de a L&F aprovar o texto
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'funding_deed_scheduled_consultant',
                'name' => 'Escritura Agendada — contactos do gestor do banco (Consultor)',
                'description' => 'Quando o processo passa a «Escrituras Agendada»: o mesmo email com os contactos do gestor do banco, ao consultor do processo.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false, // LF-1112: liga-se depois de a L&F aprovar o texto
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'funding_deeded_client',
                'name' => 'Financiamento Escriturado (Cliente)',
                'description' => 'Email ao cliente a confirmar que o seu financiamento foi escriturado com sucesso.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            // LF-152 — recipients are resolved in code (the assigned GC AND the
            // responsible consultant, two fields), so this row exists for the
            // on/off switch in Definições de Email. Empty roles on purpose:
            // filled roles would send a second, duplicate copy.
            [
                'key' => 'whatsapp_client_replied',
                'name' => 'WhatsApp: mensagem recebida do cliente',
                'description' => 'Quando um cliente envia uma mensagem ou um ficheiro por WhatsApp num processo de crédito. Entra no sino de quem trata do processo (e tem acesso a ele) e, se o email estiver ligado, também por email, com a hora até à qual é possível responder — a Meta só permite resposta em texto livre durante 24 horas.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'roles',
                    'recipient_roles' => [],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            // LF-100372 — email dos processos: o envio a partir da caixa da
            // gestora e o aviso de caixa que deixou de ligar. Destinatários
            // resolvidos em código; as linhas existem para o interruptor.
            [
                'key' => 'process_email_reply',
                'name' => 'Email da gestora enviado a partir do processo',
                'description' => 'Quando a gestora de crédito escreve ou responde a um email no separador de email do processo. Sai da caixa @lfimovida.pt dela, com o token [LF-n] no assunto. Desligado, a plataforma não envia (o fio continua visível).',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'roles',
                    'recipient_roles' => [],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            // LF-1459 — «Enviar email ao cliente» a partir do processo, com
            // anexos e o link de resposta. Destinatários escolhidos no envio;
            // a linha é o interruptor.
            [
                'key' => 'process_client_email',
                'name' => 'Email ao cliente a partir do processo',
                'description' => 'Quando a equipa escreve ao cliente a partir de «Comunicação do processo» → «Enviar email», com anexos (carregados na hora ou documentos do processo) e o botão «Responder com o documento assinado». Sai pela caixa de email de quem envia, se a tiver ligada (e «Email da gestora enviado a partir do processo» estiver ligado); senão, pela plataforma em nome da Gestora de Crédito atribuída (ou dos financiamentos, sem gestora). Desligado, o envio é recusado nos dois caminhos.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'roles',
                    'recipient_roles' => [],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            [
                'key' => 'mailbox_connection_failed',
                'name' => 'Caixa de email da gestora deixou de ligar',
                'description' => 'Avisa a gestora de crédito de que a caixa de email que ligou à plataforma deixou de aceitar a palavra-passe (foi mudada ou expirou) e que os emails dos processos deixaram de ser lidos até ela a voltar a ligar.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'roles',
                    'recipient_roles' => [],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            // LF-100454 — a caixa de email da gestora na página Email.
            [
                'key' => 'mailbox_new_email',
                'name' => 'Email novo na caixa da gestora',
                'description' => 'Quando chega um email novo à caixa de email que a gestora ligou à plataforma. Entra no sino dela (agrupado por remetente e assunto; nunca o texto do email). O email e o push estão desligados por omissão.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'mail_enabled' => false,
                    'recipient_type' => 'roles',
                    'recipient_roles' => [],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            [
                'key' => 'mailbox_email_send',
                'name' => 'Email da gestora enviado a partir da caixa de email',
                'description' => 'Quando a gestora escreve, responde ou encaminha um email na página Email da plataforma, pela SUA caixa. As respostas a um email de um processo seguem o tipo «Email da gestora enviado a partir do processo». Desligado, a plataforma não envia (a caixa continua visível).',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'roles',
                    'recipient_roles' => [],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            [
                'key' => 'process_note_added',
                'name' => 'Nova Nota em Processo de Financiamento',
                'description' => 'Quando um consultor adiciona uma nota num processo de crédito',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CreditManager', 'CEO'],
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],
            [
                'key' => 'process_assigned',
                'name' => 'Processo de Financiamento Atribuído',
                'description' => 'Quando um responsável é atribuído (ou reatribuído) a um processo de financiamento, notifica o novo responsável, o CEO e o seu superior hierárquico.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CEO'],
                    'recipient_emails' => [],
                    'user_related_field' => 'assigned_id',
                ],
            ],
            // LF-148 — assignment-based Gestor(a) de Crédito model. Both types
            // ship DISABLED by default: the prod toggles in
            // /admin/definicoes-email are the real switches.
            [
                'key' => 'gc_process_assigned',
                'name' => 'Processo Atribuído à Gestor(a) de Crédito',
                'description' => 'Quando um processo de crédito é atribuído (ou reatribuído) a uma Gestor(a) de Crédito, notifica a GC atribuída.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    // On by default: a GC who is not told a process was handed to her
                    // has no way of knowing she owns it. The CM copy below stays off —
                    // it is an opt-in for the Super Gestor(a).
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'credit_manager_id',
                ],
            ],
            [
                'key' => 'gc_process_assigned_cm_copy',
                'name' => 'Processo Atribuído à GC (Cópia Super Gestora)',
                'description' => 'Cópia para a Super Gestor(a) de Crédito (CreditManager) quando um processo de crédito é atribuído a uma Gestor(a) de Crédito. Ativável independentemente da notificação à GC.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'roles',
                    'recipient_roles' => ['CreditManager'],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            [
                'key' => 'gc_process_unassigned',
                'name' => 'Processo sem Gestor(a) de Crédito',
                'description' => 'Avisa quem pode atribuir — CEO, Super Gestor(a) e o Diretor(a) de Distrito Júnior da estrutura — quando entra um processo de crédito sem Gestor(a) de Crédito atribuída.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    // On by default, and addressed to everyone who can act on it. The
                    // roles cover the CEO and the Super Gestor(a); the user_related
                    // field resolves the DDJ of that particular structure through the
                    // Proposal::structure_ddj_id accessor, which climbs the supervisor
                    // chain. "mixed" merges both, and the service de-duplicates by
                    // email, so nobody is written to twice.
                    //
                    // Note this is a second message for the CEO and the Super Gestor(a),
                    // who already get new_funding_proposal on every new process — but
                    // that one fires whether or not a gestora was assigned and says
                    // nothing about it. This one fires only when there is a decision to
                    // make, which is the part they act on.
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['CEO', 'CreditManager'],
                    'recipient_emails' => [],
                    'user_related_field' => 'structure_ddj_id',
                ],
            ],
            [
                'key' => 'gc_process_assigned_agent',
                'name' => 'Processo Atribuído a GC (Aviso ao Agente)',
                'description' => 'Avisa o agente associado ao processo (criador) de que o seu processo de crédito já tem Gestor(a) de Crédito, ou de que ela mudou.',
                'category' => 'financing',
                'is_active' => true,
                'default_setting' => [
                    // On by default: a process created outside the credit roles starts
                    // unassigned, so without this the agent never learns who picked it
                    // up. Recipient is the creator — the agent associated with it.
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'creator_id',
                ],
            ],

            // Policies
            [
                'key' => 'policy_created',
                'name' => 'Apólice Criada',
                'description' => 'Quando uma apólice é criada a partir de uma proposta aprovada',
                'category' => 'policies',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['AdministrativeCoordinator', 'FinancialDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => 'user_id',
                ],
            ],
            [
                'key' => 'policy_created_client',
                'name' => 'Seguro Ativo — Pedido de Feedback (Cliente)',
                'description' => 'Email ao tomador do seguro quando a apólice é emitida, a pedir avaliação no Google.',
                'category' => 'policies',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'policy_status_changed',
                'name' => 'Estado da Apólice Alterado',
                'description' => 'Quando o estado de uma apólice é alterado (cancelamento/reativação)',
                'category' => 'policies',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['AdministrativeCoordinator', 'CEO'],
                    'recipient_emails' => [],
                    'user_related_field' => 'user_id',
                ],
            ],

            // Commissions
            [
                'key' => 'commission_generated',
                'name' => 'Comissão Gerada',
                'description' => 'Quando comissões são geradas para um utilizador',
                'category' => 'commissions',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => ['FinancialDirector', 'OperationsDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => 'user_id',
                ],
            ],
            [
                'key' => 'commission_status_changed',
                'name' => 'Estado da Comissão Alterado',
                'description' => 'Quando o estado de uma comissão é alterado',
                'category' => 'commissions',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => [],
                    'recipient_emails' => [],
                    'user_related_field' => 'user_id',
                ],
            ],
            [
                // LF-242: quando o consultor insere (faz upload de) o recibo da sua
                // comissão, a Direção Financeira (Liliana) tem de ser avisada por email.
                // FinancialDirector é a função que consegue abrir o CTA (comissoes/
                // financeira) sem 403 e é como o código trata a Liliana no financeiro.
                'key' => 'commission_receipt_uploaded',
                'name' => 'Recibo de Comissão Inserido',
                'description' => 'Quando um consultor insere (faz upload de) o recibo de uma comissão. Avisa a Direção Financeira para dar seguimento ao pagamento.',
                'category' => 'commissions',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'roles',
                    'recipient_roles' => ['FinancialDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],

            // Reminders (aniversários de clientes + apólices em risco)
            [
                'key' => 'client_birthday_upcoming',
                'name' => 'Aniversário de Cliente',
                'description' => 'Lembrete enviado ao consultor responsável quando se aproxima (ou chega) o aniversário de um cliente da sua carteira.',
                'category' => 'reminders',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => [],
                    'recipient_emails' => [],
                    'user_related_field' => 'user_id',
                ],
            ],
            [
                'key' => 'policy_payment_at_risk',
                'name' => 'Apólice em Risco de Cancelamento',
                'description' => 'Depois de cada Sincronização RVS, avisa o consultor responsável das apólices que entraram em atraso de pagamento, em processo de anulação ou com recibos anulados — um email por consultor, com a lista. Desligado, o aviso fica só no sininho.',
                'category' => 'reminders',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => [],
                    'recipient_emails' => [],
                    'user_related_field' => 'user_id',
                ],
            ],

            [
                // LF-1409 — lembrete mensal (dia 1, 08:30) para rever a Euribor,
                // a TAEG e o Imposto do Selo dos simuladores. CEO + Direção
                // Financeira por decisão do André (20/09). A mesma entrada vive
                // na migração 2026_10_25_090000 — muda as duas.
                'key' => 'simulator_rates_monthly_reminder',
                'name' => 'Lembrete Mensal — Euribor, TAEG e Imposto do Selo',
                'description' => 'No dia 1 de cada mês, lembra de rever os valores usados pelos simuladores: a Euribor do simulador Vida Habitação (Configurações Gerais), o Imposto do Selo e a TAEG (Simulador de Crédito — Valores), com os valores atuais e os links para cada página.',
                'category' => 'reminders',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'roles',
                    'recipient_roles' => ['CEO', 'FinancialDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],

            // System
            [
                // LF-100154 — o destinatário é resolvido em código (sempre o
                // próprio endereço a verificar, User::sendEmailVerificationNotification);
                // a linha existe pelo interruptor. "roles" sem funções para não
                // mandar uma cópia do link a mais ninguém.
                'key' => 'email_verification',
                'name' => 'Verificação do Endereço de Email',
                'description' => 'Quando um utilizador altera o próprio email no perfil: envia-lhe o link para confirmar o endereço novo. Desligado, a alteração de email deixa de exigir verificação (para ninguém ficar sem acesso por um email que não chega).',
                'category' => 'system',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'roles',
                    'recipient_roles' => [],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            [
                'key' => 'new_user_registered',
                'name' => 'Novo Utilizador Registado',
                'description' => 'Quando um novo membro da equipa é registado',
                'category' => 'system',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['OperationsDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => 'user_id',
                ],
            ],
            [
                'key' => 'user_role_changed',
                'name' => 'Função do Utilizador Alterada',
                'description' => 'Quando a função de um utilizador é alterada',
                'category' => 'system',
                'is_active' => true,
                // O envio (StaffController) passa o próprio User afetado como
                // related model. "mixed" + user_related_field='id' faz chegar ao
                // utilizador afetado E ao OperationsDirector (antes: 'user_related'
                // + 'user_id' resolvia 0 destinatários — o User não tem user_id).
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'mixed',
                    'recipient_roles' => ['OperationsDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => 'id',
                ],
            ],

            // LF-100391 — caixa de tickets. Os dois desligados por omissão: o
            // aviso no sino sai sempre, o email só se alguém o ligar aqui. A
            // mesma entrada vive na migração 2026_09_29_120100 — muda as duas.
            [
                'key' => 'support_ticket_created',
                'name' => 'Tickets — Novo Ticket',
                'description' => 'Email a quem gere os tickets (SuperAdmin e CEO) quando alguém abre um ticket.',
                'category' => 'system',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'roles',
                    'recipient_roles' => ['SuperAdmin', 'CEO'],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            [
                'key' => 'support_ticket_updated',
                'name' => 'Tickets — Resposta ou Mudança de Estado',
                'description' => 'Email ao autor do ticket quando lhe respondem ou quando o estado do ticket muda.',
                'category' => 'system',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'user_id',
                ],
            ],
            // LF-100512 — a ata da reunião da Mida, a quem a enviou. Ligado por
            // omissão (decisão do card). A mesma entrada vive na migração
            // 2026_10_09_120100 — muda as duas.
            [
                'key' => 'mida_meeting_minutes',
                'name' => 'Mida — Ata da Reunião',
                'description' => 'Aviso, com o link, a quem enviou a Mida à reunião quando a ata fica pronta (o texto da ata fica na plataforma).',
                'category' => 'system',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false, // LF-100597 — nasce desligado (flag do vídeo)
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'requested_by',
                ],
            ],

            // Public Forms
            [
                'key' => 'contact_form_submitted',
                'name' => 'Formulário de Contacto Submetido',
                'description' => 'Quando alguém submete o formulário de contacto na página "Sobre Nós"',
                'category' => 'system',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'roles',
                    'recipient_roles' => ['MarketingDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            [
                'key' => 'recruitment_form_submitted',
                'name' => 'Formulário de Recrutamento Submetido',
                'description' => 'Quando alguém submete o formulário de recrutamento',
                'category' => 'system',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'roles',
                    'recipient_roles' => ['AcademyDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            [
                // LF-1138 — a mesma entrada vive na migração
                // 2026_11_01_120000_seed_microsite_recruitment_email; muda as duas.
                'key' => 'microsite_recruitment_submitted',
                'name' => 'Candidatura pelo Microsite do Diretor',
                'description' => 'Aviso ao diretor quando alguém se candidata à sua equipa através do seu microsite («Junta-te à minha equipa»).',
                'category' => 'system',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'owner_id',
                ],
            ],
            [
                'key' => 'recruitment_candidate_confirmation',
                'name' => 'Confirmação de Candidatura ao Candidato',
                'description' => 'Email enviado ao candidato confirmando que a candidatura foi recebida.',
                'category' => 'system',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related', // Uses form_email as user_related_field to allow mixing with roles
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email', // Sends to the email from the form
                ],
            ],
            [
                'key' => 'marketing_consent_confirmation',
                'name' => 'Confirmação de Subscrição de Marketing (Double Opt-in)',
                'description' => 'Email de confirmação enviado ao endereço que subscreveu comunicações de marketing. A subscrição só fica ativa depois de confirmada a partir deste email.',
                'category' => 'system',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related', // Sends to the subscriber's own address
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email', // Dynamic email passed by MarketingConsent
                ],
            ],
            [
                // LF-100637 — also registered by migration 2026_11_05_130000.
                'key' => 'public_simulation_access_link',
                'name' => 'Acesso às Simulações (link de uso único)',
                'description' => 'Link de uso único enviado a quem pede, em «Consultar Simulações», para ver as simulações feitas no site com o seu email.',
                'category' => 'system',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email', // The address typed in the lookup
                ],
            ],

            // Academy
            [
                'key' => 'quiz_available',
                'name' => 'Novo Quiz Disponível',
                'description' => 'Quando um quiz é atribuído a um formando ou turma, notifica os formandos.',
                'category' => 'academy',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related', // Uses dynamic email (trainee's email)
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email', // LF-100188: 'form_email' não é um recipient_type (enum)
                ],
            ],
            [
                'key' => 'trainee_registered',
                'name' => 'Formando Registado',
                'description' => 'Quando um candidato é convertido em formando e registado na plataforma.',
                'category' => 'academy',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related', // Uses dynamic email (trainee's email)
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email', // LF-100188: 'form_email' não é um recipient_type (enum)
                ],
            ],
            [
                'key' => 'schedule_created',
                'name' => 'Novo Agendamento Criado',
                'description' => 'Quando um novo agendamento é criado na academia, notifica formandos e formadores envolvidos.',
                'category' => 'academy',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related', // Uses dynamic email
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email', // LF-100188: 'form_email' não é um recipient_type (enum)
                ],
            ],
            // User Management
            [
                'key' => 'user_set_password',
                'name' => 'Definir Password (Novo Utilizador)',
                'description' => 'Email enviado a novos utilizadores para definirem a sua password de acesso à plataforma.',
                'category' => 'system',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related', // Uses the new user's email
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email', // LF-100188: 'form_email' não é um recipient_type (enum)
                ],
            ],
            [
                'key' => 'trainee_set_password',
                'name' => 'Definir Password (Novo Formando)',
                'description' => 'Email enviado a novos formandos da academia para definirem a sua password de acesso.',
                'category' => 'academy',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related', // Uses the trainee's email
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email', // LF-100188: 'form_email' não é um recipient_type (enum)
                ],
            ],
            [
                'key' => 'post_training_followup_form_sent',
                'name' => 'Formulário de Acompanhamento Pós-Formação Enviado',
                'description' => 'Notificação enviada quando um formulário de acompanhamento pós-formação é enviado a um formando ou consultor.',
                'category' => 'academy',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'user_id', // The user who should receive the form
                ],
            ],
            [
                'key' => 'post_training_followup_form_submitted',
                'name' => 'Formulário de Acompanhamento Pós-Formação Submetido',
                'description' => 'Dispara quando um formando submete o formulário de acompanhamento pós-formação.',
                'category' => 'academy',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'sent_by', // The director who sent the form
                ],
            ],
            // LF-306 — notify the DA (Diretor de Academia) when a trainee submits the test.
            [
                'key' => 'test_submitted',
                'name' => 'Formando Submeteu o Teste (Notificação ao DA)',
                'description' => 'Dispara quando um formando submete o teste de avaliação. Notifica o Diretor de Academia (DA).',
                'category' => 'academy',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'roles',
                    'recipient_roles' => ['AcademyDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            // LF-258 — issue the day's document to the trainee once the test is completed.
            [
                'key' => 'academy_day_document_issued',
                'name' => 'Documento da Formação Emitido ao Formando',
                'description' => 'Dispara quando um formando conclui o teste do dia; envia-lhe o documento referente à formação desse dia.',
                'category' => 'academy',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email', // dynamic email (trainee)
                ],
            ],
            // LF-100445 — the module video Mida generated from a script is ready
            // (or failed). Goes to whoever asked for it. The same entry lives in
            // migration 2026_10_27_200100 — change both.
            [
                'key' => 'academy_video_ready',
                'name' => 'Vídeo da Formação Gerado pela Mida',
                'description' => 'Quando o vídeo que a Mida gerou a partir de um guião fica pronto (ou a geração falha). Avisa quem pediu o vídeo no módulo da Academia.',
                'category' => 'academy',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'requested_by',
                ],
            ],
            // LF-261 — trainee moved to the next training after a justified absence.
            [
                'key' => 'academy_absence_advanced',
                'name' => 'Formando Movido para a Próxima Formação',
                'description' => 'Dispara quando um formando com falta justificada é automaticamente movido para a próxima formação. Notifica o formando.',
                'category' => 'academy',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email', // dynamic email (trainee)
                ],
            ],
            // LF-100170 — Academia → Consultor: contrato pré-preenchido, devolução
            // assinada + BI/CC, validação. Desligados por defeito: a L&F liga-os em
            // Admin → Definições de Email quando o texto do contrato estiver fechado.
            [
                'key' => 'academy_contract_ready',
                'name' => 'Contrato de Consultor Pronto para Assinar',
                'description' => 'Dispara quando um formando conclui os testes da Academia com aproveitamento e a minuta do contrato fica disponível. Notifica o formando.',
                'category' => 'academy',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email', // dynamic email (trainee)
                ],
            ],
            [
                'key' => 'academy_contract_received',
                'name' => 'Contrato Assinado Recebido (Notificação à Academia)',
                'description' => 'Dispara quando um formando devolve o contrato assinado e a cópia do BI/CC. Notifica quem valida a assinatura.',
                'category' => 'academy',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'roles',
                    'recipient_roles' => ['AcademyDirector'],
                    'recipient_emails' => [],
                    'user_related_field' => null,
                ],
            ],
            [
                'key' => 'academy_contract_validated',
                'name' => 'Contrato de Consultor Validado',
                'description' => 'Dispara quando a Academia valida a assinatura do contrato contra o BI/CC e o formando passa a consultor com acesso à plataforma. Notifica o formando.',
                'category' => 'academy',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email', // dynamic email (trainee)
                ],
            ],
            [
                'key' => 'academy_contract_rejected',
                'name' => 'Entrega do Contrato Rejeitada',
                'description' => 'Dispara quando a Academia rejeita a entrega (contrato assinado + BI/CC) com motivo. Notifica o formando para voltar a submeter.',
                'category' => 'academy',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => false,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email', // dynamic email (trainee)
                ],
            ],

            // Processos de Imobiliário (LF-1166). A mesma lista vive na migração
            // 2026_09_09_120100 para as bases que só migram; aqui é para
            // instalações novas e testes. Muda numa, muda na outra.
            [
                'key' => 'real_estate_rgpd_consent_request',
                'name' => 'Imobiliário — Pedido de Consentimento RGPD ao Proprietário',
                'description' => 'Email ao proprietário do imóvel com o link público para assinar o consentimento RGPD do processo de imobiliário.',
                'category' => 'real_estate',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'real_estate_listing_contract_request',
                'name' => 'Imobiliário — Pedido do Contrato de Angariação ao Proprietário',
                'description' => 'Email ao proprietário do imóvel com o link público para rever as condições e enviar o contrato de angariação assinado.',
                'category' => 'real_estate',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'real_estate_property_documents_request',
                'name' => 'Imobiliário — Pedido de Documentos do Imóvel ao Proprietário',
                'description' => 'Email ao proprietário do imóvel com a lista de documentos pedidos e o link público para os enviar.',
                'category' => 'real_estate',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'real_estate_property_document_rejected',
                'name' => 'Imobiliário — Documento do Imóvel Rejeitado',
                'description' => 'Email ao proprietário quando o consultor rejeita um documento do imóvel, com o motivo e o link para enviar outro.',
                'category' => 'real_estate',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                // LF-100383 — the round closed with «Concluir e aprovar».
                'key' => 'real_estate_property_documents_approved',
                'name' => 'Imobiliário — Documentos do Imóvel Aprovados',
                'description' => 'Email ao proprietário quando o consultor conclui e aprova os documentos do imóvel.',
                'category' => 'real_estate',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'real_estate_rgpd_consent_confirmed',
                'name' => 'Imobiliário — Confirmação de Consentimento RGPD ao Proprietário',
                'description' => 'Recibo enviado ao proprietário depois de assinar o consentimento RGPD (prova, Art. 7.º).',
                'category' => 'real_estate',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'real_estate_property_documents_submitted',
                'name' => 'Imobiliário — Proprietário Submeteu Documentos (Notificação ao Consultor)',
                'description' => 'Avisa o consultor responsável quando o proprietário submete documentos do imóvel para validação.',
                'category' => 'real_estate',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    // LF-100383 — assigned, else creator, else the CEO.
                    'user_related_field' => 'responsible_consultant_id',
                ],
            ],
            [
                'key' => 'real_estate_rgpd_signed',
                'name' => 'Imobiliário — RGPD Assinado (Notificação ao Consultor)',
                'description' => 'Avisa o consultor responsável pelo processo de imobiliário quando o proprietário assina (ou recusa) o RGPD.',
                'category' => 'real_estate',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'assigned_user_id',
                ],
            ],
            // LF-100244 (F5) — propostas de compra, escolha do proprietário e CPCV.
            [
                'key' => 'real_estate_offer_received',
                'name' => 'Imobiliário — Proposta de Compra Recebida (Notificação ao Consultor)',
                'description' => 'Avisa o consultor responsável quando entra uma proposta de compra pelo link público. A proposta fica RECEBIDA, à espera de ser registada por ele.',
                'category' => 'real_estate',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'assigned_user_id',
                ],
            ],
            [
                'key' => 'real_estate_offer_choice_request',
                'name' => 'Imobiliário — Escolha de Proposta pelo Proprietário',
                'description' => 'Email ao proprietário do imóvel com o link público onde vê as propostas registadas, escolhe uma e descarrega o registo de propostas.',
                'category' => 'real_estate',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'real_estate_cpcv_signature_request',
                'name' => 'Imobiliário — Pedido do CPCV Assinado',
                'description' => 'Email com o link público para enviar o CPCV assinado. O documento que chega por aqui fica RECEBIDO até o consultor o validar.',
                'category' => 'real_estate',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            [
                'key' => 'real_estate_owner_reminder',
                'name' => 'Imobiliário — Lembrete Diário ao Proprietário',
                'description' => 'Lembrete automático diário ao proprietário enquanto a pendência do processo estiver do seu lado (RGPD, contrato de angariação, documentos, propostas). Também usado pelo disparo manual «Dispara o email agora».',
                'category' => 'real_estate',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
            // LF-1772 (fatia 2) — convite para reunião marcada nas Comunicações.
            [
                'key' => 'team_meeting_invite',
                'name' => 'Comunicações — Convite para Reunião ao Cliente',
                'description' => 'Convite enviado ao cliente quando a equipa marca uma reunião (Zoom, Teams ou Google Meet) no separador Comunicações de uma apólice ou de um processo de imobiliário (LF-1772). Leva a ligação e, se a Mida fizer a ata, o pedido de consentimento para gravar.',
                'category' => 'system',
                'is_active' => true,
                'default_setting' => [
                    'is_enabled' => true,
                    'recipient_type' => 'user_related',
                    'recipient_roles' => null,
                    'recipient_emails' => [],
                    'user_related_field' => 'form_email',
                ],
            ],
        ];

        // Internal process notifications (seguros + financiamentos) that should
        // also notify the direct supervisor (responsável hierárquico) of the
        // process consultant. Client-facing and out-of-scope types are excluded.
        $supervisorKeys = [
            'new_funding_proposal',
            'funding_stage_changed',
            'funding_cancelled',
            'funding_deeded',
            'funding_created',
            'funding_documents_submitted',
            'funding_property_documents_submitted',
            'funding_portal_documents_obtained',
            'funding_bank_selected',
            'client_report_sent',
            'funding_documents_rejected_consultant',
            'rgpd_consent_expired',
            'process_note_added',
            'new_insurance_proposal',
            'proposal_status_changed',
            'proposal_approved',
            'proposal_rejected',
            'policy_created',
            'policy_status_changed',
            'process_assigned',
            'proposal_assigned',
            'funding_rgpd_signed',
        ];

        // Keys whose default also notifies the assigned user (responsável atribuído).
        $assignedKeys = [
            'funding_rgpd_signed',
            // LF-1113: recusa/retirada do consentimento do seguro → criador e responsável
            'insurance_rgpd_consent_rejected',
            // LF-1773: o cliente recusou todas as formas de contacto → criador e responsável
            'insurance_contact_refused_all',
            // LF-1773 (D): the declaring consultant and the assigned user
            'insurance_cc_read_contested',
            // LF-1773 (A): the creator and the assigned user
            'insurance_rgpd_erasure_reminder',
        ];

        // LF-100473: keys whose default also notifies the Gestora de Crédito
        // atribuída ao processo (credit_manager_id).
        $creditManagerKeys = [
            'funding_documents_submitted',
            'funding_property_documents_submitted',
            'funding_portal_documents_obtained',
            'funding_rgpd_signed',
            'funding_bank_selected',
            'funding_stage_changed',
            // LF-1462: era destinatária fixa em código; agora é a opção do ecrã.
            'whatsapp_client_replied',
        ];

        foreach ($notificationTypes as $typeData) {
            $defaultSetting = $typeData['default_setting'];
            unset($typeData['default_setting']);

            $notificationType = EmailNotificationType::updateOrCreate(
                ['key' => $typeData['key']],
                $typeData
            );

            // Only create the default setting if one is not already present.
            // Existing settings (default or customized via the admin panel) are preserved.
            EmailNotificationSetting::firstOrCreate(
                ['email_notification_type_id' => $notificationType->id],
                [
                    'is_enabled' => $defaultSetting['is_enabled'],
                    'recipient_type' => $defaultSetting['recipient_type'],
                    'recipient_roles' => $defaultSetting['recipient_roles'],
                    'recipient_emails' => $defaultSetting['recipient_emails'],
                    'user_related_field' => $defaultSetting['user_related_field'],
                    'include_supervisor' => in_array($typeData['key'], $supervisorKeys, true),
                    'include_assigned' => in_array($typeData['key'], $assignedKeys, true),
                    'include_credit_manager' => in_array($typeData['key'], $creditManagerKeys, true),
                    // LF-1468: o push liga-se tipo a tipo no ecrã; nenhum de origem.
                    'push_enabled' => false,
                    // LF-100454: o aviso de email novo nasce só no sino.
                    'mail_enabled' => $defaultSetting['mail_enabled'] ?? true,
                ]
            );
        }
    }
}
