import { useEffect } from "react";
import { Head, Link, router, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Button } from "@/Components/ui/button";
import { rgpdConsentTitle, rgpdConsentMessage } from "@/lib/rgpdConsentLabels";
import { atRiskNoticeUrl, insuranceNotificationTab } from "@/lib/insuranceDetailTabs";

export default function NotificationsIndex({ auth, notifications, highlightId = null }) {
    const { unreadNotificationsCount = 0 } = usePage().props;

    // LF-1468 — o link do push abre a página já a mostrar a notificação.
    useEffect(() => {
        if (!highlightId) return;
        document.getElementById(`notification-${highlightId}`)?.scrollIntoView({ block: 'center' });
    }, [highlightId]);

    const formatDate = (dateString) => {
        if (!dateString) return "N/A";
        try {
            const date = new Date(dateString);
            const now = new Date();
            const diffMs = now - date;
            const diffMins = Math.floor(diffMs / 60000);
            const diffHours = Math.floor(diffMs / 3600000);
            const diffDays = Math.floor(diffMs / 86400000);

            if (diffMins < 1) return "Agora";
            if (diffMins < 60) return `Há ${diffMins} minuto${diffMins > 1 ? 's' : ''}`;
            if (diffHours < 24) return `Há ${diffHours} hora${diffHours > 1 ? 's' : ''}`;
            if (diffDays < 7) return `Há ${diffDays} dia${diffDays > 1 ? 's' : ''}`;

            return date.toLocaleDateString("pt-PT", {
                day: "2-digit",
                month: "2-digit",
                year: "numeric",
                hour: "2-digit",
                minute: "2-digit",
            });
        } catch {
            return dateString;
        }
    };

    const getNotificationTitle = (notification) => {
        const type = notification.data?.type || '';
        const titles = {
            'mida_meeting_information': 'Informação sobre reunião com a MIDA',
            'new_lead_created': 'Nova Lead Criada',
            'lead_wants_contact': 'Lead Quer Ser Contactado',
            'real_estate_campaign_lead': 'Nova Lead de Campanha',
            'contact_form_submitted': 'Formulário de Contacto',
            'recruitment_form_submitted': 'Formulário de Recrutamento',
            'microsite_recruitment_submitted': 'Candidatura pelo Microsite',
            'recruitment_candidate_confirmation': 'Candidatura Recebida',
            'new_funding_proposal': 'Nova Proposta de Financiamento',
            'new_credit_simulation_lead': 'Nova Lead do Simulador de Crédito',
            'new_financing_request_lead': 'Novo Pedido de Financiamento (site)',
            'credit_simulation_lead_assigned': 'Lead do Simulador Atribuída',
            'new_insurance_proposal': 'Nova Proposta de Seguro',
            'proposal_status_changed': 'Estado da Proposta Alterado',
            'proposal_assigned': 'Proposta de Seguro Atribuída',
            // LF-101093 — the RGPD request to a person of an insurance proposal did not go out
            'insurance_rgpd_request_failed': 'Pedido RGPD não enviado',
            'funding_stage_changed': 'Estado do Financiamento Alterado',
            'funding_cancelled': 'Processo Cancelado/Descontinuado',
            'funding_cancelled_client': 'Financiamento Terminado',
            'funding_deeded': 'Processo Escriturado',
            'funding_deeded_client': 'Financiamento Escriturado',
            'funding_deed_scheduled_consultant': 'Escritura Agendada',
            'process_assigned': 'Processo Atribuído',
            'process_note_added': 'Nova Nota no Processo',
            'whatsapp_client_replied': 'Mensagem de WhatsApp',
            // LF-100656 — mensagem num processo recusado por RGPD (não guardada nele)
            'whatsapp_rgpd_refused_inbound': 'WhatsApp num processo recusado (RGPD)',
            'mailbox_connection_failed': 'Caixa de Email Desligada',
            'mailbox_new_email': 'Email Novo',
            'policy_created': 'Apólice Criada',
            'policy_status_changed': 'Estado da Apólice Alterado',
            'funding_created': 'Financiamento Escriturado',
            'commission_generated': 'Comissão Gerada',
            'new_user_registered': 'Novo Utilizador Registado',
            'post_training_followup_form_sent': 'Formulário de Acompanhamento Pós-Formação',
            'post_training_followup_form_submitted': 'Formulário de Acompanhamento Pós-Formação Submetido',
            'pdeads_eligible': 'Consultor Elegível para PDEADS',
            'pdeads_renewal': 'Renovação do Curso PDEADS',
            'trainee_registered': 'Bem-vindo(a) à Academia',
            'trainee_reproved': 'Formando Reprovado',
            'quiz_available': 'Novo Teste de Avaliação',
            'schedule_created': 'Novo Agendamento na Academia',
            'rgpd_consent_request': 'Pedido de Consentimento RGPD',
            'rgpd_consent_reminder': 'Lembrete de Consentimento RGPD',
            'rgpd_consent_expired': 'Consentimento RGPD Expirado',
            'rgpd_consent_confirmed': 'Consentimento RGPD Aceite',
            'rgpd_consent_rejected': 'Consentimento RGPD Recusado',
            'funding_rgpd_signed': 'RGPD Assinado por Todos',
            'funding_documents_request': 'Pedido de Documentos',
            'funding_documents_reminder': 'Lembrete de Documentos',
            'funding_documents_submitted': 'Documentos em validação',
            'funding_bank_selected': 'Banco selecionado',
            'funding_documents_approved': 'Documentos Aprovados',
            'funding_documents_rejected': 'Documentos Devolvidos',
            'funding_documents_rejected_consultant': 'Documentação Devolvida ao Cliente',
            'funding_documents_expired': 'Processo Cancelado — Documentos Não Recebidos',
            'funding_documents_expired_consultant': 'Processo Cancelado — Documentos Não Recebidos',
            'client_birthday_upcoming': 'Aniversário de Cliente',
            'policy_payment_at_risk': 'Apólice em Risco',
            // LF-100391 — caixa de tickets
            'support_ticket_created': 'Novo Ticket',
            'support_ticket_reply': 'Nova Resposta num Ticket',
            'support_ticket_status': 'Estado do Ticket Alterado',
            'dynamic_financial_setting': 'Alteração de variável financeira',
            'support_ticket_escalated': 'Ticket para Suporte Humano',
            'support_ticket_reminder': 'Resposta a Aguardar Confirmação',
            // LF-100445 — vídeo da formação gerado pela Mida
            'academy_video_ready': 'Vídeo da Formação',
        };
        // The backend stores the email subject in data.title (new types always
        // stay readable); the map covers existing types and old notifications,
        // which don't have a stored title.
        // LF-1647: o rótulo dos avisos RGPD segue o motivo, não o tipo.
        const rgpdTitle = rgpdConsentTitle(type, notification.data?.data?.reason);
        if (rgpdTitle) return rgpdTitle;
        if (type === 'policy_payment_at_risk' && Number(notification.data?.data?.count ?? 1) > 1) {
            return 'Apólices em Risco';
        }
        // LF-1459 — a resposta do cliente pelo link do «Enviar email ao
        // cliente» chega pelo mesmo aviso, com o seu próprio título.
        if (type === 'funding_documents_submitted' && notification.data?.data?.signed_reply) {
            return 'Documento assinado recebido';
        }
        return titles[type] || notification.data?.title || 'Notificação';
    };

    const getNotificationMessage = (notification) => {
        const data = notification.data?.data || {};
        const type = notification.data?.type || '';

        switch (type) {
            // LF-101093 — the role, never the person (the bell outlives an RGPD erasure).
            case 'insurance_rgpd_request_failed':
                // UX review: the reason (already in words staff act on) replaces the generic next step.
                return `Proposta ${data.proposal_number || `#${data.proposal_id}`}: o pedido de consentimento RGPD (${data.role || 'uma pessoa'}) não saiu. ${data.reason || 'Abra a proposta e use «Reenviar pedido».'}`;
            case 'dynamic_financial_setting': {
                const variable = { 'rates.euribor_6m': 'Euribor 6 meses', 'rates.euribor_12m': 'Euribor 12 meses', vh_default_euribor: 'Euribor padrão — Vida Habitação', imt_hpp_continente: 'IMT', selo: 'Imposto do Selo' }[data.variable_key] || 'Variável';
                const change = data.provider === 'dre' ? 'revisão legislativa necessária' : `${data.current_value ?? '—'}% → ${data.proposed_value ?? '—'}%`;
                return `${variable}: ${change} (referência ${data.reference_date || 'sem data'}; fonte ${data.provider === 'dre' ? 'DRE' : 'BPstat'})`;
            }
            case 'new_lead_created':
                return `Nova simulação ${data.simulation_type || ''} criada${data.email ? ` por ${data.email}` : ''}`;
            case 'lead_wants_contact':
                return `Cliente quer ser contactado - Simulação ${data.simulation_type || ''}`;
            case 'recruitment_form_submitted':
                return `Nova candidatura recebida${data.nomeCompleto ? ` de ${data.nomeCompleto}` : ''}`;
            case 'microsite_recruitment_submitted':
                return `Nova candidatura pelo seu microsite${data.nomeCompleto ? ` de ${data.nomeCompleto}` : ''}`;
            case 'new_funding_proposal':
                return `Nova proposta de financiamento${data.client_name ? ` para ${data.client_name}` : ''}`;
            case 'new_credit_simulation_lead':
                return `Nova lead do simulador de crédito${data.lead_name ? ` — ${data.lead_name}` : ''}`;
            case 'new_financing_request_lead':
                return data.assigned_name
                    ? `Pedido de financiamento repetido no site${data.lead_name ? ` — ${data.lead_name}` : ''} (lead de ${data.assigned_name})`
                    : `Novo pedido de financiamento no site${data.lead_name ? ` — ${data.lead_name}` : ''}`;
            case 'credit_simulation_lead_assigned':
                return `Foi-lhe atribuída uma lead do simulador${data.lead_name ? ` — ${data.lead_name}` : ''}`;
            case 'new_insurance_proposal':
                const parts = [];
                if (data.proposal_number || data.proposal_id) {
                    parts.push(data.proposal_number || `#${data.proposal_id}`);
                }
                if (data.insurance_type && data.insurance_type !== 'N/A') {
                    parts.push(data.insurance_type);
                }
                if (data.client_name) {
                    parts.push(`para ${data.client_name}`);
                }
                const details = parts.length > 0 ? ` - ${parts.join(' - ')}` : '';
                return `Nova proposta de seguro${details}`;
            case 'proposal_status_changed':
                return `Proposta ${data.proposal_number || `#${data.proposal_id || 'N/A'}`} mudou de "${data.old_status || 'N/A'}" para "${data.new_status || 'N/A'}"`;
            case 'funding_stage_changed':
                return `Financiamento ${data.proposal_number || `#${data.proposal_id || 'N/A'}`} mudou para "${data.new_stage || 'N/A'}"`;
            case 'support_ticket_created':
                return `Foi aberto o ticket ${data.reference || ''}`.trim();
            case 'support_ticket_reply':
                return `Há uma nova resposta no ticket ${data.reference || ''}`.trim();
            case 'support_ticket_status':
                return `O ticket ${data.reference || ''} passou a «${data.status_label || ''}»`;
            case 'support_ticket_escalated':
                return `O ticket ${data.reference || ''} necessita de análise pelo suporte humano`;
            case 'support_ticket_reminder':
                return `Ticket ${data.reference || ''}: a MIDA respondeu à sua dúvida. Confirme se a resposta resolveu a situação.`;
            case 'process_note_added': {
                const processRef = data.proposal_number || `#${data.proposal_id || 'N/A'}`;
                const author = data.author_name ? ` por ${data.author_name}` : '';
                // LF-100516: nunca o nome do cliente (as linhas antigas ainda o têm no data).
                return `Nova nota no processo ${processRef}${author}`;
            }
            case 'mailbox_new_email': {
                // LF-100454 — remetente e assunto (dados da caixa dela), nunca
                // o texto do email. Vários do mesmo remetente/assunto = UMA
                // entrada (count).
                const many = Number(data.count) > 1 ? ` (${data.count} emails)` : '';
                return `Novo email de ${data.from || 'remetente desconhecido'}${data.subject ? ` — ${data.subject}` : ''}${many}`;
            }
            case 'whatsapp_rgpd_refused_inbound': {
                // LF-100656: nunca o texto. A mensagem está na fila, não no processo.
                const processRef = data.proposal_number || `#${data.proposal_id || 'N/A'}`;
                const many = Number(data.count) > 1 ? ` (${data.count} mensagens)` : '';
                return data.queue
                    ? `O cliente do processo nº ${processRef} escreveu por WhatsApp${many}. O processo foi recusado (RGPD): a mensagem não ficou nele e está em «WhatsApp por associar».`
                    : `O cliente do processo nº ${processRef} respondeu por WhatsApp${many}. A resposta ficou retida porque o processo foi recusado (RGPD) e não foi guardada no processo.`;
            }
            case 'mailbox_connection_failed':
                // LF-100372 — a caixa ligada deixou de aceitar a palavra-passe.
                return `A tua caixa ${data.mailbox_email || 'de email'} deixou de estar ligada — volta a ligá-la em Email`;
            case 'whatsapp_client_replied': {
                // LF-1462: nunca o texto nem o nome do cliente. O prazo vem à
                // frente de propósito: a Meta só deixa responder em texto livre
                // durante 24 horas, e é isso que decide se esta notificação
                // ainda serve para alguma coisa quando for lida. Várias
                // mensagens seguidas no mesmo processo são UMA entrada (count).
                const processRef = data.proposal_number || `#${data.proposal_id || 'N/A'}`;
                const many = Number(data.count) > 1 ? ` (${data.count} mensagens)` : '';
                const until = data.reply_until ? ` — responde até ${data.reply_until}` : '';
                return `Nova mensagem de WhatsApp — processo nº ${processRef}${many}${until}`;
            }
            case 'policy_created':
                return `Nova apólice criada: ${data.policy_number || 'N/A'}`;
            case 'funding_created':
                return `Financiamento escriturado: ${data.funding_number || 'N/A'}`;
            case 'post_training_followup_form_sent':
                return 'Recebeu um novo formulário de acompanhamento pós-formação';
            case 'post_training_followup_form_submitted':
                return 'Um utilizador submeteu um formulário de acompanhamento pós-formação';
            case 'pdeads_eligible':
                return `O/A consultor(a) ${data.consultant_name || ''} atingiu ${data.active_policies_count || 5} apólices ativas e está elegível para PDEADS`;
            case 'pdeads_renewal': {
                // LF-1654 — resumo diário: quantos expiraram e quantos entraram na janela.
                const expiredCount = (data.expired || []).length;
                const enteringCount = (data.entering || []).length;
                const parts = [];
                if (expiredCount) parts.push(`${expiredCount} com o curso expirado`);
                if (enteringCount) parts.push(`${enteringCount} a entrar na janela de renovação`);
                return `Curso PDEADS: ${parts.join(' e ') || 'renovações a rever'}`;
            }
            case 'trainee_reproved':
                return `O/A formando(a) ${data.trainee_name || ''} foi reprovado(a) no teste "${data.quiz_name || ''}" com ${data.score || 0}/${data.max_score || 0} pontos`;
            case 'rgpd_consent_expired':
            case 'rgpd_consent_rejected':
                return rgpdConsentMessage(notification.data?.type, data);
            case 'rgpd_consent_confirmed': {
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                const who = data.client_name ? ` — ${data.client_name}` : '';
                return `Cliente aceitou o consentimento RGPD na proposta ${ref}${who}`;
            }
            case 'funding_bank_selected': {
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                const who = data.client_name ? ` ${data.client_name}` : '';
                const bank = data.bank_name ? ` — escolheu o banco ${data.bank_name}` : ' escolheu o banco';
                return `Cliente${who}${bank} no processo ${ref}`;
            }
            case 'funding_documents_submitted': {
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                if (data.signed_reply) {
                    const n = Number(data.documents_count || 1);
                    const who1 = data.client_name ? ` ${data.client_name}` : '';
                    return `Cliente${who1} respondeu com ${n} ${n === 1 ? 'documento assinado' : 'documentos assinados'} no processo ${ref} — por validar`;
                }
                const who = data.client_name ? ` de ${data.client_name}` : '';
                const count = data.documents_count
                    ? (data.documents_total
                        ? ` (${data.documents_count}/${data.documents_total})`
                        : ` (${data.documents_count} documento${data.documents_count > 1 ? 's' : ''})`)
                    : '';
                const verb = data.is_resubmission ? 'adicionou mais documentos' : 'submeteu os documentos';
                return `Cliente${who} ${verb} da proposta ${ref}${count}`;
            }
            case 'funding_documents_approved': {
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                const who = data.client_name ? ` de ${data.client_name}` : '';
                return `Documentos aprovados na proposta ${ref}${who}`;
            }
            case 'funding_documents_rejected': {
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                const who = data.client_name ? ` de ${data.client_name}` : '';
                return `Documentos devolvidos ao cliente na proposta ${ref}${who}`;
            }
            case 'contact_form_submitted':
                return `Nova mensagem de contacto de ${data.name || 'alguém'}${data.email ? ` (${data.email})` : ''}`;
            case 'commission_generated':
                return `Comissão gerada${data.month && data.year ? ` referente a ${data.month}/${data.year}` : ''}`;
            case 'new_user_registered':
                return `Novo utilizador registado: ${data.user_name || 'N/A'}${data.role ? ` (${data.role})` : ''}`;
            case 'client_birthday_upcoming': {
                const who = data.client_name ? ` de ${data.client_name}` : '';
                if ((data.lead_days ?? 0) > 0) {
                    return `Faltam ${data.lead_days} dia(s) para o aniversário${who}`;
                }
                return `Hoje é o aniversário${who}`;
            }
            case 'policy_payment_at_risk': {
                // LF-100307: uma notificação por sincronização RVS, com a lista.
                const count = Number(data.count ?? 1);
                if (count > 1) {
                    return `${count} apólices da sua carteira entraram em risco de cancelamento`;
                }
                const ref = data.policy_number ? ` ${data.policy_number}` : '';
                const who = data.holder_name ? ` — ${data.holder_name}` : '';
                const days = (data.days_overdue ?? 0) > 0 ? ` (${data.days_overdue} dias em atraso)` : '';
                return `Apólice${ref} em risco de cancelamento${who}${days}`;
            }
            case 'funding_cancelled': {
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                const label = data.new_stage === 'Descontinuado' ? 'descontinuado' : 'cancelado';
                const who = data.client_name ? ` — ${data.client_name}` : '';
                const reason = data.cancel_reason ? `. Motivo: ${data.cancel_reason}` : '';
                return `Processo ${ref} ${label}${who}${reason}`;
            }
            case 'funding_deeded': {
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                const who = data.client_name ? ` — ${data.client_name}` : '';
                return `Processo ${ref} escriturado${who}`;
            }
            case 'funding_rgpd_signed': {
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                const who = data.client_name ? ` — ${data.client_name}` : '';
                return `Todos os titulares assinaram o RGPD na proposta ${ref}${who}. O processo avançou para Documentos requisitados.`;
            }
            case 'funding_documents_expired_consultant': {
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                const who = data.client_name ? ` — ${data.client_name}` : '';
                return `Processo ${ref} cancelado automaticamente por não receção dos documentos no prazo${who}`;
            }
            case 'funding_documents_rejected_consultant': {
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                const who = data.client_name ? ` de ${data.client_name}` : '';
                return `Documentação devolvida ao cliente na proposta ${ref}${who}`;
            }
            case 'process_assigned': {
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                const to = data.assigned_to_name ? ` a ${data.assigned_to_name}` : '';
                const by = data.assigned_by_name ? ` por ${data.assigned_by_name}` : '';
                return `Processo ${ref} atribuído${to}${by}`;
            }
            case 'proposal_assigned': {
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                const to = data.assigned_to_name ? ` a ${data.assigned_to_name}` : '';
                const by = data.assigned_by_name ? ` por ${data.assigned_by_name}` : '';
                return `Proposta de seguro ${ref} atribuída${to}${by}`;
            }
            case 'gc_process_assigned': {
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                const who = data.client_name ? ` — ${data.client_name}` : '';
                const by = data.assigned_by_name ? ` por ${data.assigned_by_name}` : '';
                return `Foi-te atribuído o processo ${ref}${who}${by}`;
            }
            case 'gc_process_assigned_cm_copy':
            case 'gc_process_assigned_agent': {
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                const who = data.client_name ? ` — ${data.client_name}` : '';
                const gc = data.gc_name || 'Gestor(a) de Crédito';
                if (data.previous_gc_name) {
                    return `Processo ${ref} passou de ${data.previous_gc_name} para ${gc}${who}`;
                }
                return `Processo ${ref} atribuído a ${gc}${who}`;
            }
            case 'gc_process_unassigned': {
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                const who = data.client_name ? ` — ${data.client_name}` : '';
                const by = data.submitted_by_name ? ` (submetido por ${data.submitted_by_name})` : '';
                return `Processo ${ref} está à espera de Gestor(a) de Crédito${who}${by}`;
            }
            case 'policy_status_changed': {
                const ref = data.policy_number ? ` ${data.policy_number}` : '';
                const from = data.old_status ? ` de "${data.old_status}"` : '';
                return `Apólice${ref} mudou${from} para "${data.new_status || 'N/A'}"`;
            }
            case 'proposal_approved':
            case 'proposal_rejected': {
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                const verb = type === 'proposal_approved' ? 'aprovada' : 'recusada';
                const notes = data.notes ? `. Notas: ${data.notes}` : '';
                return `Proposta ${ref} ${verb}${data.status ? ` (${data.status})` : ''}${notes}`;
            }
            case 'commission_status_changed': {
                const period = data.month && data.year ? ` de ${data.month}/${data.year}` : '';
                const from = data.old_status ? ` de "${data.old_status}"` : '';
                return `Comissão${period} mudou${from} para "${data.new_status || 'N/A'}"`;
            }
            case 'user_role_changed': {
                const who = data.user_name ? `${data.user_name}` : 'Utilizador';
                const from = data.old_role ? ` de "${data.old_role}"` : '';
                return `${who} mudou${from} para o cargo "${data.new_role || 'N/A'}"`;
            }
            case 'quiz_available':
                return `Novo teste de avaliação disponível${data.quiz_title ? `: ${data.quiz_title}` : ''}`;
            case 'schedule_created':
                return `Novo agendamento na Academia${data.schedule_title ? `: ${data.schedule_title}` : ''}`;
            case 'real_estate_campaign_lead':
                return `Nova lead da campanha «${data.campaign_name || ''}»${data.lead_name ? `: ${data.lead_name}` : ''} — Processo ${data.process_number || ''}`;
            case 'real_estate_property_documents_submitted': {
                const n = (data.submitted || []).length;
                const docs = n === 1 ? '1 documento' : `${n} documentos`;
                return `O proprietário enviou ${docs} para validar — Processo ${data.process_number || ''}`;
            }
            case 'real_estate_rgpd_signed':
                return `${data.client_name || 'O proprietário'} ${data.rejected ? 'recusou' : 'assinou'} o RGPD — Processo ${data.process_number || ''}`;
            case 'real_estate_offer_received': {
                const who = data.buyer_name ? ` de ${data.buyer_name}` : '';
                const amount = data.amount_formatted ? ` por ${data.amount_formatted}` : '';
                return `Proposta de compra${who}${amount}, por registar — Processo ${data.process_number || ''}`;
            }
            case 'trainee_registered':
                return 'Foste registado(a) na Academia L&F. Consulta os teus agendamentos e testes.';
            case 'simulator_rates_monthly_reminder':
                return 'Rever os valores dos simuladores: a Euribor do Vida Habitação, o Imposto do Selo e a TAEG.';
            case 'academy_video_ready':
                return data.status === 'failed'
                    ? `A Mida não conseguiu gerar «${data.titulo || 'o vídeo'}»${data.module_name ? ` (${data.module_name})` : ''}.`
                    : `«${data.titulo || 'O vídeo'}» já está no módulo${data.module_name ? ` ${data.module_name}` : ''}.`;
            case 'mida_meeting_information':
                return notification.data?.message;

            default: {
                // Fallback: compose a description from the common payload
                // fields instead of the generic "Nova notificação".
                const parts = [];
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                if (ref) parts.push(`Processo ${ref}`);
                if (data.policy_number) parts.push(`Apólice ${data.policy_number}`);
                if (data.client_name) parts.push(data.client_name);
                if (data.new_stage) parts.push(`Estado: ${data.new_stage}`);
                if (data.new_status) parts.push(`Estado: ${data.new_status}`);
                if (parts.length) return parts.join(' — ');
                return notification.data?.title || 'Consulta os detalhes na plataforma.';
            }
        }
    };

    const handleMarkAllAsRead = () => {
        router.post(route('notifications.mark-all-read'), {}, {
            preserveScroll: true,
        });
    };

    // LF-101093 (UX review) — Enter or Space on a focused entry does what a click does.
    const openByKey = (event, notification) => {
        if (event.target !== event.currentTarget || (event.key !== 'Enter' && event.key !== ' ')) return;
        event.preventDefault();
        handleNotificationClick(notification);
    };

    const handleNotificationClick = (notification) => {
        // Fire-and-forget axios so the request isn't cancelled by the router.visit below
        // (Inertia aborts its own pending requests when a new visit starts).
        if (!notification.read_at) {
            window.axios.post(route('notifications.mark-read', notification.id)).catch(() => {});
        }

        // Navigate based on notification type
        const notificationType = notification.data?.type;
        const data = notification.data?.data || {};

        switch (notificationType) {
            case 'dynamic_financial_setting':
                router.visit(route('admin.dynamic-settings.index', { proposal: data.proposal_id }));
                break;
            case 'new_lead_created':
            case 'lead_wants_contact':
                // Go to simulations page
                router.visit(route('simulate'));
                break;

            case 'support_ticket_created':
            case 'support_ticket_reply':
            case 'support_ticket_status':
            case 'support_ticket_escalated':
            case 'support_ticket_reminder': {
                const ticketId = data.ticket_id || notification.data?.related_model_id;
                router.visit(ticketId ? route('tickets.show', ticketId) : route('tickets.index'));
                break;
            }

            case 'contact_form_submitted':
                // Stay on notifications page or go to homepage
                router.visit(route('homepage'));
                break;

            case 'real_estate_campaign_lead':
                router.visit(data.lead_id ? route('leads.show', { id: data.lead_id }) : route('leads.index'));
                break;

            // The real-estate notifications that reach the bell all point at the process.
            case 'real_estate_property_documents_submitted':
            case 'real_estate_rgpd_signed':
            case 'real_estate_offer_received': {
                const processId = notification.data?.related_model_id;
                router.visit(processId ? route('real-estate.process.detail', { id: processId }) : route('homepage'));
                break;
            }

            case 'recruitment_form_submitted':
            case 'microsite_recruitment_submitted': {
                const candidateId = data.candidate_id || notification.data?.related_model_id;
                if (candidateId) {
                    router.visit(route('academy.candidates.show', { id: candidateId }));
                } else {
                    router.visit(route('academy.candidates.index'));
                }
                break;
            }

            case 'new_financing_request_lead': {
                const leadId = data.lead_id || notification.data?.related_model_id;
                router.visit(leadId ? route('leads.show', leadId) : route('leads.index'));
                break;
            }

            case 'new_funding_proposal': {
                const processId = data.proposal_id || notification.data?.related_model_id;
                if (processId) {
                    router.visit(route('process.detail.by-id', { id: processId }));
                } else {
                    router.visit(route('processes'));
                }
                break;
            }

            case 'new_insurance_proposal':
            case 'proposal_status_changed':
            case 'proposal_assigned':
            case 'proposal_approved':
            case 'proposal_rejected':
            case 'insurance_rgpd_request_failed':
            // U20: they had no case, so a click did nothing.
            case 'insurance_rgpd_consent_rejected':
            case 'insurance_cc_read_contested':
            case 'insurance_rgpd_erasure_reminder':
            case 'insurance_contact_refused_all': {
                const proposalId = data.proposal_id || notification.data?.related_model_id;
                // LF-100389 (R1): on the tab holding what the notice is about
                // («Pedido RGPD não enviado» → «Pessoas e RGPD»); Resumo otherwise.
                const tab = insuranceNotificationTab(notificationType);
                if (proposalId) {
                    router.visit(route('proposal.review-insurance-specific', { id: proposalId, ...(tab ? { tab } : {}) }));
                } else {
                    router.visit(route('proposal.review'));
                }
                break;
            }

            case 'funding_stage_changed':
            case 'funding_created':
            case 'funding_cancelled':
            case 'funding_deeded':
            case 'funding_rgpd_signed':
            case 'process_note_added':
            case 'process_assigned':
            case 'rgpd_consent_expired':
            case 'rgpd_consent_confirmed':
            case 'rgpd_consent_rejected':
            case 'funding_documents_submitted':
            case 'funding_portal_documents_obtained':
            case 'funding_bank_selected':
            case 'funding_documents_approved':
            case 'funding_documents_rejected':
            case 'funding_documents_rejected_consultant':
            case 'funding_documents_expired_consultant':
            case 'gc_process_assigned':
            case 'gc_process_assigned_agent':
            case 'gc_process_assigned_cm_copy':
            case 'gc_process_unassigned': {
                // Navigate to the specific process if we have the ID
                const processId = data.proposal_id || notification.data?.related_model_id;
                if (processId) {
                    router.visit(route('process.detail.by-id', { id: processId }));
                } else {
                    router.visit(route('processes'));
                }
                break;
            }

            case 'whatsapp_rgpd_refused_inbound':
                // LF-100656: a mensagem ficou na fila, não no processo. Quem
                // não abre a fila fica nas notificações.
                if (data.queue) {
                    router.visit(route('whatsapp-unmatched.index'));
                }
                break;

            case 'whatsapp_client_replied': {
                // LF-1462: directo à conversa, não ao topo do processo.
                // LF-100571: by the number, never through /por-id/ — Inertia drops
                // the hash on a redirect, and the page opened on «Resumo».
                // «GC <id>» is the label the service writes when there is no
                // number, not a detail key: that case keeps the id entry.
                // The id goes along so a number reused after the process was
                // deleted is refused (404) instead of opening another process.
                const processId = data.proposal_id || notification.data?.related_model_id;
                const number = String(data.proposal_number || '');
                if (number && !number.startsWith('GC ')) {
                    router.visit(route('process.detail', { processId: number, ...(processId ? { id: processId } : {}) }) + '#conversa-whatsapp');
                } else if (processId) {
                    router.visit(route('process.detail.by-id', { id: processId }) + '#conversa-whatsapp');
                } else {
                    router.visit(route('processes'));
                }
                break;
            }

            case 'policy_created': {
                const proposalId = data.proposal_id || notification.data?.related_model_id;
                if (proposalId) {
                    router.visit(route('proposal.review-insurance-specific', { id: proposalId }));
                } else {
                    router.visit(route('proposal.review'));
                }
                break;
            }

            case 'commission_generated':
            case 'commission_status_changed':
                // Go to commissions financial page
                router.visit(route('commissions.financial'));
                break;

            case 'user_role_changed': {
                const userId = data.user_id || notification.data?.related_model_id;
                if (userId) {
                    router.visit(route('staff.edit', userId));
                } else {
                    router.visit(route('homepage'));
                }
                break;
            }

            case 'client_birthday_upcoming':
                // Pre-fill the anniversaries search with the client's NIF so the
                // birthday client is immediately isolated in the list.
                router.visit(route('reminders.anniversaries', data.nif ? { search: data.nif } : {}));
                break;

            case 'mailbox_connection_failed':
                router.visit(route('process-email.inbox'));
                break;

            case 'mailbox_new_email':
                // O email mais recente do grupo (caminho relativo do servidor).
                router.visit(data.url || route('process-email.inbox'));
                break;

            case 'policy_payment_at_risk':
                // A apólice (quando é só uma) ou «Apólices em Risco» — o destino
                // vem do servidor, como caminho relativo (LF-100307). LF-100389:
                // a apólice abre em «Recibos», também nos avisos de antes dos separadores.
                router.visit(atRiskNoticeUrl(data.url) || route('reminders.at-risk'));
                break;

            case 'mida_meeting_information':
                window.location.assign(route('privacy-policy'));
                break;
            case 'new_user_registered':
                // Stay on notifications or go to homepage
                router.visit(route('homepage'));
                break;

            case 'post_training_followup_form_sent':
                // Go to user's post training followup
                router.visit(route('my-post-training-followup.index'));
                break;

            case 'post_training_followup_form_submitted':
                // Go to post training followup submissions (for directors)
                router.visit(route('post-training-followup.index'));
                break;

            case 'pdeads_eligible':
                router.visit(route('pdeads.eligible'));
                break;

            case 'pdeads_renewal':
                router.visit(route('pdeads.eligible') + '#renovacao');
                break;

            case 'policy_status_changed': {
                const policyId = data.policy_id || notification.data?.related_model_id;
                if (policyId) {
                    router.visit(route('proposal.review-policy', { id: policyId }));
                } else {
                    router.visit(route('proposal.review'));
                }
                break;
            }

            // Academy types: today they are only sent by email (recipient is a
            // raw address, so no bell record), but the mapping is ready for
            // the day the settings route them to users. Payloads carry no ids —
            // navigate to the index pages.
            case 'quiz_available':
                router.visit(route('academy.quizzes.index'));
                break;

            case 'schedule_created':
            case 'trainee_registered':
                router.visit(route('academy.schedule.index'));
                break;

            // LF-1409: only CEO/SuperAdmin can open the settings pages; for
            // everyone else (Financial Director) the click stays here.
            case 'simulator_rates_monthly_reminder': {
                const roles = (auth?.user?.roles || []).map((r) => r?.name ?? r);
                if (roles.includes('CEO') || roles.includes('SuperAdmin')) {
                    router.visit(route('admin.credit-simulator-settings.index'));
                }
                break;
            }

            // LF-100445 — só a gestão da Academia pede vídeos; a rota é dela.
            case 'academy_video_ready':
                if (data.module_id) {
                    router.visit(route('academy.modules.edit', data.module_id));
                }
                break;

            case 'trainee_reproved':
                if (data.trainee_user_id) {
                    router.visit(route('staff.edit', data.trainee_user_id));
                } else {
                    router.visit(route('homepage'));
                }
                break;

            default:
                // Stay on notifications page for unknown types
                break;
        }
    };

    const unreadCount = unreadNotificationsCount;

    // Separate unread and read notifications for better visual organization
    const unreadNotifications = notifications.data?.filter(n => !n.read_at) || [];
    const readNotifications = notifications.data?.filter(n => n.read_at) || [];
    // LF-100354 — a 1.ª notificação mostrada (as por ler vêm primeiro) não pode
    // ficar por baixo do aviso de cookies em repouso (CookieConsentBanner).
    const firstShownId = (unreadNotifications[0] ?? readNotifications[0])?.id;
    const hasBothTypes = unreadNotifications.length > 0 && readNotifications.length > 0;

    return (
        <>
            <Head title="Notificações" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                        Notificações
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-4xl mx-auto sm:px-6 lg:px-8">
                        <div className="mb-8 flex justify-between items-start">
                            <div>
                                <h1 className="text-3xl font-bold text-primary mb-2">
                                    Notificações
                                </h1>
                                {unreadCount > 0 ? (
                                    <div className="flex items-center gap-2">
                                        <div className="flex items-center gap-2 px-3 py-1 bg-primary/10 rounded-full">
                                            <span className="w-2 h-2 bg-primary rounded-full animate-pulse"></span>
                                            <span className="text-primary font-medium">
                                                {unreadCount} por ler
                                            </span>
                                        </div>
                                    </div>
                                ) : (
                                    <p className="text-neutral-600 text-sm">
                                        Todas as notificações foram lidas
                                    </p>
                                )}
                            </div>
                            {unreadCount > 0 && (
                                <Button variant="dark"
                                    type="button"
                                    onClick={handleMarkAllAsRead}
                                >
                                    Marcar todas como lidas
                                </Button>
                            )}
                        </div>

                        <div className="bg-white rounded-lg shadow-sm overflow-hidden">
                            {notifications.data && notifications.data.length > 0 ? (
                                <div className="divide-y divide-neutral-100">
                                    {/* Unread notifications first */}
                                    {unreadNotifications.map((notification) => (
                                        <div
                                            key={notification.id}
                                            id={`notification-${notification.id}`}
                                            data-lf-keep-above-cookies={notification.id === firstShownId ? '' : undefined}
                                            onClick={() => handleNotificationClick(notification)}
                                            // LF-101093 (UX review): reachable and openable by keyboard, as a click.
                                            role="link"
                                            tabIndex={0}
                                            onKeyDown={(event) => openByKey(event, notification)}
                                            className={`p-6 transition-all duration-200 cursor-pointer border-l-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary ${
                                                notification.id === highlightId ? 'ring-2 ring-inset ring-primary ' : ''
                                            }${
                                                !notification.read_at
                                                    ? 'bg-gradient-to-r from-blue-50 to-white !border-primary hover:from-blue-100 hover:shadow-lg'
                                                    : 'bg-white border-transparent hover:bg-neutral-50 hover:border-neutral-100'
                                            }`}
                                        >
                                            <div className="flex items-start justify-between">
                                                <div className="flex-1">
                                                    <div className="flex items-center gap-3 mb-2">
                                                        <h3 className={`text-lg font-semibold ${
                                                            !notification.read_at ? 'text-primary' : 'text-neutral-900'
                                                        }`}>
                                                            {getNotificationTitle(notification)}
                                                        </h3>
                                                        {!notification.read_at && (
                                                            <div className="flex items-center gap-1">
                                                                <span className="w-3 h-3 bg-primary rounded-full animate-pulse"></span>
                                                                <span className="text-xs font-medium text-primary">Novo</span>
                                                            </div>
                                                        )}
                                                    </div>
                                                    <p className={`mb-2 ${
                                                        !notification.read_at ? 'text-neutral-900' : 'text-neutral-700'
                                                    }`}>
                                                        {getNotificationMessage(notification)}
                                                    </p>
                                                    <div className="flex items-center justify-between">
                                                        <p className="text-sm text-neutral-600">
                                                            {formatDate(notification.created_at)}
                                                        </p>
                                                        {/* {!notification.read_at && (
                                                            <span className="text-xs px-2 py-1 bg-primary/10 text-primary rounded-full font-medium">
                                                                Por ler
                                                            </span>
                                                        )} */}
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    ))}

                                    {/* Separator between unread and read notifications */}
                                    {hasBothTypes && (
                                        <div className="px-6 py-3 bg-neutral-50 border-t border-neutral-100">
                                            <div className="flex items-center gap-3">
                                                <div className="flex-1 h-px bg-neutral-200"></div>
                                                <span className="text-xs font-medium text-neutral-600 uppercase tracking-wide">
                                                    Notificações Anteriores
                                                </span>
                                                <div className="flex-1 h-px bg-neutral-200"></div>
                                            </div>
                                        </div>
                                    )}

                                    {/* Read notifications */}
                                    {readNotifications.map((notification) => (
                                        <div
                                            key={notification.id}
                                            id={`notification-${notification.id}`}
                                            data-lf-keep-above-cookies={notification.id === firstShownId ? '' : undefined}
                                            onClick={() => handleNotificationClick(notification)}
                                            // LF-101093 (UX review): reachable and openable by keyboard, as a click.
                                            role="link"
                                            tabIndex={0}
                                            onKeyDown={(event) => openByKey(event, notification)}
                                            className={`p-6 transition-all duration-200 cursor-pointer border-l-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary bg-white border-transparent hover:bg-neutral-50 hover:border-neutral-100${
                                                notification.id === highlightId ? ' ring-2 ring-inset ring-primary' : ''
                                            }`}
                                        >
                                            <div className="flex items-start justify-between">
                                                <div className="flex-1">
                                                    <div className="flex items-center gap-3 mb-2">
                                                        <h3 className="text-lg font-semibold text-neutral-900">
                                                            {getNotificationTitle(notification)}
                                                        </h3>
                                                    </div>
                                                    <p className="text-neutral-700 mb-2">
                                                        {getNotificationMessage(notification)}
                                                    </p>
                                                    <div className="flex items-center justify-between">
                                                        <p className="text-sm text-neutral-600">
                                                            {formatDate(notification.created_at)}
                                                        </p>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    ))}

                                    {/* Pagination */}
                                    {notifications.links && notifications.links.length > 3 && (
                                        <div className="px-6 py-4 border-t border-neutral-100 flex justify-center gap-2">
                                            {notifications.links.map((link, index) => (
                                                <Link
                                                    key={index}
                                                    href={link.url || '#'}
                                                    className={`px-3 py-1 rounded-full ${
                                                        link.active
                                                            ? 'bg-primary text-white'
                                                            : link.url
                                                            ? 'bg-neutral-50 text-neutral-800 hover:bg-neutral-100'
                                                            : 'bg-neutral-50 text-neutral-600 cursor-not-allowed'
                                                    }`}
                                                    dangerouslySetInnerHTML={{ __html: link.label }}
                                                />
                                            ))}
                                        </div>
                                    )}
                                </div>
                            ) : (
                                <div className="p-16 text-center">
                                    <div className="mx-auto w-24 h-24 bg-neutral-50 rounded-full flex items-center justify-center mb-4">
                                        <svg className="w-12 h-12 text-neutral-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="1.5" d="M15 17h5l-5 5v-5z"></path>
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="1.5" d="M15 7v5l-5 5V7h5z"></path>
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="1.5" d="M12 2a10 10 0 100 20 10 10 0 000-20z"></path>
                                        </svg>
                                    </div>
                                    <h3 className="text-lg font-medium text-neutral-900 mb-1">
                                        Sem notificações
                                    </h3>
                                    <p className="text-neutral-600">
                                        Não tem notificações neste momento.
                                    </p>
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}
