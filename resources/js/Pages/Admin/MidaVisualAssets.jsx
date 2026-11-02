import { Head, Link, router, useForm } from "@inertiajs/react";
import { useEffect, useState } from "react";
import { Trash2 } from "lucide-react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";

const formatDate = (value) => {
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? value : date.toLocaleString("pt-PT", {
        day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit",
    });
};

const sceneGroups = [
    ["MIDA", [["avatar_x", "Posição X (m)", -5, 5, 0.1], ["avatar_y", "Posição Y (m)", -1, 1, 0.1], ["avatar_z", "Posição Z (m)", -5, 5, 0.1], ["avatar_rotation_y", "Rotação Y (°)", -180, 180, 1], ["model_scale", "Escala", 0.5, 2, 0.05]]],
    ["Escritório", [["environment_x", "Posição X (m)", -20, 20, 0.1], ["environment_y", "Posição Y (m)", -20, 20, 0.1], ["environment_z", "Posição Z (m)", -20, 20, 0.1], ["environment_rotation_y", "Rotação Y (°)", -180, 180, 1], ["environment_scale", "Escala", 0.1, 10, 0.1]]],
    ["Câmara", [["camera_x", "Posição X (m)", -5, 5, 0.1], ["camera_distance", "Distância (m)", 2, 12, 0.1], ["camera_target_y", "Altura do enquadramento (m)", 0, 3, 0.01]]],
    ["Luz", [["light_intensity", "Intensidade (×)", 0.2, 2, 0.1]]],
];

