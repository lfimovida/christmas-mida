// LF-100327 — a página REAL das notificações (o destino do sininho) dentro do
// AuthenticatedLayout real, com o aviso de cookies real por cima. É o caso da
// validação do #380: a 1366×681 a lista inteira nascia por baixo do aviso.
import NotificationsIndex from '@/Pages/Notifications/Index';
import CookieConsentBanner from '@/Components/CookieConsent/CookieConsentBanner';

const agora = new Date().toISOString();

window.__PAGE_PROPS__ = { unreadNotificationsCount: 1 };
// A página marca a notificação como lida por axios antes de navegar.
window.axios = { post: () => Promise.resolve({}) };

const notifications = {
    data: [
        {
            id: 'n1',
            read_at: null,
            created_at: agora,
            data: {
                type: 'policy_payment_at_risk',
                data: { count: 3 },
            },
        },
    ],
    links: [],
};

export default function NotificationsPageFixture() {
    return (
        <>
            <NotificationsIndex auth={{ user: { name: 'Utilizador Teste', roles: ['Consultant'] } }} notifications={notifications} />
            <CookieConsentBanner />
        </>
    );
}
