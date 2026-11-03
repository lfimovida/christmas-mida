// LF-1560 (review of #805) — the REAL PortalAutoFetch with an offer that
// changes the way it does after a session (the page reloads with fewer
// documents). window.__setDocs(list) swaps the offer; every start request is
// recorded in window.__POSTS__ and refused, so no modal opens.
import { useEffect, useState } from 'react';
import PortalAutoFetch from '@/Components/PortalRobot/PortalAutoFetch';

const LABELS = { at_irs: 'Comprovativo de entrega do IRS', at_liquidacao: 'Nota de liquidação do IRS' };

window.__POSTS__ = [];
window.axios = {
    post: (url, data) => {
        window.__POSTS__.push({ url, data });
        return Promise.reject({ response: { data: { message: 'recusado no teste' } } });
    },
};

export default function PortalAutoFetchRetryPageFixture() {
    const [docs, setDocs] = useState(['at_irs', 'at_liquidacao']);
    useEffect(() => {
        window.__setDocs = setDocs;
    }, []);
    const portalRobot = {
        offers: [{ holder_id: 1, holder_label: '1.º Titular', holder_name: 'Ana Sousa', portal: 'at', portal_label: 'Portal das Finanças', docs: docs.map((d) => ({ doc: d, label: LABELS[d] })) }],
        sessions: [],
        consent: { version: 'lf1560-portal-2026-10-30', text: 'Autorizo a obtenção destes documentos no :portal em meu nome.' },
    };
    return <PortalAutoFetch token="tok" portalRobot={portalRobot} />;
}
