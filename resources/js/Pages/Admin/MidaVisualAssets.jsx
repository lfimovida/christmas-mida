import { Head, Link, router, useForm } from "@inertiajs/react";
import { useEffect, useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";

export default function MidaVisualAssets({ auth, releases = [], activeReleaseId = null, revision = 0, events = [], uploadTooLarge = false }) {
    const { data, setData, post, processing, errors } = useForm({
        bust_glb: null, full_glb: null, bust_source_release_id: "", full_source_release_id: "", note: "",
    });
    const [activationError, setActivationError] = useState("");
    const [serverRejectedUpload, setServerRejectedUpload] = useState(false);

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
        setActivationError("");
        router.post(route("admin.mida-assets.activate", release.id), {
            expected_revision: revision, reason,
        }, { onError: (errors) => setActivationError(errors.expected_revision || "Não foi possível ativar a release.") });
    };

    return <AuthenticatedLayout user={auth.user}>
        <Head title="Assets visuais da Mida" />
        <main className="py-8 max-w-6xl mx-auto px-4 space-y-6">
            <header>
                <h1 className="text-2xl font-bold text-primary">Mida · Assets visuais</h1>
                <p className="text-sm text-gray-600">Ambiente DEV · Release ativa: {activeReleaseId ? `#${activeReleaseId}` : "assets originais"}</p>
            </header>

            <form onSubmit={(e) => { e.preventDefault(); post(route("admin.mida-assets.store"), { forceFormData: true }); }} className="bg-white rounded-lg shadow p-6 space-y-4">
                <h2 className="font-semibold">Nova release</h2>
                <p className="text-sm text-gray-600">Para cada slot, carregue um GLB ou escolha explicitamente uma release existente.</p>
                {(uploadTooLarge || serverRejectedUpload) && <p role="alert" className="rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700">O upload excedeu o limite deste servidor. Reduza o tamanho dos ficheiros GLB e tente novamente.</p>}
                {[["bust", "Busto"], ["full", "Corpo inteiro"]].map(([slot, label]) => <fieldset key={slot} className="grid sm:grid-cols-2 gap-3">
                    <legend className="font-medium">{label}</legend>
                    <label className="text-sm">Novo GLB
                        <input type="file" accept=".glb,model/gltf-binary" onChange={(e) => setData(`${slot}_glb`, e.target.files?.[0] ?? null)} className="block mt-1" />
                        {errors[`${slot}_glb`] && <span className="text-red-600 text-xs">{errors[`${slot}_glb`]}</span>}
                    </label>
                    <label className="text-sm">Ou reutilizar da release
                        <select value={data[`${slot}_source_release_id`]} onChange={(e) => setData(`${slot}_source_release_id`, e.target.value)} className="block w-full rounded border-gray-300 mt-1">
                            <option value="">Selecionar release</option>
                            {releases.map((release) => <option key={release.id} value={release.id}>#{release.id} — {release.note}</option>)}
                        </select>
                        {errors[`${slot}_source_release_id`] && <span className="text-red-600 text-xs">{errors[`${slot}_source_release_id`]}</span>}
                    </label>
                </fieldset>)}
                <label className="block text-sm">Nota da release
                    <textarea required maxLength={2000} value={data.note} onChange={(e) => setData("note", e.target.value)} className="mt-1 block w-full rounded border-gray-300" />
                    {errors.note && <span className="text-red-600 text-xs">{errors.note}</span>}
                </label>
                <button disabled={processing} className="px-4 py-2 rounded bg-primary text-white disabled:opacity-50">Guardar draft</button>
            </form>

            <section className="bg-white rounded-lg shadow p-6 space-y-3">
                <h2 className="font-semibold">Releases</h2>
                {activationError && <p role="alert" className="text-sm text-red-600">{activationError}</p>}
                {releases.length === 0 && <p className="text-sm text-gray-600">Ainda não há releases. A Mida continua a usar os assets originais.</p>}
                {releases.map((release) => <article key={release.id} className="border-t py-3 flex flex-wrap justify-between gap-3">
                    <div className="text-sm">
                        <p className="font-medium">#{release.id} {release.id === activeReleaseId && <span className="text-green-700">· Ativa</span>}</p>
                        <p>{release.note}</p>
                        <p className="text-gray-500">{release.creator_name} · {release.created_at}</p>
                        <p className="text-gray-500">Busto: {release.bust.original_name} · {release.bust.hash.slice(0, 12)}…</p>
                        <p className="text-gray-500">Corpo: {release.full.original_name} · {release.full.hash.slice(0, 12)}…</p>
                    </div>
                    <div className="flex gap-3 items-start text-sm">
                        <Link className="text-primary underline" href={route("admin.mida-assets.preview", release.id)}>Preview</Link>
                        {release.id !== activeReleaseId && <button type="button" className="text-primary underline" onClick={() => activate(release)}>{activeReleaseId && release.id < activeReleaseId ? "Reativar" : "Ativar"}</button>}
                    </div>
                </article>)}
            </section>

            <section className="bg-white rounded-lg shadow p-6 space-y-2">
                <h2 className="font-semibold">Histórico de ativações</h2>
                {events.length === 0 && <p className="text-sm text-gray-600">Ainda sem ativações.</p>}
                {events.map((event) => <p key={event.id} className="text-sm border-t pt-2">
                    {event.created_at} · #{event.from_release_id ?? "original"} → #{event.to_release_id} · {event.actor_name ?? "Utilizador removido"}{event.reason && ` · ${event.reason}`}
                </p>)}
            </section>
        </main>
    </AuthenticatedLayout>;
}
