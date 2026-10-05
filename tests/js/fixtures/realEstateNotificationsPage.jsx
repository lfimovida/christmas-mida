// LF-100387 — the REAL notifications page (where the bell leads) with the three
// real-estate notifications that reach a user: documents sent by the owner,
// RGPD signed or refused, and a purchase offer received. Payloads as the
// server stores them (BaseNotification::toArray).
import NotificationsIndex from '@/Pages/Notifications/Index';

const agora = new Date().toISOString();

window.__PAGE_PROPS__ = { unreadNotificationsCount: 3 };
// The page marks the notification as read with axios before navigating.
window.axios = { post: () => Promise.resolve({}) };

const PROCESS = 'App\\Models\\RealEstateProcess';
const notifications = {
    data: [
        {
            id: 'docs',
            read_at: null,
            created_at: agora,
            data: {
                type: 'real_estate_property_documents_submitted',
                title: 'Imobiliário: o proprietário enviou documentos — Processo LFI.09.010',
                data: { process_number: 'LFI.09.010', submitted: ['Caderneta Predial'] },
                related_model_type: PROCESS,
                related_model_id: 15,
            },
        },
        {
            id: 'rgpd',
            read_at: null,
            created_at: agora,
            data: {
                type: 'real_estate_rgpd_signed',
                title: 'Imobiliário: o proprietário recusou o RGPD — Processo LFI.09.009',
                data: { process_number: 'LFI.09.009', client_name: 'Manuel Sousa Pinto', rejected: true },
                related_model_type: PROCESS,
                related_model_id: 14,
            },
        },
        {
            id: 'offer',
            read_at: null,
            created_at: agora,
            data: {
                type: 'real_estate_offer_received',
                title: 'Imobiliário: proposta de compra recebida — Processo LFI.09.009',
                data: { process_number: 'LFI.09.009', buyer_name: 'Ana Teste', amount_formatted: '230 000,00 €' },
                related_model_type: PROCESS,
                related_model_id: 14,
            },
        },
    ],
    links: [],
};

export default function RealEstateNotificationsPageFixture() {
    return <NotificationsIndex auth={{ user: { name: 'Utilizador Teste', roles: ['CEO'] } }} notifications={notifications} />;
}
