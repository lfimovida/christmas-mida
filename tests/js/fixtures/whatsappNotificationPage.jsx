// LF-100571 — the REAL notifications page with the WhatsApp notification as
// WhatsAppInboundAlertService stores it: a process with a number, and one
// without (the service then writes the «GC <id>» label). A credit stage change
// is the control for the process links that carry no anchor.
import NotificationsIndex from '@/Pages/Notifications/Index';

const agora = new Date().toISOString();

window.__PAGE_PROPS__ = { unreadNotificationsCount: 0 };
// The page marks an unread notification as read with axios before navigating.
window.axios = { post: () => Promise.resolve({}) };

const PROPOSAL = 'App\\Models\\Proposal';
const notifications = {
    data: [
        {
            id: 'wa-number',
            read_at: agora,
            created_at: agora,
            data: {
                type: 'whatsapp_client_replied',
                title: 'Nova mensagem de WhatsApp — processo nº 5066',
                data: { proposal_id: 333, proposal_number: '5066', reply_until: '01-10-2026 15:29', count: 1 },
                related_model_type: PROPOSAL,
                related_model_id: 333,
            },
        },
        {
            id: 'wa-label',
            read_at: agora,
            created_at: agora,
            data: {
                type: 'whatsapp_client_replied',
                title: 'Nova mensagem de WhatsApp — processo nº GC 412',
                data: { proposal_id: 412, proposal_number: 'GC 412', reply_until: '02-10-2026 10:00', count: 1 },
                related_model_type: PROPOSAL,
                related_model_id: 412,
            },
        },
        {
            id: 'stage',
            read_at: agora,
            created_at: agora,
            data: {
                type: 'funding_stage_changed',
                title: 'Financiamento 5029 mudou para "Escrituras Agendada"',
                data: { proposal_id: 192, proposal_number: '5029', new_stage: 'Escrituras Agendada' },
                related_model_type: PROPOSAL,
                related_model_id: 192,
            },
        },
    ],
    links: [],
};

export default function WhatsAppNotificationPageFixture() {
    return <NotificationsIndex auth={{ user: { name: 'Utilizador Teste', roles: ['CEO'] } }} notifications={notifications} />;
}
