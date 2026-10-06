import { useEffect, useRef, useState } from "react";
import { getEmailSummary, requestEmailSummary, staticSummaryError } from "@/lib/emailAiSummary";

const ptDate = (value) => value ? new Intl.DateTimeFormat("pt-PT", { dateStyle: "medium", timeStyle: "short" }).format(new Date(value)) : "";

export default function AiSummary({ payload, label = "Resumir com IA", disabled = false, initial = null, className = "" }) {
    const [summary, setSummary] = useState(initial);
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);
    const generation = useRef(0);
    const timer = useRef(null);

    useEffect(() => {
        generation.current += 1;
        if (timer.current) clearTimeout(timer.current);
        setSummary(initial);
        setError(null);
        setBusy(false);
        return () => { generation.current += 1; if (timer.current) clearTimeout(timer.current); };
    }, [JSON.stringify(payload), initial]);

    const poll = (id, token) => {
        timer.current = setTimeout(async () => {
            try {
                const next = (await getEmailSummary(id)).data;
                if (generation.current !== token) return;
                setSummary(next);
                if (next.status === "pending") poll(id, token);
                else setBusy(false);
            } catch (e) { if (generation.current === token) { setSummary(null); setError(staticSummaryError(e)); setBusy(false); } }
        }, 1500);
    };

    const start = async () => {
        generation.current += 1;
        const token = generation.current;
        setBusy(true); setError(null);
        try {
            const next = (await requestEmailSummary({ ...payload, regenerate: summary?.status === "completed" })).data;
            if (generation.current !== token) return;
            setSummary(next);
            if (next.status === "pending") poll(next.id, token); else setBusy(false);
        } catch (e) { if (generation.current === token) { setSummary(null); setError(staticSummaryError(e)); setBusy(false); } }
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
