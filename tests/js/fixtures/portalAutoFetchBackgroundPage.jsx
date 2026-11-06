// LF-1629 — the REAL PortalAutoFetch with a fake stream service: a fake
// WebSocket that says «login» and then, on window.__toCollecting(), «collecting»;
// the start/show requests answered in memory. window.__setSessions(list) swaps
// the page's sessions (what a partial reload brings back); every
// router.reload is recorded in window.__RELOADS__.
import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import PortalAutoFetch from '@/Components/PortalRobot/PortalAutoFetch';

window.__RELOADS__ = [];
router.reload = (options) => window.__RELOADS__.push(options || {});

const SESSION = { id: 'sid-1', portal: 'at', portal_label: 'Portal das Finanças', status: 'collecting', active: true, reason_label: null, documents: [{ doc: 'at_irs', label: 'Comprovativo de entrega do IRS', state: 'pending', note: null }] };

class FakeSocket {
    constructor() {
        this.readyState = 0;
        window.__SOCKET__ = this;
        setTimeout(() => {
            this.readyState = 1;
            this.onopen?.();
            this.onmessage?.({ data: JSON.stringify({ type: 'phase', phase: 'login', portal: 'at' }) });
        }, 10);
    }
    send() {}
    close() {
        this.readyState = 3;
    }
}
window.WebSocket = FakeSocket;
window.__toCollecting = () => window.__SOCKET__.onmessage({ data: JSON.stringify({ type: 'phase', phase: 'collecting' }) });
window.axios = {
    post: (url) => (window.__POSTS__ = [...(window.__POSTS__ || []), url]) && Promise.resolve({ data: { session: SESSION, stream: { url: 'ws://fake/ws', ticket: 't' }, tab_key: 'k'.repeat(64) } }),
    get: () => Promise.resolve({ data: { session: SESSION } }),
};

export default function PortalAutoFetchBackgroundPageFixture() {
    const [sessions, setSessions] = useState([]);
    useEffect(() => {
        window.__setSessions = setSessions;
    }, []);
    const portalRobot = {
        offers: [{ holder_id: 1, holder_label: '1.º Titular', holder_name: 'Ana Sousa', portal: 'at', portal_label: 'Portal das Finanças', docs: [{ doc: 'at_irs', label: 'Comprovativo de entrega do IRS' }] }],
        sessions,
        consent: { version: 'lf1560-portal-2026-10-30', text: 'Autorizo a obtenção destes documentos no :portal em meu nome.' },
    };
    return <PortalAutoFetch token="tok" portalRobot={portalRobot} />;
}
