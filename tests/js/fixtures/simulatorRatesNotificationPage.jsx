// LF-1409 — the REAL notifications page with the monthly simulator-rates
// reminder as the server stores it (BaseNotification::toArray). The viewer's
// roles come from window.__ROLES__ so one fixture serves the CEO and the
// Financial Director.
import NotificationsIndex from '@/Pages/Notifications/Index';

const agora = new Date().toISOString();

window.__PAGE_PROPS__ = { unreadNotificationsCount: 1 };
// The page marks the notification as read with axios before navigating.
window.axios = { post: () => Promise.resolve({}) };

const notifications = {
    data: [
        {
            id: 'rates',
            read_at: null,
            created_at: agora,
            data: {
                type: 'simulator_rates_monthly_reminder',
                title: 'Lembrete: atualizar Euribor, TAEG e Imposto do Selo — outubro de 2026',
                data: { euribor: '2,74 %', month: 'outubro de 2026' },
                related_model_type: null,
                related_model_id: null,
            },
        },
    ],
    links: [],
};

export default function SimulatorRatesNotificationPageFixture() {
    const roles = window.__ROLES__ || ['CEO'];
    return <NotificationsIndex auth={{ user: { name: 'Utilizador Teste', roles } }} notifications={notifications} />;
}
