// LF-100389 (D3) — the tab state of a detail page, shared by the credit
// process (ProcessManagement/Detail), real estate (RealEstateProcesses/Detail),
// the insurance proposal and the policy:
// • the starting tab: the page's anchor rule (credit: #conversa-whatsapp…;
//   insurance: #comunicacoes, #rgpd…), then ?tab=, then the first tab;
// • the active tab goes to the URL (?tab=, none for the first) through the
//   Inertia router, so a reload, «voltar» and a form's redirect-back keep it;
// • when the user picks a tab, the anchor is dropped from the URL (UX U17).
// `setActiveTab` is for the page's own jumps (a banner that opens a section):
// it does not touch the anchor, exactly as before.
import { useCallback, useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { replaceUrlKeepingInertia } from './inertiaUrl';
import { effectiveTab, initialDetailTab, detailTabHref } from './processDetailTabs';

export function useDetailTab(available, { fromHash = null } = {}) {
    const key = available.join(',');
    const [raw, setRaw] = useState(() => (
        typeof window !== 'undefined'
            ? initialDetailTab(window.location.search, window.location.hash, available, fromHash)
            : available[0]
    ));
    const activeTab = effectiveTab(raw, available);
    const dropHash = useRef(false);

    useEffect(() => {
        if (typeof window === 'undefined') return;
        const next = detailTabHref(window.location.href, activeTab, available, { dropHash: dropHash.current });
        dropHash.current = false;
        if (next === window.location.href) return;
        replaceUrlKeepingInertia(next, router);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [activeTab, key]);

    const chooseTab = useCallback((tab) => {
        dropHash.current = true;
        setRaw(tab);
    }, []);

    return { activeTab, chooseTab, setActiveTab: setRaw };
}
