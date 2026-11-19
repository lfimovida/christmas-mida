import { Head, Link } from "@inertiajs/react";
import { useCallback, useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import MidaAvatar from "@/Components/Mida/Avatar/MidaAvatar";

const states = ["idle", "listening", "thinking", "speaking", "greet"];

/** LF-101082: what the browser found in the GLB it loaded (glbReport.js), per view. */
function GlbReport({ report }) {
    if (!report) return null;
    return <div className="mt-3 rounded-lg border border-neutral-200 bg-white/90 p-3 text-sm" data-testid="glb-report">
        <p className="font-semibold">O que o modelo tem</p>
        <dl className="mt-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1">
            <dt>Lip-sync</dt><dd>{report.lipSync}</dd>
            <dt>Piscar</dt><dd>{report.blink ?? "não"}</dd>
            <dt>Animações</dt><dd className="break-words">{report.clips.found.length ? report.clips.found.join(", ") : "nenhuma"}</dd>
            <dt>Texturas em falta</dt><dd>{report.missingTextures.length || "nenhuma"}</dd>
        </dl>
        {report.warnings.length > 0 && <ul className="mt-2 list-disc pl-5 text-amber-900">{report.warnings.map((warning) => <li key={warning} className="break-words">{warning}</li>)}</ul>}
    </div>;
}

export default function MidaVisualAssetPreview({ auth, release, assetUrls, activeReleaseId = null, warnings = [] }) {
    const [state, setState] = useState("idle");
    const [reports, setReports] = useState({});
    const onBustReport = useCallback((report) => setReports((prev) => (prev.bust === report ? prev : { ...prev, bust: report })), []);
    const onFullReport = useCallback((report) => setReports((prev) => (prev.full === report ? prev : { ...prev, full: report })), []);
    const active = release.id === activeReleaseId;

    return <AuthenticatedLayout user={auth.user}>
        <Head title={`Preview da release #${release.id}`} />
        <main className="py-8 max-w-6xl mx-auto px-4 space-y-5">
            <Link href={route("admin.mida-assets.index")} className="text-primary underline">← Assets visuais</Link>
            <header>
                <h1 className="text-2xl font-bold">Preview · release #{release.id}</h1>
                <p className={active ? "text-green-700 font-semibold" : "text-amber-800 font-semibold"}>{active ? "Release ativa" : "RELEASE EM TESTE — NÃO ATIVA"}</p>
                <p className="text-sm text-neutral-700">{release.note}</p>
            </header>
            {warnings.length > 0 && <div role="note" className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                <p className="font-semibold">Modelo incompleto: a Mida funciona, mas não a 100%</p>
                <ul className="mt-1 list-disc pl-5">{warnings.map((warning) => <li key={warning}>{warning}</li>)}</ul>
            </div>}
            <div className="flex flex-wrap gap-2" aria-label="Estado da animação">
                {states.map((item) => <button key={item} type="button" onClick={() => setState(item)} aria-pressed={state === item} className={`rounded-lg px-3 py-1 text-sm border ${state === item ? "bg-primary text-white" : "bg-white"}`}>{item}</button>)}
            </div>
            <section className="bg-white rounded-lg shadow-sm p-4">
                <h2 className="font-semibold">Busto · widget e Academia</h2>
                <MidaAvatar height={300} state={state} assetUrls={assetUrls} showLoadError onReport={onBustReport} />
                <GlbReport report={reports.bust} />
            </section>
            <section className="rounded-lg shadow-sm overflow-hidden bg-gradient-to-b from-accent-light via-accent to-accent p-4">
                <div className="inline-block rounded-lg bg-white/85 px-3 py-2">
                    <h2 className="font-semibold">Corpo inteiro · ambiente fullscreen</h2>
                    <p className="text-xs">Ambiente: {assetUrls.environment ? "escritório 3D da release" : "visual atual"} · Câmara {assetUrls.scene?.camera_distance ?? 3.9} m · Luz {assetUrls.scene?.light_intensity ?? 1}× · Escala MIDA {assetUrls.scene?.model_scale ?? 1}×</p>
                    {assetUrls.environment && <p className="text-xs">MIDA ({assetUrls.scene?.avatar_x ?? 0}, {assetUrls.scene?.avatar_y ?? 0}, {assetUrls.scene?.avatar_z ?? 0}) m · Escritório ({assetUrls.scene?.environment_x ?? 0}, {assetUrls.scene?.environment_y ?? 0}, {assetUrls.scene?.environment_z ?? 0}) m</p>}
                </div>
                <MidaAvatar height={Math.min(typeof window === "undefined" ? 600 : window.innerHeight * 0.7, 700)} state={state} variant="full" assetUrls={assetUrls} sceneConfig={assetUrls.scene} showLoadError onReport={onFullReport} />
                <GlbReport report={reports.full} />
            </section>
            <p className="text-xs text-neutral-700">Preview visual apenas. Conversa, dados e voz não são abertos nesta página.</p>
        </main>
    </AuthenticatedLayout>;
}
