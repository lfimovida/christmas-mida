import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import InputError from "@/Components/InputError";
import AccountingFlash from "@/Components/Accounting/AccountingFlash";
import { Head, Link, useForm } from "@inertiajs/react";

// LF-1656 — «Contabilidade»: a lista dos pacotes mensais e o carregamento sem
// mês escolhido (cada documento vai para o mês da data que a IA ler).
export default function AccountingIndex({ auth, months = [], maxFiles = 60, flash = {} }) {
    const form = useForm({ files: [] });

    const submit = (e) => {
        e.preventDefault();
        form.post(route("accounting.upload"), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => form.reset("files"),
        });
    };

    return (
        <>
            <Head title="Contabilidade" />
            <AuthenticatedLayout
                user={auth?.user}
                header={<h2 className="font-semibold text-xl text-neutral-900 leading-tight">Contabilidade</h2>}
            >
                <div className="py-12">
                    <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
                        <div>
                            <h1 className="text-3xl font-bold text-primary mb-1">Contabilidade</h1>
                            <p className="text-neutral-600 text-sm">
                                O pacote de cada mês para enviar à contabilidade: os documentos que carregar, os recibos
                                dos agentes já carregados na plataforma, a leitura por IA, as verificações e a exportação
                                (ZIP + Excel).
                            </p>
                        </div>

                        <AccountingFlash flash={flash} />

                        <form onSubmit={submit} className="bg-white rounded-lg shadow-sm p-6 space-y-3">
                            <h2 className="font-semibold text-neutral-900">Carregar documentos</h2>
                            <p className="text-sm text-neutral-600">
                                PDF, JPG ou PNG, até 16 MB cada e {maxFiles} de cada vez. Cada documento vai para o mês
                                da data do documento quando a leitura terminar (até lá, fica no mês corrente). Para os pôr
                                num mês à escolha, carregue-os na página desse mês.
                            </p>
                            <input
                                type="file"
                                multiple
                                accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"
                                aria-label="Documentos a carregar"
                                onChange={(e) => form.setData("files", Array.from(e.target.files ?? []))}
                                className="block w-full text-sm text-neutral-700"
                            />
                            <InputError message={form.errors.files ?? form.errors["files.0"]} />
                            <button
                                type="submit"
                                disabled={form.processing || form.data.files.length === 0}
                                className="px-4 py-2 rounded-lg bg-primary text-white text-sm font-medium disabled:opacity-50"
                            >
                                {form.processing ? "A carregar…" : "Carregar"}
                            </button>
                        </form>

                        <div className="bg-white rounded-lg shadow-sm overflow-hidden">
                            <ul className="divide-y divide-neutral-100">
                                {months.map((m) => (
                                    <li key={`${m.year}-${m.month}`}>
                                        <Link
                                            href={route("accounting.month", [m.year, m.month])}
                                            className="flex items-center justify-between px-6 py-4 hover:bg-neutral-50"
                                        >
                                            <span className="font-medium text-neutral-900">{m.label}</span>
                                            <span className="text-sm text-neutral-600">
                                                {m.documents === 1 ? "1 documento" : `${m.documents} documentos`}
                                                {m.unread > 0 && ` · ${m.unread} por ler`}
                                                {m.to_confirm > 0 && ` · ${m.to_confirm} da caixa de email por confirmar`}
                                            </span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}
