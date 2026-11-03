// LF-1560 — the REAL notifications page with the portal robot's notice as the
// server stores it (BaseNotification::toArray).
import NotificationsIndex from '@/Pages/Notifications/Index';

const agora = new Date().toISOString();

window.__PAGE_PROPS__ = { unreadNotificationsCount: 1 };
// The page marks the notification as read with axios before navigating.
window.axios = { post: () => Promise.resolve({}) };

const notifications = {
    data: [
        {
            id: 'portal',
            read_at: null,
            created_at: agora,
            data: {
                type: 'funding_portal_documents_obtained',
                title: 'Documentos obtidos automaticamente para o processo N.º 5037',
                data: {
                    proposal_id: 243,
                    proposal_number: '5037',
                    client_name: 'Ana Ferreira',
                    obtained_documents: ['Comprovativo de entrega do IRS'],
                    failed_documents: [],
                    missing_documents: [],
                },
                related_model_type: 'App\\Models\\Proposal',
                related_model_id: 243,
            },
        },
    ],
    links: [],
};

export default function PortalDocumentsNotificationPageFixture() {
    const roles = window.__ROLES__ || ['CreditManager'];
    return <NotificationsIndex auth={{ user: { name: 'Utilizador Teste', roles } }} notifications={notifications} />;
}
