import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import { useRef, useState } from "react";
import DeleteConfirmationDialog from "@/Components/DeleteConfirmationDialog";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import InputError from "@/Components/InputError";
import TextInput from "@/Components/TextInput";
import PrimaryButton from "@/Components/PrimaryButton";

const date = (v) => v ? new Date(v).toLocaleString("pt-PT") : "—";
const states = { never_run: "Ainda não executada", running: "Em processamento", success: "Concluída", partial: "Concluída com falhas", failed: "Falhou" };

export default function Show({ auth, source, documents = [], midaEnabled }) {
    const { flash = {} } = usePage().props;
    const internal = source.type === "internal_document";
    const edit = useForm(internal ? { name: source.name, description: source.description || "", enabled: source.enabled } : { enabled: source.enabled });
    const upload = useForm({ title: "", document: null });
    const fileInput = useRef(null);
    const [documentToRemove, setDocumentToRemove] = useState(null);
    const [removing, setRemoving] = useState(false);
    const [removeError, setRemoveError] = useState(null);
    const save = (e) => { e.preventDefault(); edit.put(route("admin.mida.sources.update", source.key)); };
    const send = (e) => {
        e.preventDefault();
        upload.post(route("admin.mida.sources.documents.store", source.key), {
            forceFormData: true,
            onSuccess: () => { upload.reset(); if (fileInput.current) fileInput.current.value = ""; },
        });
    };
    const remove = () => router.delete(route("admin.mida.sources.documents.destroy", [source.key, documentToRemove.id]), {
        onStart: () => { setRemoving(true); setRemoveError(null); },
        onError: (errors) => setRemoveError(errors.document || "Não foi possível remover o documento."),
        onSuccess: () => setDocumentToRemove(null),
        onFinish: () => setRemoving(false),
    });
    return <AuthenticatedLayout user={auth.user}>
        <Head title={"Fonte · " + source.name} />
        <main className="mx-auto max-w-5xl space-y-6 p-4 sm:p-8">
            <Link href={route("admin.mida.sources.index")} className="text-sm text-primary">← Voltar às fontes</Link>
            {flash.success && <p role="status" className="rounded-lg bg-green-50 p-3 text-green-800">{flash.success}</p>}
            {flash.error && <p role="alert" className="rounded-lg bg-red-50 p-3 text-red-800">{flash.error}</p>}
            {!midaEnabled && <p className="rounded-lg bg-amber-50 p-3 text-amber-800">A MIDA está desativada neste ambiente. O processamento está indisponível.</p>}
            <section className="rounded-2xl border bg-white p-5 shadow-sm">
                <h1 className="text-2xl font-bold">{source.name}</h1>
                <p className="mt-1 text-sm text-neutral-600">{internal ? "Documentos internos da L&F" : "Fonte oficial · " + source.type.toUpperCase()}</p>
                <form onSubmit={save} className="mt-5 grid gap-3 md:grid-cols-2">
                    {internal && <>
                        <div><label htmlFor="name">Nome</label><TextInput id="name" className="mt-1 w-full" value={edit.data.name} onChange={(e) => edit.setData("name", e.target.value)} maxLength={255} required /><InputError message={edit.errors.name} /></div>
                        <div><label htmlFor="description">Descrição (opcional)</label><TextInput id="description" className="mt-1 w-full" value={edit.data.description} onChange={(e) => edit.setData("description", e.target.value)} maxLength={2000} /><InputError message={edit.errors.description} /></div>
                    </>}
                    <label className="flex items-center gap-2 text-sm md:col-span-2"><input type="checkbox" checked={!!edit.data.enabled} onChange={(e) => edit.setData("enabled", e.target.checked)} /> Fonte ativa</label>
                    <p className="text-xs text-neutral-600 md:col-span-2">Desativar suspende o processamento e a pesquisa. Os documentos são conservados para reativação.</p>
                    <div><InputError message={edit.errors.enabled} /><PrimaryButton disabled={edit.processing}>Guardar</PrimaryButton></div>
                </form>
                <dl className="mt-5 grid gap-2 text-sm md:grid-cols-3">
                    <div><dt className="text-neutral-500">Estado</dt><dd>{states[source.status] || source.status}</dd></div>
                    <div><dt className="text-neutral-500">Última tentativa</dt><dd>{date(source.last_attempt_at)}</dd></div>
                    <div><dt className="text-neutral-500">Último sucesso</dt><dd>{date(source.last_success_at)}</dd></div>
                </dl>
                {source.last_error && <p className="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-700">{source.last_error}</p>}
            </section>
            {internal && <section className="rounded-2xl border bg-white p-5 shadow-sm">
                <h2 className="text-lg font-semibold">Documentos</h2>
                <p className="mt-1 text-xs text-neutral-500">PDF digital até 15 MB. Scans e imagens ainda não são suportados. Carregue apenas conhecimento destinado a ser partilhado com os utilizadores da MIDA.</p>
                <form onSubmit={send} className="mt-4 grid gap-3 md:grid-cols-2">
                    <div><label htmlFor="title">Título (opcional)</label><TextInput id="title" className="mt-1 w-full" value={upload.data.title} onChange={(e) => upload.setData("title", e.target.value)} maxLength={255} /><InputError message={upload.errors.title} /></div>
                    <div><label htmlFor="document">PDF digital</label><input ref={fileInput} id="document" type="file" accept="application/pdf,.pdf" className="mt-1 block w-full text-sm" onChange={(e) => upload.setData("document", e.target.files[0])} required /><InputError message={upload.errors.document} /></div>
                    <div><PrimaryButton disabled={upload.processing || !source.enabled || !midaEnabled}>{upload.processing ? "A processar…" : !source.enabled ? "Ative a fonte para carregar" : "Carregar PDF"}</PrimaryButton></div>
                </form>
                {removeError && <p role="alert" className="mt-3 text-sm text-red-700">{removeError}</p>}
                <div className="mt-6 space-y-3">
                    {documents.map((document) => <article key={document.id} className="flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3">
                        <div><h3 className="font-medium">{document.title || document.filename}</h3><p className="text-xs text-neutral-500">{states[document.status] || document.status} · Última tentativa: {date(document.last_attempt_at)} · Indexado: {date(document.indexed_at)}</p>{document.last_error && <p className="text-xs text-red-700">{document.last_error}</p>}</div>
                        <div className="flex gap-2"><a className="rounded-lg border px-3 py-1 text-sm" href={route("admin.mida.sources.documents.download", [source.key, document.id])}>Download</a><button type="button" onClick={() => { setRemoveError(null); setDocumentToRemove(document); }} className="rounded-lg border border-red-200 px-3 py-1 text-sm text-red-700">Remover</button></div>
                    </article>)}
                    {documents.length === 0 && <p className="text-sm text-neutral-600">Ainda não há documentos.</p>}
                </div>
            </section>}
            {documentToRemove && <DeleteConfirmationDialog isOpen={true} loading={removing} title="Remover documento?" description="O documento e o respetivo conteúdo pesquisável serão removidos." onClose={() => { if (!removing) setDocumentToRemove(null); }} onConfirm={remove} />}
        </main>
    </AuthenticatedLayout>;
}
