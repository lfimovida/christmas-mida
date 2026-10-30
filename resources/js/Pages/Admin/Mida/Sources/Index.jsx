import { Head, Link, useForm, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import InputError from "@/Components/InputError";
import TextInput from "@/Components/TextInput";
import PrimaryButton from "@/Components/PrimaryButton";

const date = (value) => value ? new Date(value).toLocaleString("pt-PT") : "—";
const types = { dre: "DRE · Oficial", impic: "IMPIC · Oficial", internal_document: "Documentos · Interna L&F" };
const states = { never_run: "Ainda não executada", running: "Em processamento", success: "Concluída", partial: "Concluída com falhas", failed: "Falhou" };

export default function Index({ auth, sources = [], midaEnabled }) {
    const { flash = {} } = usePage().props;
    const form = useForm({ name: "", description: "", type: "internal_document", enabled: true });
    const create = (event) => {
        event.preventDefault();
        form.post(route("admin.mida.sources.store"), { onSuccess: () => form.reset() });
    };
    return <AuthenticatedLayout user={auth.user}>
        <Head title="Fontes da MIDA" />
        <main className="mx-auto max-w-6xl space-y-6 p-4 sm:p-8">
            <div><h1 className="text-2xl font-bold">MIDA · Fontes</h1><p className="mt-1 text-sm text-neutral-600">Fontes oficiais e conhecimento interno da L&amp;F.</p></div>
            {flash.success && <p role="status" className="rounded-lg bg-green-50 p-3 text-green-800">{flash.success}</p>}
            {!midaEnabled && <p className="rounded-lg bg-amber-50 p-3 text-amber-800">A MIDA está desativada neste ambiente. Pode gerir fontes, mas o processamento está indisponível.</p>}
            {[{ title: "Fontes oficiais", match: (s) => ["dre", "impic"].includes(s.type) }, { title: "Fontes internas da L&F", match: (s) => s.type === "internal_document" }].map((group) => <section key={group.title} className="rounded-2xl border bg-white p-5 shadow-sm">
                <h2 className="text-lg font-semibold">{group.title}</h2>
                <div className="mt-4 grid gap-3 md:grid-cols-2">
                    {sources.filter(group.match).map((source) => <Link key={source.id} href={route("admin.mida.sources.show", source.key)} className="rounded-lg border p-4 hover:bg-neutral-50">
                        <div className="flex items-center justify-between gap-3">
                            <h3 className="font-semibold">{source.name}</h3>
                            <span className={source.enabled ? "text-green-800" : "text-neutral-600"}>{source.enabled ? "Ativa" : "Desativada"}</span>
                        </div>
                        <p className="mt-1 text-xs text-neutral-500">{types[source.type]} · {states[source.status] || source.status}</p>
                        <p className="mt-2 text-xs text-neutral-500">Última tentativa: {date(source.last_attempt_at)} · Último sucesso: {date(source.last_success_at)}</p>
                        {source.last_error && <p className="mt-2 text-xs text-red-700">{source.last_error}</p>}
                    </Link>)}
                    {sources.filter(group.match).length === 0 && <p className="text-sm text-neutral-600">Ainda não existem fontes.</p>}
                </div>
            </section>)}
            <section className="rounded-2xl border bg-white p-5 shadow-sm">
                <h2 className="text-lg font-semibold">Criar fonte interna</h2>
                <form onSubmit={create} className="mt-4 grid gap-3 md:grid-cols-2">
                    <div><label htmlFor="name">Nome</label><TextInput id="name" className="mt-1 w-full" value={form.data.name} onChange={(e) => form.setData("name", e.target.value)} maxLength={255} required /><InputError message={form.errors.name} /></div>
                    <div><label htmlFor="description">Descrição (opcional)</label><TextInput id="description" className="mt-1 w-full" value={form.data.description} onChange={(e) => form.setData("description", e.target.value)} maxLength={2000} /><InputError message={form.errors.description} /></div>
                    <label className="flex items-center gap-2 text-sm md:col-span-2"><input type="checkbox" checked={form.data.enabled} onChange={(e) => form.setData("enabled", e.target.checked)} /> Fonte ativa</label>
                    <div><InputError message={form.errors.enabled || form.errors.type} /><PrimaryButton disabled={form.processing}>Criar fonte</PrimaryButton></div>
                </form>
            </section>
        </main>
    </AuthenticatedLayout>;
}
