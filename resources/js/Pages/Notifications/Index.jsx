import { Head, Link, router, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";

export default function NotificationsIndex({ auth, notifications }) {
    const { unreadNotificationsCount = 0 } = usePage().props;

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
            'new_lead_created': 'Nova Lead Criada',
            'lead_wants_contact': 'Lead Quer Ser Contactado',
            'contact_form_submitted': 'Formulário de Contacto',
            'recruitment_form_submitted': 'Formulário de Recrutamento',
            'new_funding_proposal': 'Nova Proposta de Financiamento',
            'new_insurance_proposal': 'Nova Proposta de Seguro',
            'proposal_status_changed': 'Estado da Proposta Alterado',
            'funding_stage_changed': 'Estado do Financiamento Alterado',
            'process_note_added': 'Nova Nota no Processo',
            'policy_created': 'Apólice Criada',
            'funding_created': 'Financiamento Escriturado',
            'commission_generated': 'Comissão Gerada',
            'new_user_registered': 'Novo Utilizador Registado',
            'post_training_followup_form_sent': 'Formulário de Acompanhamento Pós-Formação',            'post_training_followup_form_submitted': 'Formulário de Acompanhamento Pós-Formação Submetido',
            'pdeads_eligible': 'Consultor Elegível para PDEADS',
            'trainee_reproved': 'Formando Reprovado',
            'rgpd_consent_expired': 'Consentimento RGPD Expirado',
            'rgpd_consent_confirmed': 'Consentimento RGPD Aceite',
            'rgpd_consent_rejected': 'Consentimento RGPD Recusado',
            'funding_documents_submitted': 'Documentos em validação',
            'funding_documents_approved': 'Documentos Aprovados',
            'funding_documents_rejected': 'Documentos Devolvidos',
            'client_birthday_upcoming': 'Aniversário de Cliente',
            'policy_payment_at_risk': 'Apólice em Risco',
        };
        return titles[type] || 'Notificação';
    };

    const getNotificationMessage = (notification) => {
        const data = notification.data?.data || {};
        const type = notification.data?.type || '';

        switch (type) {
            case 'new_lead_created':
                return `Nova simulação ${data.simulation_type || ''} criada${data.email ? ` por ${data.email}` : ''}`;
            case 'lead_wants_contact':
                return `Cliente quer ser contactado - Simulação ${data.simulation_type || ''}`;
            case 'recruitment_form_submitted':
                return `Nova candidatura recebida${data.nomeCompleto ? ` de ${data.nomeCompleto}` : ''}`;
            case 'new_funding_proposal':
                return `Nova proposta de financiamento${data.client_name ? ` para ${data.client_name}` : ''}`;
            case 'new_insurance_proposal':
                const parts = [];
                if (data.proposal_id) {
                    parts.push(`#${data.proposal_id}`);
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
                return `Proposta #${data.proposal_id || 'N/A'} mudou de "${data.old_status || 'N/A'}" para "${data.new_status || 'N/A'}"`;
            case 'funding_stage_changed':
                return `Financiamento #${data.proposal_id || 'N/A'} mudou para "${data.new_stage || 'N/A'}"`;
            case 'process_note_added': {
                const processRef = data.proposal_number || `#${data.proposal_id || 'N/A'}`;
                const author = data.author_name ? ` por ${data.author_name}` : '';
                const forClient = data.client_name ? ` — ${data.client_name}` : '';
                return `Nova nota no processo ${processRef}${author}${forClient}`;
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
            case 'trainee_reproved':
                return `O/A formando(a) ${data.trainee_name || ''} foi reprovado(a) no teste "${data.quiz_name || ''}" com ${data.score || 0}/${data.max_score || 0} pontos`;
            case 'rgpd_consent_expired': {
                const ref = data.proposal_id ? `#${data.proposal_id}` : '';
                const who = data.client_name ? ` — cliente ${data.client_name}` : '';
                if (data.reason === 'client_explicit') {
                    return `Cliente recusou o consentimento RGPD na proposta ${ref}${who}. Proposta marcada como recusada.`;
                }
                return `Consentimento RGPD não recebido a tempo na proposta ${ref}${who}. Proposta marcada como recusada.`;
            }
            case 'rgpd_consent_confirmed': {
                const ref = data.proposal_number || (data.proposal_id ? `#${data.proposal_id}` : '');
                const who = data.client_name ? ` — ${data.client_name}` : '';
                return `Cliente aceitou o consentimento RGPD na proposta ${ref}${who}`;
            }
            case 'rgpd_consent_rejected': {
                const ref = data.proposal_id ? `#${data.proposal_id}` : '';
                const who = data.client_name ? ` — ${data.client_name}` : '';
                return `Cliente recusou o consentimento RGPD na proposta ${ref}${who}`;
            }
            case 'funding_documents_submitted': {
                const ref = data.proposal_id ? `#${data.proposal_id}` : '';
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
                const ref = data.proposal_id ? `#${data.proposal_id}` : '';
                const who = data.client_name ? ` de ${data.client_name}` : '';
                return `Documentos aprovados na proposta ${ref}${who}`;
            }
            case 'funding_documents_rejected': {
                const ref = data.proposal_id ? `#${data.proposal_id}` : '';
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
                const ref = data.policy_number ? ` ${data.policy_number}` : '';
                const who = data.holder_name ? ` — ${data.holder_name}` : '';
                const days = (data.days_overdue ?? 0) > 0 ? ` (${data.days_overdue} dias em atraso)` : '';
                return `Apólice${ref} em risco de cancelamento${who}${days}`;
            }
            default:
                return 'Nova notificação';
        }
    };

    const handleMarkAllAsRead = () => {
        router.post(route('notifications.mark-all-read'), {}, {
            preserveScroll: true,
        });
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
            case 'new_lead_created':
            case 'lead_wants_contact':
                // Go to simulations page
                router.visit(route('simulate'));
                break;

            case 'contact_form_submitted':
                // Stay on notifications page or go to homepage
                router.visit(route('homepage'));
                break;

            case 'recruitment_form_submitted': {
                const candidateId = data.candidate_id || notification.data?.related_model_id;
                if (candidateId) {
                    router.visit(route('academy.candidates.show', { id: candidateId }));
                } else {
                    router.visit(route('academy.candidates.index'));
                }
                break;
            }

            case 'new_funding_proposal': {
                const processId = data.proposal_id || notification.data?.related_model_id;
                if (processId) {
                    router.visit(route('process.detail', { processId }));
                } else {
                    router.visit(route('processes'));
                }
                break;
            }

            case 'new_insurance_proposal':
            case 'proposal_status_changed': {
                const proposalId = data.proposal_id || notification.data?.related_model_id;
                if (proposalId) {
                    router.visit(route('proposal.review-insurance-specific', { id: proposalId }));
                } else {
                    router.visit(route('proposal.review'));
                }
                break;
            }

            case 'funding_stage_changed':
            case 'funding_created':
            case 'process_note_added':
            case 'rgpd_consent_expired':
            case 'rgpd_consent_confirmed':
            case 'rgpd_consent_rejected':
            case 'funding_documents_submitted':
            case 'funding_documents_approved':
            case 'funding_documents_rejected': {
                // Navigate to the specific process if we have the ID
                const processId = data.proposal_id || notification.data?.related_model_id;
                if (processId) {
                    router.visit(route('process.detail', { processId }));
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
                // Go to commissions financial page
                router.visit(route('commissions.financial'));
                break;

            case 'client_birthday_upcoming':
                // Pre-fill the anniversaries search with the client's NIF so the
                // birthday client is immediately isolated in the list.
                router.visit(route('reminders.anniversaries', data.nif ? { search: data.nif } : {}));
                break;

            case 'policy_payment_at_risk':
                router.visit(route('reminders.at-risk'));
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
    const hasBothTypes = unreadNotifications.length > 0 && readNotifications.length > 0;

    return (
        <>
            <Head title="Notificações" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-gray-800 leading-tight">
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
                                    <p className="text-gray-500 text-sm">
                                        Todas as notificações foram lidas
                                    </p>
                                )}
                            </div>
                            {unreadCount > 0 && (
                                <button
                                    type="button"
                                    onClick={handleMarkAllAsRead}
                                    className="inline-flex items-center gap-2 px-4 py-2 bg-primary text-white text-sm font-medium rounded-lg hover:bg-primary/90 transition-colors"
                                >
                                    Marcar todas como lidas
                                </button>
                            )}
                        </div>

                        <div className="bg-white rounded-lg shadow-sm overflow-hidden">
                            {notifications.data && notifications.data.length > 0 ? (
                                <div className="divide-y divide-gray-200">
                                    {/* Unread notifications first */}
                                    {unreadNotifications.map((notification) => (
                                        <div
                                            key={notification.id}
                                            onClick={() => handleNotificationClick(notification)}
                                            className={`p-6 transition-all duration-200 cursor-pointer border-l-4 ${
                                                !notification.read_at
                                                    ? 'bg-gradient-to-r from-blue-50 to-white !border-primary hover:from-blue-100 hover:shadow-md'
                                                    : 'bg-white border-transparent hover:bg-gray-50 hover:border-gray-200'
                                            }`}
                                        >
                                            <div className="flex items-start justify-between">
                                                <div className="flex-1">
                                                    <div className="flex items-center gap-3 mb-2">
                                                        <h3 className={`text-lg font-semibold ${
                                                            !notification.read_at ? 'text-primary' : 'text-gray-800'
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
                                                        !notification.read_at ? 'text-gray-800' : 'text-gray-600'
                                                    }`}>
                                                        {getNotificationMessage(notification)}
                                                    </p>
                                                    <div className="flex items-center justify-between">
                                                        <p className="text-sm text-gray-500">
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
                                        <div className="px-6 py-3 bg-gray-50 border-t border-gray-200">
                                            <div className="flex items-center gap-3">
                                                <div className="flex-1 h-px bg-gray-300"></div>
                                                <span className="text-xs font-medium text-gray-500 uppercase tracking-wide">
                                                    Notificações Anteriores
                                                </span>
                                                <div className="flex-1 h-px bg-gray-300"></div>
                                            </div>
                                        </div>
                                    )}

                                    {/* Read notifications */}
                                    {readNotifications.map((notification) => (
                                        <div
                                            key={notification.id}
                                            onClick={() => handleNotificationClick(notification)}
                                            className="p-6 transition-all duration-200 cursor-pointer border-l-4 bg-white border-transparent hover:bg-gray-50 hover:border-gray-200"
                                        >
                                            <div className="flex items-start justify-between">
                                                <div className="flex-1">
                                                    <div className="flex items-center gap-3 mb-2">
                                                        <h3 className="text-lg font-semibold text-gray-800">
                                                            {getNotificationTitle(notification)}
                                                        </h3>
                                                    </div>
                                                    <p className="text-gray-600 mb-2">
                                                        {getNotificationMessage(notification)}
                                                    </p>
                                                    <div className="flex items-center justify-between">
                                                        <p className="text-sm text-gray-500">
                                                            {formatDate(notification.created_at)}
                                                        </p>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    ))}

                                    {/* Pagination */}
                                    {notifications.links && notifications.links.length > 3 && (
                                        <div className="px-6 py-4 border-t border-gray-200 flex justify-center gap-2">
                                            {notifications.links.map((link, index) => (
                                                <Link
                                                    key={index}
                                                    href={link.url || '#'}
                                                    className={`px-3 py-1 rounded ${
                                                        link.active
                                                            ? 'bg-primary text-white'
                                                            : link.url
                                                            ? 'bg-gray-100 text-gray-700 hover:bg-gray-200'
                                                            : 'bg-gray-50 text-gray-400 cursor-not-allowed'
                                                    }`}
                                                    dangerouslySetInnerHTML={{ __html: link.label }}
                                                />
                                            ))}
                                        </div>
                                    )}
                                </div>
                            ) : (
                                <div className="p-16 text-center">
                                    <div className="mx-auto w-24 h-24 bg-gray-100 rounded-full flex items-center justify-center mb-4">
                                        <svg className="w-12 h-12 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="1.5" d="M15 17h5l-5 5v-5z"></path>
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="1.5" d="M15 7v5l-5 5V7h5z"></path>
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="1.5" d="M12 2a10 10 0 100 20 10 10 0 000-20z"></path>
                                        </svg>
                                    </div>
                                    <h3 className="text-lg font-medium text-gray-900 mb-1">
                                        Sem notificações
                                    </h3>
                                    <p className="text-gray-500">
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
