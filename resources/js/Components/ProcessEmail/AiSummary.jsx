import { useEffect, useRef, useState } from "react";
import { usePage } from "@inertiajs/react";
import { FaSpinner } from "react-icons/fa";
import SecondaryButton from "@/Components/SecondaryButton";
import PrimaryButton from "@/Components/PrimaryButton";
import { EMAIL_SUMMARY_NOTICE, emailSummaryId, getEmailSummary, ptShortDate, requestEmailSummary, staticSummaryError } from "@/lib/emailAiSummary";

const ptDate = (value) => value ? new Intl.DateTimeFormat("pt-PT", { dateStyle: "medium", timeStyle: "short" }).format(new Date(value)) : "";

export default function AiSummary(props) {
    const page = usePage()?.props;
    const userId = props.userId ?? page?.authUserId ?? page?.auth?.user?.id;
    return <Summary key={`${userId}:${JSON.stringify(props.payload)}`} {...props} userId={userId} />;
}

function Summary({ payload, label = "Resumir com a MIDA", disabled = false, initial = null, className = "", userId = null }) {
    const [summary, setSummary] = useState(initial);
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);
    const generation = useRef(0);
    const timer = useRef(null);
    const starting = useRef(false);
    const payloadKey = JSON.stringify(payload);
    const pending = busy || summary?.status === "pending";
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
        if (starting.current || pending || disabled) return;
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
    const completed = summary?.status === "completed";
    const empty = completed && coverage?.total === 0;
    const unavailable = coverage && Number.isFinite(Number(coverage.unavailable)) ? Math.max(0, Number(coverage.unavailable)) : 0;
    const analyzedTotal = coverage ? Math.max(0, Number(coverage.total || 0) - unavailable) : 0;
    // LF-1550 — emails de um lote em que o serviço de IA falhou: o resumo diz quantos e quais.
    const failedBatch = coverage && Number.isFinite(Number(coverage.failed)) ? Math.max(0, Number(coverage.failed)) : 0;
    const omitted = coverage ? Math.max(0, analyzedTotal - Number(coverage.selected || 0) - failedBatch) : 0;
    const missing = Array.isArray(summary?.missing) ? summary.missing : [];
    const progress = summary?.status === "pending" && Number(summary?.coverage?.progress?.batches) > 1 ? summary.coverage.progress : null;
    const analyzedLabel = Number(coverage?.total) === 1 ? "email analisado" : "emails analisados";
    // #787 review MED-4 — a whole-mailbox summary reads only the synced index: say since when.
    const since = ptShortDate(summary?.indexed_since);
    const countLabel = !coverage ? null
        : since ? (Number(coverage.selected) < Number(coverage.total) ? `${coverage.selected} de ${coverage.total} emails sincronizados (desde ${since}) analisados` : `Resumo dos ${coverage.selected} emails sincronizados (desde ${since})`)
        : Number(coverage.selected) < Number(coverage.total) ? `${coverage.selected} de ${coverage.total} ${analyzedLabel}` : `${coverage.selected} ${coverage.selected === 1 ? "email analisado" : "emails analisados"}`;
    const retry = !!error || summary?.status === "failed";
    const ActionButton = retry ? PrimaryButton : SecondaryButton;
    const action = <ActionButton type="button" onClick={start} disabled={disabled || pending} loading={pending} loadingLabel="A resumir…" disableHoverScale className="min-h-[32px] max-w-full text-xs whitespace-normal focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">
        {pending ? "A resumir…" : (summary?.status === "completed" ? "Resumir de novo" : (retry ? "Tentar novamente" : label))}
    </ActionButton>;
    return <div className={`mt-2 min-w-0 max-w-full ${className}`} aria-busy={pending}>
        {completed && <div className={`rounded-2xl border border-neutral-200 px-3 py-3 text-sm leading-relaxed ${empty ? "bg-white" : "bg-neutral-50"}`}>
            <div className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                <p className="font-bold text-primary">{empty ? "Sem emails neste período" : "Resumo da MIDA"}</p>
                {!empty && summary.generated_at && <time dateTime={summary.generated_at} className="text-xs text-neutral-700">Gerado em {ptDate(summary.generated_at)}</time>}
            </div>
            {empty ? <p className="mt-1 text-neutral-600">Não foi necessário gerar um resumo.</p> : <>
                <p className="mt-2 font-semibold text-neutral-800">{EMAIL_SUMMARY_NOTICE}</p>
                <p className="mt-2 whitespace-pre-wrap break-words text-neutral-800 [overflow-wrap:anywhere]">{summary.text}</p>
                {summary.stale && <p className="mt-2 text-neutral-600">Há informação nova desde este resumo.</p>}
                {coverage && <div className="mt-3 flex flex-wrap items-center gap-2 text-xs text-neutral-700">
                    <span>{countLabel}</span>
                    {unavailable > 0 && <span className="rounded-full bg-neutral-100 px-2 py-0.5 font-semibold text-neutral-800">{unavailable === 1 ? "1 email sem conteúdo disponível" : `${unavailable} emails sem conteúdo disponível`}</span>}
                    {coverage.partial && <span className="rounded-full bg-accent-light px-2 py-0.5 font-semibold text-neutral-800">Cobertura parcial</span>}
                </div>}
                {coverage?.partial && <p className="mt-2 text-xs text-neutral-700">{[
                    unavailable > 0 ? (unavailable === 1 ? "1 email não tinha conteúdo disponível e não foi analisado." : `${unavailable} emails não tinham conteúdo disponível e não foram analisados.`) : null,
                    failedBatch > 0 ? (failedBatch === 1 ? "1 email não foi analisado porque o serviço de IA falhou nessa parte do resumo." : `${failedBatch} emails não foram analisados porque o serviço de IA falhou nessa parte do resumo.`) : null,
                    omitted > 0 ? `${omitted === 1 ? "1 email não foi incluído" : `${omitted} emails não foram incluídos`} devido ao limite do resumo.` : null,
                    unavailable === 0 && omitted === 0 && failedBatch === 0 ? "Alguns conteúdos estavam disponíveis apenas parcialmente." : null,
                ].filter(Boolean).join(" ")}</p>}
                {missing.length > 0 && <details className="mt-2 text-xs text-neutral-700"><summary className="w-fit cursor-pointer font-semibold">Emails não analisados</summary>
                    <ul className="mt-1 list-disc space-y-0.5 pl-5">{missing.map((m, i) => <li key={i} className="break-words [overflow-wrap:anywhere]">{m.sent_at ? `${ptDate(m.sent_at)} — ` : ""}{m.subject || "(sem assunto)"}</li>)}</ul>
                    {Number(summary.missing_count) > missing.length && <p className="mt-1">e mais {Number(summary.missing_count) - missing.length}.</p>}
                </details>}
            </>}
            {(summary.from || summary.to) && <p className="mt-2 break-words text-xs text-neutral-700">Período: {ptDate(summary.from)} — {ptDate(summary.to)}</p>}
            <div className="mt-3 flex justify-end">{action}</div>
        </div>}
        {(busy || summary?.status === "pending") && <div role="status" className="my-2 flex items-center gap-2 rounded-lg bg-neutral-50 px-3 py-2 text-xs text-neutral-600">
            <FaSpinner className="shrink-0 animate-spin motion-reduce:animate-none" aria-hidden="true" /> A MIDA está a preparar o resumo…{progress ? ` (parte ${Math.min(Number(progress.done) + 1, Number(progress.batches))} de ${Number(progress.batches)})` : ""}
        </div>}
        {(error || summary?.status === "failed") && <p role="alert" className="mb-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800">{error || "Não foi possível gerar o resumo agora."}</p>}
        {!completed && action}
    </div>;
}
