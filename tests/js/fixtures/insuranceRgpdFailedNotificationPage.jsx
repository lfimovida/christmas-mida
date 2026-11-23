// LF-101093 — the REAL notifications page with the bell of an insurance RGPD
// request that did not go out (InsuranceRgpdRequestFailedNotification, payload
// as BaseNotification::toArray stores it) and an older, read entry.
import NotificationsIndex from '@/Pages/Notifications/Index';

const agora = new Date().toISOString();

window.__PAGE_PROPS__ = { unreadNotificationsCount: 1 };
window.axios = { post: () => Promise.resolve({}) };

const notifications = {
    data: [
        {
            id: 'rgpd-failed', read_at: null, created_at: agora,
            data: {
                type: 'insurance_rgpd_request_failed',
                title: 'Pedido RGPD não enviado — proposta Nº 5',
                data: {
                    proposal_id: 5, proposal_number: 'Nº 5', role: '1.ª pessoa segura',
                    reason: 'O servidor de email não respondeu. Tente reenviar mais tarde; se continuar, avise a equipa técnica.',
                },
                related_model_type: 'App\\Models\\Proposal', related_model_id: 5,
            },
        },
        {
            id: 'ticket', read_at: agora, created_at: agora,
            data: { type: 'support_ticket_created', data: { ticket_id: 42 } },
        },
    ],
    links: [],
};

export default function InsuranceRgpdFailedNotificationPageFixture() {
    return <NotificationsIndex auth={{ user: { name: 'Utilizador Teste', roles: ['Consultant'] } }} notifications={notifications} />;
}
