import { useEffect, useRef, useState } from "react";
import { usePage } from "@inertiajs/react";
import { emailSummaryId, getEmailSummary, requestEmailSummary, staticSummaryError } from "@/lib/emailAiSummary";

const ptDate = (value) => value ? new Intl.DateTimeFormat("pt-PT", { dateStyle: "medium", timeStyle: "short" }).format(new Date(value)) : "";

export default function AiSummary(props) {
    const page = usePage()?.props;
    const userId = props.userId ?? page?.authUserId ?? page?.auth?.user?.id;
    return <Summary key={`${userId}:${JSON.stringify(props.payload)}`} {...props} userId={userId} />;
}

function Summary({ payload, label = "Resumir com IA", disabled = false, initial = null, className = "", userId = null }) {
    const [summary, setSummary] = useState(initial);
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);
    const generation = useRef(0);
    const timer = useRef(null);
    const starting = useRef(false);
    const payloadKey = JSON.stringify(payload);
    const storageKey = userId == null ? null : `lf-email-ai-summary:${userId}:${payloadKey}`;

    const remember = (id) => { if (storageKey && emailSummaryId(id) !== null) try { sessionStorage.setItem(storageKey, JSON.stringify({ summaryId: id, userId: String(userId), contextKey: payloadKey })); } catch (_) {} };
    const forget = () => { if (storageKey) try { sessionStorage.removeItem(storageKey); } catch (_) {} };
    const accept = (data, expectedId = null) => {
        const id = emailSummaryId(data?.id);
        if (id === null || (expectedId !== null && id !== expectedId) || !["pending", "completed", "failed"].includes(data?.status)) {
            throw new TypeError("Invalid email summary response.");
        }
        const next = { ...data, id };
        setSummary(next); remember(id);
        return next;
    };

    useEffect(() => {
        generation.current += 1;
        if (timer.current) clearTimeout(timer.current);
        setSummary(initial);
        setError(null);
        setBusy(false);
        starting.current = false;
        let remembered = null;
        if (storageKey) try {
            const raw = sessionStorage.getItem(storageKey);
            if (raw !== null) {
                const saved = JSON.parse(raw);
                // Existing numeric-only entries are migrated after an authorised GET.
                if (typeof saved === "number" || typeof saved === "string") remembered = emailSummaryId(saved);
                else if (saved?.userId === String(userId) && saved?.contextKey === payloadKey) remembered = emailSummaryId(saved.summaryId);
                if (remembered === null) forget();
            }
        } catch (_) { forget(); }
        if (remembered !== null) {
            const token = generation.current;
            setBusy(true);
            getEmailSummary(remembered).then(({ data }) => {
                if (generation.current !== token) return;
                const next = accept(data, remembered);
                if (next.status === "pending") poll(next.id, token); else setBusy(false);
            }).catch(e => {
                if (generation.current !== token) return;
                forget(); setSummary(null); setError(staticSummaryError(e)); setBusy(false);
            });
        }
        return () => { generation.current += 1; if (timer.current) clearTimeout(timer.current); };
    }, [storageKey, payloadKey, initial]);

    const poll = (id, token) => {
        if (emailSummaryId(id) === null) return;
        timer.current = setTimeout(async () => {
            if (generation.current !== token) return;
            try {
                const data = (await getEmailSummary(id)).data;
                if (generation.current !== token) return;
                const next = accept(data, id);
                if (next.status === "pending") poll(id, token);
                else setBusy(false);
            } catch (e) { if (generation.current === token) { if ([403, 404].includes(e?.response?.status)) forget(); setSummary(null); setError(staticSummaryError(e)); setBusy(false); } }
        }, 1500);
    };

    const start = async () => {
        if (starting.current || busy) return;
        starting.current = true;
        generation.current += 1;
        const token = generation.current;
        setBusy(true); setError(null);
        try {
            const data = (await requestEmailSummary({ ...payload, regenerate: summary?.status === "completed" })).data;
            if (generation.current !== token) return;
            const next = accept(data);
            if (next.status === "pending") poll(next.id, token); else setBusy(false);
        } catch (e) { if (generation.current === token) { setSummary(null); setError(staticSummaryError(e)); setBusy(false); } }
        finally { if (generation.current === token) starting.current = false; }
    };

    const coverage = summary?.coverage;
    return <div className={className}>
        {summary?.status === "completed" && <div className="mt-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
            <p className="font-bold">Resumo (IA){summary.stale ? " — há informação nova desde este resumo" : ""}</p>
            <p className="mt-1 whitespace-pre-wrap">{summary.text}</p>
            {coverage && <p className="mt-2 text-[11px] text-amber-800">Resumo baseado em {coverage.selected} de {coverage.total} emails{coverage.partial ? " (cobertura parcial)" : ""}{coverage.truncated ? " — limite atingido" : ""}.</p>}
            {coverage?.partial && <p className="mt-1 text-[11px]">Alguns emails foram omitidos ou têm apenas uma prévia ou texto cortado.</p>}
            {(summary.from || summary.to) && <p className="mt-1 text-[11px] text-gray-500">Período: {ptDate(summary.from)} — {ptDate(summary.to)}</p>}
            {summary.generated_at && <p className="mt-1 text-[11px] text-gray-500">Gerado em {ptDate(summary.generated_at)}.</p>}
        </div>}
        {summary?.status === "pending" && <p className="mt-2 text-xs text-gray-500">A preparar o resumo…</p>}
        {(error || summary?.status === "failed") && <p className="mt-2 text-xs font-semibold text-red-700">{error || "Não foi possível gerar o resumo agora."}</p>}
        <button type="button" onClick={start} disabled={disabled || busy} className="mt-2 text-xs font-bold text-primary hover:underline disabled:opacity-60">
            {busy ? "A resumir…" : (summary?.status === "completed" ? "Resumir de novo" : (summary?.status === "failed" ? "Tentar novamente" : label))}
        </button>
    </div>;
}
