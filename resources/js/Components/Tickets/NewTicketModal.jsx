import InputError from "@/Components/InputError";
import PrimaryButton from "@/Components/PrimaryButton";
import { Link, router, usePage } from "@inertiajs/react";
import { useEffect, useState } from "react";

// LF-100391 — abrir um ticket sem sair da página onde se está. A página atual
// segue com o ticket (só quem gere os tickets a vê), e os erros de validação
// vêm num saco próprio (`newTicket`) para não aparecerem nos campos da página
// de baixo que por acaso tenham o mesmo nome.
//
// A janela vive no AuthenticatedLayout, em todas as páginas, e o layout é
// montado fora de um browser em vários testes de páginas. Por isso não importa
// nada que mexa no document ao ser carregado: nem o Dialog do headlessui (daí a
// janela própria, abaixo), nem o `sonner` (o toast carrega-se no envio), nem o
// useForm (os stubs do Inertia desses testes só têm router/usePage/Link).
const EMPTY = {
    category: "",
    title: "",
    description: "",
    process_reference: "",
    attachment: null,
};

export default function NewTicketModal({ show, onClose }) {
    const { ticketCategories = [] } = usePage().props;
    const [data, setFields] = useState(EMPTY);
    const [errors, setErrors] = useState({});
    const [processing, setProcessing] = useState(false);
    const [fileKey, setFileKey] = useState(0);

    const setData = (key, value) => setFields((d) => ({ ...d, [key]: value }));

    useEffect(() => {
        if (!show) {
            setErrors({});
            return undefined;
        }
        const onKey = (e) => {
            if (e.key === "Escape") onClose();
        };
        document.addEventListener("keydown", onKey);
        return () => document.removeEventListener("keydown", onKey);
    }, [show]);

    const close = () => {
        setErrors({});
        onClose();
    };

    const submit = (e) => {
        e.preventDefault();
        router.post(
            route("tickets.store"),
            // A página de onde o ticket parte, lida no momento do envio.
            { ...data, page_url: typeof window !== "undefined" ? window.location.href : "" },
            {
                errorBag: "newTicket",
                forceFormData: true,
                preserveScroll: true,
                preserveState: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onError: (errs) => setErrors(errs || {}),
                onSuccess: (page) => {
                    setErrors({});
                    setFields(EMPTY);
                    setFileKey((k) => k + 1);
                    onClose();
                    import("@/Components/toast").then(({ toastFlash }) => toastFlash(page, "Ticket enviado."));
                },
            }
        );
    };

    if (!show) return null;

    const fieldClass = "w-full rounded-md border-gray-300 focus:border-accent focus:ring-accent text-sm";

    return (
        <div className="fixed inset-0 z-50 flex items-start sm:items-center justify-center overflow-y-auto px-4 py-6">
            <div className="fixed inset-0 bg-gray-500/75" aria-hidden="true" onClick={close} />
            <form
                onSubmit={submit}
                role="dialog"
                aria-modal="true"
                aria-label="Novo ticket"
                className="relative w-full sm:max-w-lg bg-white rounded-lg shadow-xl p-6 space-y-4"
            >
                <div className="flex items-start justify-between gap-4">
                    <div>
                        <h2 className="text-xl font-bold text-primary">Novo ticket</h2>
                        <p className="text-sm text-gray-600 mt-1">
                            Um problema, uma dúvida ou um pedido — a equipa responde aqui.
                        </p>
                    </div>
                    <Link
                        href={route("tickets.index")}
                        onClick={close}
                        className="text-sm font-semibold text-accent hover:underline whitespace-nowrap"
                    >
                        Os meus tickets
                    </Link>
                </div>

                <div>
                    <label htmlFor="ticket-category" className="block text-sm font-semibold text-gray-700 mb-1">Categoria</label>
                    <select
                        id="ticket-category"
                        className={fieldClass}
                        value={data.category}
                        onChange={(e) => setData("category", e.target.value)}
                        required
                    >
                        <option value="">Escolha…</option>
                        {ticketCategories.map((c) => (
                            <option key={c.value} value={c.value}>{c.label}</option>
                        ))}
                    </select>
                    <InputError message={errors.category} className="mt-1" />
                </div>

                <div>
                    <label htmlFor="ticket-title" className="block text-sm font-semibold text-gray-700 mb-1">Título</label>
                    <input
                        id="ticket-title"
                        type="text"
                        maxLength={200}
                        className={fieldClass}
                        value={data.title}
                        onChange={(e) => setData("title", e.target.value)}
                        required
                    />
                    <InputError message={errors.title} className="mt-1" />
                </div>

                <div>
                    <label htmlFor="ticket-description" className="block text-sm font-semibold text-gray-700 mb-1">Descrição</label>
                    <textarea
                        id="ticket-description"
                        rows={5}
                        maxLength={10000}
                        className={fieldClass}
                        placeholder="O que aconteceu, o que esperava, e os passos para chegar lá."
                        value={data.description}
                        onChange={(e) => setData("description", e.target.value)}
                        required
                    />
                    <InputError message={errors.description} className="mt-1" />
                </div>

                <div>
                    <label htmlFor="ticket-process" className="block text-sm font-semibold text-gray-700 mb-1">
                        Número do processo <span className="font-normal text-gray-500">(opcional)</span>
                    </label>
                    <input
                        id="ticket-process"
                        type="text"
                        maxLength={40}
                        className={fieldClass}
                        placeholder="Ex.: 5012 ou LFI.09.004"
                        value={data.process_reference}
                        onChange={(e) => setData("process_reference", e.target.value)}
                    />
                    <InputError message={errors.process_reference} className="mt-1" />
                </div>

                <div>
                    <label htmlFor="ticket-attachment" className="block text-sm font-semibold text-gray-700 mb-1">
                        Anexo <span className="font-normal text-gray-500">(opcional — PDF, JPG ou PNG, até 10 MB)</span>
                    </label>
                    <input
                        key={fileKey}
                        id="ticket-attachment"
                        type="file"
                        accept=".pdf,.jpg,.jpeg,.png"
                        className="block w-full text-sm text-gray-700"
                        onChange={(e) => setData("attachment", e.target.files?.[0] ?? null)}
                    />
                    <InputError message={errors.attachment} className="mt-1" />
                </div>

                <p className="text-xs text-gray-600 bg-gray-50 rounded-md p-3">
                    Não escreva nomes, NIF ou outros dados de clientes: o número do processo chega para a
                    equipa o encontrar. O título do ticket é partilhado com a equipa técnica.
                </p>

                <div className="flex justify-end gap-3">
                    <button type="button" onClick={close} className="px-4 py-2 text-sm font-semibold text-gray-700 hover:underline">
                        Cancelar
                    </button>
                    <PrimaryButton type="submit" disabled={processing}>
                        {processing ? "A enviar…" : "Enviar ticket"}
                    </PrimaryButton>
                </div>
            </form>
        </div>
    );
}
