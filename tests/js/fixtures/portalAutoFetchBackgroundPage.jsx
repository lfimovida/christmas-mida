// LF-1629 — the REAL PortalAutoFetch with a fake stream service: a fake
// WebSocket that says «login» and then, on window.__toCollecting(), «collecting»
// (window.__dropSocket() closes it as a network drop); requests answered in
// memory and recorded (window.__POSTS__, window.__GETS__). The page re-read
// (public.docs.portal.index) answers window.__INDEX__; window.__setSessions(list)
// swaps the page props. router.reload is recorded in window.__RELOADS__ and
// router.on listens to real `inertia:*` DOM events, so a test can start a visit.
import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import PortalAutoFetch from '@/Components/PortalRobot/PortalAutoFetch';

window.__RELOADS__ = [];
window.__POSTS__ = [];
window.__GETS__ = [];
window.__INDEX__ = [];
router.reload = (options) => window.__RELOADS__.push(options || {});
router.on = (name, cb) => {
    const h = (e) => cb(e);
    document.addEventListener(`inertia:${name}`, h);
    return () => document.removeEventListener(`inertia:${name}`, h);
};

const SESSION = { id: 'sid-1', portal: 'at', portal_label: 'Portal das Finanças', status: 'collecting', active: true, reason_label: null, documents: [{ doc: 'at_irs', label: 'Comprovativo de entrega do IRS', state: 'pending', note: null }] };

class FakeSocket {
    constructor() {
        this.readyState = 0;
        window.__SOCKET__ = this;
        window.__SOCKETS__ = (window.__SOCKETS__ || 0) + 1;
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
// LF-100686: any phase message, e.g. «confirming» then «login» again
window.__toPhase = (phase) => window.__SOCKET__.onmessage({ data: JSON.stringify({ type: 'phase', phase, portal: 'at' }) });
window.__SOCKETS__ = 0;
window.__dropSocket = () => {
    window.__SOCKET__.readyState = 3;
    window.__SOCKET__.onclose?.({ code: 1006 });
};
window.axios = {
    post: (url) => {
        window.__POSTS__.push(url);
        if (url.includes('portal.ticket')) return Promise.reject({ response: { status: 409 } });
        return Promise.resolve({ data: { session: SESSION, stream: { url: 'ws://fake/ws', ticket: 't' }, tab_key: 'k'.repeat(64) } });
    },
    get: (url) => {
        window.__GETS__.push(url);
        if (url.includes('portal.index')) return Promise.resolve({ data: { sessions: window.__INDEX__ } });
        return Promise.resolve({ data: { session: SESSION } });
    },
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
