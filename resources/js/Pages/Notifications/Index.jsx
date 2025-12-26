import { Head, Link, router } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import { useState } from "react";

export default function NotificationsIndex({ auth, notifications }) {
    const [markingAll, setMarkingAll] = useState(false);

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
            'proposal_status_changed': 'Estado da Proposta Alterado',
            'funding_stage_changed': 'Estado do Financiamento Alterado',
            'policy_created': 'Apólice Criada',
            'funding_created': 'Financiamento Escriturado',
            'commission_generated': 'Comissão Gerada',
            'new_user_registered': 'Novo Utilizador Registado',
            'post_training_followup_form_sent': 'Formulário de Acompanhamento Pós-Formação',
            'post_training_followup_form_submitted': 'Formulário de Acompanhamento Pós-Formação Submetido',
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
            case 'proposal_status_changed':
                return `Proposta #${data.proposal_id || 'N/A'} mudou de "${data.old_status || 'N/A'}" para "${data.new_status || 'N/A'}"`;
            case 'funding_stage_changed':
                return `Financiamento #${data.proposal_id || 'N/A'} mudou para "${data.new_stage || 'N/A'}"`;
            case 'policy_created':
                return `Nova apólice criada: ${data.policy_number || 'N/A'}`;
            case 'funding_created':
                return `Financiamento escriturado: ${data.funding_number || 'N/A'}`;
            case 'post_training_followup_form_sent':
                const typeLabel = data.question_set_type === 'academy' ? 'Academia' : 'Marketing';
                return `Recebeu um novo formulário de acompanhamento pós-formação - ${typeLabel}`;
            case 'post_training_followup_form_submitted':
                const submittedTypeLabel = data.question_set_type === 'academy' ? 'Academia' : 'Marketing';
                return `Um utilizador submeteu um formulário de acompanhamento pós-formação - ${submittedTypeLabel}`;
            default:
                return 'Nova notificação';
        }
    };

    const markAllAsRead = () => {
        setMarkingAll(true);
        router.post(route('notifications.mark-all-read'), {}, {
            preserveScroll: true,
            onFinish: () => setMarkingAll(false),
        });
    };

    const handleNotificationClick = (notification) => {
        // Mark as read if not already read
        if (!notification.read_at) {
            router.post(route('notifications.mark-read', notification.id), {}, {
                preserveState: true,
                preserveScroll: true,
            });
        }

        // Check if this is a recruitment notification
        const notificationType = notification.data?.type;
        const candidateEmail = notification.data?.data?.email;

        if (notificationType === 'recruitment_form_submitted' && candidateEmail) {
            // Find candidate by email and redirect to their detail page
            router.visit(route('academy.candidates.find-by-email', { email: candidateEmail }));
        } else if (notificationType === 'post_training_followup_form_sent') {
            // Redirect to post training followup page
            router.visit(route('my-post-training-followup.index'));
        } else if (notificationType === 'post_training_followup_form_submitted') {
            // For directors, redirect to the post training followup submissions page
            router.visit(route('post-training-followup.index'));
        } else {
            // For other notification types or if no email, redirect to candidates list
            router.visit(route('academy.candidates.index'));
        }
    };

    const unreadCount = notifications.data?.filter(n => !n.read_at)?.length || 0;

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
                        <div className="mb-6 flex justify-between items-center">
                            <div>
                                <h1 className="text-3xl font-bold text-primary">
                                    Notificações
                                </h1>
                                {unreadCount > 0 && (
                                    <p className="text-gray-600 mt-1">
                                        {unreadCount} não lida{unreadCount > 1 ? 's' : ''}
                                    </p>
                                )}
                            </div>
                            {unreadCount > 0 && (
                                <PrimaryButton
                                    onClick={markAllAsRead}
                                    disabled={markingAll}
                                >
                                    {markingAll ? 'A marcar...' : 'Marcar todas como lidas'}
                                </PrimaryButton>
                            )}
                        </div>

                        <div className="bg-white rounded-lg shadow-sm overflow-hidden">
                            {notifications.data && notifications.data.length > 0 ? (
                                <div className="divide-y divide-gray-200">
                                    {notifications.data.map((notification) => (
                                        <div
                                            key={notification.id}
                                            onClick={() => handleNotificationClick(notification)}
                                            className={`p-6 hover:bg-gray-50 transition-colors cursor-pointer ${
                                                !notification.read_at ? 'bg-blue-50' : ''
                                            }`}
                                        >
                                            <div className="flex items-start justify-between">
                                                <div className="flex-1">
                                                    <div className="flex items-center gap-2 mb-1">
                                                        <h3 className="font-bold text-lg text-primary">
                                                            {getNotificationTitle(notification)}
                                                        </h3>
                                                        {!notification.read_at && (
                                                            <span className="w-2 h-2 bg-primary rounded-full"></span>
                                                        )}
                                                    </div>
                                                    <p className="text-gray-700 mb-2">
                                                        {getNotificationMessage(notification)}
                                                    </p>
                                                    <p className="text-sm text-gray-500">
                                                        {formatDate(notification.created_at)}
                                                    </p>
                                                </div>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            ) : (
                                <div className="p-12 text-center">
                                    <p className="text-gray-500 text-lg">
                                        Não tem notificações.
                                    </p>
                                </div>
                            )}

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
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}