export default function MidaVisualAssets({ auth, releases = [], releasesPagination = {}, activeReleaseId = null, revision = 0, events = [], eventsPagination = {}, uploadTooLarge = false }) {
    const { data, setData, post, processing, errors, transform } = useForm({
        model_mode: "split", model_glb: null, model_source_release_id: "",
        bust_glb: null, full_glb: null, bust_source_release_id: "", full_source_release_id: "", note: "",
        environment_mode: "default", environment_glb: null, environment_source_release_id: "",
        scene_mode: "default", scene_source_release_id: "",
        scene: { camera_distance: 3.9, camera_x: 0, camera_target_y: 0.86, light_intensity: 1, model_scale: 1,
            avatar_x: 0, avatar_y: 0, avatar_z: 0, avatar_rotation_y: 0,
            environment_x: 0, environment_y: 0, environment_z: 0, environment_rotation_y: 0, environment_scale: 1 },
    });
    const [actionError, setActionError] = useState("");
    const [serverRejectedUpload, setServerRejectedUpload] = useState(false);
    const [releaseOptions, setReleaseOptions] = useState(releases);
    const [releaseSearch, setReleaseSearch] = useState("");
    const [sourceSearchError, setSourceSearchError] = useState(false);

    useEffect(() => {
        const controller = new AbortController();
        let cancelled = false;
        const selected = [data.model_source_release_id, data.bust_source_release_id, data.full_source_release_id, data.environment_source_release_id, data.scene_source_release_id].filter(Boolean).join(",");
        const timer = window.setTimeout(() => {
            const params = new URLSearchParams({ q: releaseSearch, selected });
            fetch(`${route("admin.mida-assets.release-options")}?${params}`, { signal: controller.signal, headers: { Accept: "application/json" } })
                .then((response) => { if (!response.ok) throw new Error("Release search failed"); return response.json(); })
                .then((payload) => { if (!cancelled) { setReleaseOptions(payload.options || []); setSourceSearchError(false); } })
                .catch(() => { if (!cancelled) setSourceSearchError(true); });
        }, releaseSearch ? 250 : 0);
        return () => { cancelled = true; window.clearTimeout(timer); controller.abort(); };
    }, [releaseSearch, data.model_source_release_id, data.bust_source_release_id, data.full_source_release_id, data.environment_source_release_id, data.scene_source_release_id]);

    const sourceOptions = releaseOptions;

    useEffect(() => router.on("invalid", (event) => {
        const response = event.detail.response;
        if (response.status !== 413 || !response.config?.url ||
            new URL(response.config.url, window.location.href).pathname !== new URL(route("admin.mida-assets.store")).pathname) return;
        setServerRejectedUpload(true);
        return false;
    }), []);

    const activate = (release) => {
        const reason = window.prompt(`Motivo para ativar a release #${release.id} (opcional):`, "");
        if (reason === null || !window.confirm(`Ativar a release #${release.id}?`)) return;
        setActionError("");
        router.post(route("admin.mida-assets.activate", release.id), {
            expected_revision: revision, reason,
        }, { onError: (errors) => setActionError(errors.expected_revision || "Não foi possível ativar a release.") });
    };

    const destroy = (release) => {
        if (!window.confirm(`Eliminar a release #${release.id} da lista? O histórico de ativações será mantido.`)) return;
        setActionError("");
        router.delete(route("admin.mida-assets.destroy", release.id), {
            preserveScroll: true,
            onError: (errors) => setActionError(errors.release || "Não foi possível eliminar a release."),
        });
    };

    return <AuthenticatedLayout user={auth.user}>
        <Head title="Assets visuais da Mida" />
        <main className="py-8 max-w-6xl mx-auto px-4 sm:px-6 space-y-6">
            <header className="space-y-3">
                <div>
                    <h1 className="text-2xl font-bold text-primary">Assets visuais da MIDA</h1>
                    <p className="mt-1 text-sm text-neutral-700">Crie e reveja versões do avatar e do ambiente fullscreen antes de as ativar.</p>
                </div>
                <div className="flex flex-wrap items-center gap-x-3 gap-y-2 text-sm text-neutral-700">
                    <span className="rounded-full border border-amber-200 bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-800">Ambiente DEV</span>
                    <span>Release ativa: <strong className="font-semibold text-neutral-900">{activeReleaseId ? `#${activeReleaseId}` : "assets originais"}</strong></span>
                </div>
            </header>

            <form onSubmit={(e) => {
                e.preventDefault();
                // Only the fields of the chosen model mode are sent: the server refuses a mix.
                const single = data.model_mode === "single";
                transform(({ model_mode, ...rest }) => single
                    ? { ...rest, bust_glb: null, full_glb: null, bust_source_release_id: "", full_source_release_id: "" }
                    : { ...rest, model_glb: null, model_source_release_id: "" });
                post(route("admin.mida-assets.store"), { forceFormData: true });
            }} className="rounded-2xl border border-neutral-100 bg-white p-4 shadow-sm sm:p-6 space-y-5">
                <div>
                    <h2 className="text-lg font-semibold text-neutral-900">Nova release</h2>
                    <p className="mt-1 text-sm text-neutral-700">Para cada avatar, carregue um GLB ou escolha uma release existente. O escritório 3D é opcional.</p>
                </div>
                {(uploadTooLarge || serverRejectedUpload) && <p role="alert" className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700">O upload excedeu o limite deste servidor. Reduza o tamanho dos ficheiros e tente novamente.</p>}
                <label className="block text-sm text-neutral-800">Procurar release para reutilizar assets ou cena
                    <input value={releaseSearch} onChange={(e) => setReleaseSearch(e.target.value)} maxLength={200} placeholder="ID ou nota da release" className="mt-1 block w-full rounded-lg border-neutral-200 text-sm" />
                </label>
                {sourceSearchError && <p role="alert" className="text-sm text-red-600">Não foi possível procurar releases. Tente novamente.</p>}
                <fieldset className="min-w-0 rounded-lg border border-neutral-100 p-4 space-y-3">
                    <legend className="px-1 font-medium text-neutral-900">Modelo da MIDA</legend>
                    <label className="block text-sm text-neutral-800">Ficheiros desta release
                        <select value={data.model_mode} onChange={(e) => setData("model_mode", e.target.value)} className="mt-1 block w-full rounded-lg border-neutral-200 text-sm">
                            <option value="split">Dois GLB: busto e corpo inteiro</option>
                            <option value="single">Um só GLB com a personagem completa</option>
                        </select>
                    </label>
                    <p className="text-xs text-neutral-700">Cada GLB pode ter até 32 MB. Com um só GLB, o busto enquadra a cabeça do modelo completo; para a Mida completa o GLB traz as animações «stand» e «talk», um esqueleto e um morph target da boca. Sem eles o GLB é aceite, com avisos (a Mida fica parada ou sem lip-sync).</p>
                    {data.model_mode === "single" && <div className="grid gap-4 sm:grid-cols-2">
                        <label className="min-w-0 text-sm text-neutral-800">Novo GLB
                            <input type="file" accept=".glb,model/gltf-binary" onChange={(e) => setData("model_glb", e.target.files?.[0] ?? null)} className="mt-1 block w-full min-w-0 text-sm" />
                            {errors.model_glb && <span className="text-red-600 text-xs">{errors.model_glb}</span>}
                        </label>
                        <label className="min-w-0 text-sm text-neutral-800">Ou reutilizar da release
                            <select value={data.model_source_release_id} onChange={(e) => setData("model_source_release_id", e.target.value)} className="mt-1 block w-full rounded-lg border-neutral-200 text-sm">
                                <option value="">Selecionar release</option>
                                {sourceOptions.filter((release) => release.combined).map((release) => <option key={release.id} value={release.id}>#{release.id} — {release.note}</option>)}
                            </select>
                            {errors.model_source_release_id && <span className="text-red-600 text-xs">{errors.model_source_release_id}</span>}
                        </label>
                    </div>}
                </fieldset>
                {data.model_mode === "split" && [["bust", "Busto"], ["full", "Corpo inteiro"]].map(([slot, label]) => <fieldset key={slot} className="min-w-0 rounded-lg border border-neutral-100 p-4">
                    <legend className="px-1 font-medium text-neutral-900">{label}</legend>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <label className="min-w-0 text-sm text-neutral-800">Novo GLB
                            <input type="file" accept=".glb,model/gltf-binary" onChange={(e) => setData(`${slot}_glb`, e.target.files?.[0] ?? null)} className="mt-1 block w-full min-w-0 text-sm" />
                            {errors[`${slot}_glb`] && <span className="text-red-600 text-xs">{errors[`${slot}_glb`]}</span>}
                        </label>
                        <label className="min-w-0 text-sm text-neutral-800">Ou reutilizar da release
                            <select value={data[`${slot}_source_release_id`]} onChange={(e) => setData(`${slot}_source_release_id`, e.target.value)} className="mt-1 block w-full rounded-lg border-neutral-200 text-sm">
                                <option value="">Selecionar release</option>
                                {/* A single-model file is the whole body: never offered as a plain bust (the server refuses it too). */}
                                {sourceOptions.filter((release) => slot !== "bust" || !release.combined).map((release) => <option key={release.id} value={release.id}>#{release.id} — {release.note}</option>)}
                            </select>
                            {errors[`${slot}_source_release_id`] && <span className="text-red-600 text-xs">{errors[`${slot}_source_release_id`]}</span>}
                        </label>
                    </div>
                </fieldset>)}
                <fieldset className="min-w-0 rounded-lg border border-neutral-100 p-4 space-y-3">
                    <legend className="px-1 font-medium text-neutral-900">Ambiente 3D · escritório</legend>
                    <p className="text-xs text-neutral-700">GLB autocontido até 64 MB. O escritório e a MIDA aparecem na mesma cena fullscreen. Sem GLB, mantém-se o visual atual.</p>
                    <label className="block text-sm text-neutral-800">Ambiente desta release
                        <select value={data.environment_mode} onChange={(e) => setData({ ...data, environment_mode: e.target.value, environment_glb: null, environment_source_release_id: "" })} className="mt-1 block w-full rounded-lg border-neutral-200 text-sm">
                            <option value="default">Sem escritório 3D</option><option value="upload">Enviar GLB do escritório</option><option value="reuse">Reutilizar de outra release</option>
                        </select>
                    </label>
                    {data.environment_mode === "upload" && <label className="block text-sm text-neutral-800">Novo ambiente GLB
                        <input type="file" accept=".glb,model/gltf-binary" onChange={(e) => setData("environment_glb", e.target.files?.[0] ?? null)} className="mt-1 block w-full min-w-0 text-sm" />
                    </label>}
                    {data.environment_mode === "reuse" && <label className="block text-sm text-neutral-800">Release de origem
                        <select value={data.environment_source_release_id} onChange={(e) => setData("environment_source_release_id", e.target.value)} className="mt-1 block w-full rounded-lg border-neutral-200 text-sm">
                            <option value="">Selecionar release</option>
                            {sourceOptions.filter((release) => release.environment).map((release) => <option key={release.id} value={release.id}>#{release.id} — {release.environment.original_name}</option>)}
                        </select>
                    </label>}
                    {(errors.environment_mode || errors.environment_glb || errors.environment_source_release_id) && <p className="text-xs text-red-600">{errors.environment_mode || errors.environment_glb || errors.environment_source_release_id}</p>}
                </fieldset>
                <fieldset className="min-w-0 rounded-lg border border-neutral-100 p-4 space-y-3">
                    <legend className="px-1 font-medium text-neutral-900">Configuração da cena · fullscreen</legend>
                    <label className="block text-sm text-neutral-800">Configuração desta release
                        <select value={data.scene_mode} onChange={(e) => setData({ ...data, scene_mode: e.target.value, scene_source_release_id: "" })} className="mt-1 block w-full rounded-lg border-neutral-200 text-sm">
                            <option value="default">Valores atuais</option><option value="new">Ajustar valores</option><option value="reuse">Reutilizar de outra release</option>
                        </select>
                    </label>
                    {data.scene_mode === "reuse" && <label className="block text-sm text-neutral-800">Release de origem
                        <select value={data.scene_source_release_id} onChange={(e) => setData("scene_source_release_id", e.target.value)} className="mt-1 block w-full rounded-lg border-neutral-200 text-sm">
                            <option value="">Selecionar release</option>
                            {sourceOptions.map((release) => <option key={release.id} value={release.id}>#{release.id} — {release.note}</option>)}
                        </select>
                    </label>}
                    {data.scene_mode === "new" && <div className="space-y-4">
                        <p className="text-xs text-neutral-700">Metros no espaço 3D; rotação em graus. Ajuste no preview antes de ativar.</p>
                        {sceneGroups.map(([title, fields]) => <div key={title} className="rounded-lg bg-neutral-50 p-3">
                            <h3 className="mb-2 text-sm font-medium text-neutral-900">{title}</h3>
                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                {fields.map(([key, label, min, max, step]) => <label key={key} className="block min-w-0 text-sm text-neutral-800">{label}
                                    <input type="number" min={min} max={max} step={step} value={data.scene[key]} onChange={(e) => setData("scene", { ...data.scene, [key]: e.target.value })} className="mt-1 block w-full rounded-lg border-neutral-200 text-sm" />
                                    {errors[`scene.${key}`] && <span className="text-xs text-red-600">{errors[`scene.${key}`]}</span>}
                                </label>)}
                            </div>
                        </div>)}
                    </div>}
                    {(errors.scene || errors.scene_source_release_id || errors.scene_mode) && <p className="text-xs text-red-600">{errors.scene || errors.scene_source_release_id || errors.scene_mode}</p>}
                </fieldset>
                <label className="block text-sm font-medium text-neutral-900">Nota da release
                    <textarea required maxLength={2000} value={data.note} onChange={(e) => setData("note", e.target.value)} rows={3} className="mt-1 block w-full rounded-lg border-neutral-200 text-sm font-normal" />
                    {errors.note && <span className="text-red-600 text-xs">{errors.note}</span>}
                </label>
                <button disabled={processing} className="inline-flex items-center justify-center rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary/90 disabled:opacity-50">Guardar rascunho</button>
            </form>

            <section className="rounded-2xl border border-neutral-100 bg-white p-4 shadow-sm sm:p-6 space-y-4">
                <h2 className="text-lg font-semibold text-neutral-900">Releases</h2>
                {actionError && <p role="alert" className="text-sm text-red-600">{actionError}</p>}
                {releases.length === 0 && <p className="text-sm text-neutral-700">Ainda não há releases. A Mida continua a usar os assets originais.</p>}
                {releases.map((release) => <article key={release.id} className="min-w-0 space-y-4 rounded-lg border border-neutral-100 p-4 sm:p-5">
                    <div className="flex items-start justify-between gap-3">
                        <div className="min-w-0 space-y-1">
                            <div className="flex flex-wrap items-center gap-2">
                                <h3 className="font-semibold text-neutral-900">Release #{release.id}</h3>
                                {release.id === activeReleaseId && <span className="rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-semibold text-green-800">ATIVA</span>}
                            </div>
                            <p className="text-xs text-neutral-600">{release.creator_name} · <time dateTime={release.created_at}>{formatDate(release.created_at)}</time></p>
                        </div>
                        {release.id !== activeReleaseId && <button type="button" onClick={() => destroy(release)} title={`Eliminar release #${release.id}`} aria-label={`Eliminar release #${release.id}`} className="shrink-0 rounded-lg p-1.5 text-neutral-600 hover:bg-red-50 hover:text-red-600 focus-visible:outline focus-visible:outline-2 focus-visible:outline-red-600"><Trash2 className="h-4 w-4" /></button>}
                    </div>
                    <div>
                        <h4 className="text-xs font-semibold uppercase tracking-wide text-neutral-600">Nota</h4>
                        <p className="mt-1 whitespace-pre-wrap break-words text-sm text-neutral-900">{release.note}</p>
                    </div>
                    {release.warnings?.length > 0 && <div role="note" className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                        <p className="font-semibold">Modelo incompleto: a Mida funciona, mas não a 100%</p>
                        <ul className="mt-1 list-disc pl-5">{release.warnings.map((warning) => <li key={warning}>{warning}</li>)}</ul>
                    </div>}
                    <div className="border-t border-neutral-50 pt-3">
                        <h4 className="text-xs font-semibold uppercase tracking-wide text-neutral-600">Assets</h4>
                        <dl className="mt-2 grid gap-2 sm:grid-cols-2">
                            {release.combined ? <div className="min-w-0 rounded-lg bg-neutral-50 p-3 sm:col-span-2">
                                <dt className="text-xs text-neutral-600">Modelo único · busto e corpo inteiro</dt>
                                <dd className="mt-1 break-all text-sm font-medium text-neutral-900">{release.bust.original_name}</dd>
                            </div> : <>
                                <div className="min-w-0 rounded-lg bg-neutral-50 p-3">
                                    <dt className="text-xs text-neutral-600">Busto</dt>
                                    <dd className="mt-1 break-all text-sm font-medium text-neutral-900">{release.bust.original_name}</dd>
                                </div>
                                <div className="min-w-0 rounded-lg bg-neutral-50 p-3">
                                    <dt className="text-xs text-neutral-600">Corpo inteiro</dt>
                                    <dd className="mt-1 break-all text-sm font-medium text-neutral-900">{release.full.original_name}</dd>
                                </div>
                            </>}
                            <div className="min-w-0 rounded-lg bg-neutral-50 p-3">
                                <dt className="text-xs text-neutral-600">Ambiente 3D · escritório</dt>
                                <dd className="mt-1 break-all text-sm font-medium text-neutral-900">{release.environment?.original_name ?? "Sem escritório 3D"}</dd>
                            </div>
                            <div className="min-w-0 rounded-lg bg-neutral-50 p-3">
                                <dt className="text-xs text-neutral-600">Cena · fullscreen</dt>
                                <dd className="mt-1 space-y-1 text-xs text-neutral-900">
                                    {release.scene.source_release_id && <p className="text-neutral-600">Reutilizada da release #{release.scene.source_release_id}</p>}
                                    <p>Câmara X {release.scene.camera_x} m / distância {release.scene.camera_distance} m / altura {release.scene.camera_target_y} m · Luz {release.scene.light_intensity}×</p>
                                    <p>MIDA ({release.scene.avatar_x}, {release.scene.avatar_y}, {release.scene.avatar_z}) m · rotação {release.scene.avatar_rotation_y}° · escala {release.scene.model_scale}×</p>
                                    <p>Escritório ({release.scene.environment_x}, {release.scene.environment_y}, {release.scene.environment_z}) m · rotação {release.scene.environment_rotation_y}° · escala {release.scene.environment_scale}×</p>
                                </dd>
                            </div>
                        </dl>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Link className="inline-flex items-center justify-center rounded-lg border border-neutral-200 px-4 py-2 text-sm font-medium text-neutral-800 hover:bg-neutral-50" href={route("admin.mida-assets.preview", release.id)}>Preview</Link>
                        {release.id !== activeReleaseId && <button type="button" className="inline-flex items-center justify-center rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary/90" onClick={() => activate(release)}>{activeReleaseId && release.id < activeReleaseId ? "Reativar" : "Ativar"}</button>}
                    </div>
                </article>)}
                {releasesPagination.last_page > 1 && <nav className="flex gap-2 text-sm" aria-label="Paginação de releases">
                    {releasesPagination.prev_page_url && <Link preserveState preserveScroll href={releasesPagination.prev_page_url}>Anterior</Link>}
                    <span>Página {releasesPagination.current_page} de {releasesPagination.last_page}</span>
                    {releasesPagination.next_page_url && <Link preserveState preserveScroll href={releasesPagination.next_page_url}>Seguinte</Link>}
                </nav>}
            </section>

            <section className="rounded-2xl border border-neutral-100 bg-white p-4 shadow-sm sm:p-6 space-y-3">
                <h2 className="text-lg font-semibold text-neutral-900">Histórico de ativações</h2>
                {events.length === 0 && <p className="text-sm text-neutral-700">Ainda sem ativações.</p>}
                {events.length > 0 && <ol className="divide-y divide-neutral-50">
                    {events.map((event) => <li key={event.id} className="py-3 first:pt-0 last:pb-0">
                        <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                            <p className="text-sm font-medium text-neutral-900">{event.from_release_id ? `#${event.from_release_id}` : "Assets originais"} → #{event.to_release_id}</p>
                            <time dateTime={event.created_at} className="text-xs text-neutral-600">{formatDate(event.created_at)}</time>
                        </div>
                        <p className="mt-1 text-xs text-neutral-600">{event.actor_name ?? "Sem utilizador registado"}</p>
                        {event.reason && <p className="mt-1 break-words text-sm text-neutral-800">Motivo: {event.reason}</p>}
                    </li>)}
                </ol>}
                {eventsPagination.last_page > 1 && <nav className="flex gap-2 text-sm" aria-label="Paginação do histórico">
                    {eventsPagination.prev_page_url && <Link preserveState preserveScroll href={eventsPagination.prev_page_url}>Anterior</Link>}
                    <span>Página {eventsPagination.current_page} de {eventsPagination.last_page}</span>
                    {eventsPagination.next_page_url && <Link preserveState preserveScroll href={eventsPagination.next_page_url}>Seguinte</Link>}
                </nav>}
            </section>
        </main>
    </AuthenticatedLayout>;
}
