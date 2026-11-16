import InputError from "@/Components/InputError";
import PrimaryButton from "@/Components/PrimaryButton";
import { Link, router, usePage } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";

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

const FOCUSABLE =
    'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

// Os elementos onde o Tab pára, pela ordem do documento, dentro da janela.
export function focusablesIn(panel) {
    if (!panel) return [];
    return [...panel.querySelectorAll(FOCUSABLE)].filter((el) => !el.closest("[hidden], [inert]") && el.getClientRects().length > 0);
}

// Tab no último → primeiro; Shift+Tab no primeiro → último; e um Tab com o
// foco fora da janela (um clique no fundo, por exemplo) volta para dentro.
export function trapTab(e, panel) {
    const items = focusablesIn(panel);
    if (!panel || items.length === 0) return;
    const first = items[0];
    const last = items[items.length - 1];
    const active = panel.ownerDocument.activeElement;
    if (!panel.contains(active)) {
        e.preventDefault();
        (e.shiftKey ? last : first).focus();
    } else if (e.shiftKey && (active === first || active === panel)) {
        e.preventDefault();
        last.focus();
    } else if (!e.shiftKey && active === last) {
        e.preventDefault();
        first.focus();
    }
}

export default function NewTicketModal({ show, onClose }) {
    const { ticketCategories = [] } = usePage().props;
    const [data, setFields] = useState(EMPTY);
    const [errors, setErrors] = useState({});
    const [processing, setProcessing] = useState(false);
    const [fileKey, setFileKey] = useState(0);
    const panelRef = useRef(null);

    const setData = (key, value) => setFields((d) => ({ ...d, [key]: value }));

    useEffect(() => {
        if (!show) {
            setErrors({});
            return undefined;
        }
        // Janela modal (aria-modal): o foco entra nela ao abrir e o Tab /
        // Shift+Tab dão a volta dentro dela, sem passar para a página de trás
        // (Vitor, #992: o Tab ia para a navegação por baixo do formulário).
        const onKey = (e) => {
            if (e.key === "Escape") {
                onClose();
                return;
            }
            if (e.key === "Tab") trapTab(e, panelRef.current);
        };
        document.addEventListener("keydown", onKey);
        const panel = panelRef.current;
        if (panel && !panel.contains(document.activeElement)) {
            (panel.querySelector('select, input:not([type="hidden"]), textarea') || focusablesIn(panel)[0] || panel).focus();
        }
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

    const fieldClass = "w-full rounded-lg border-neutral-200 focus:border-accent focus:ring-accent text-sm";

    return (
        <div className="fixed inset-0 z-50 flex items-start sm:items-center justify-center overflow-y-auto px-4 py-6">
            <div className="fixed inset-0 bg-neutral-500/75" aria-hidden="true" onClick={close} />
            <form
                ref={panelRef}
                tabIndex={-1}
                onSubmit={submit}
                role="dialog"
                aria-modal="true"
                aria-label="Novo ticket"
                className="relative w-full sm:max-w-lg bg-white rounded-lg shadow-sm p-6 space-y-4"
            >
                <div className="flex items-start justify-between gap-4">
                    <div>
                        <h2 className="text-xl font-bold text-primary">Novo ticket</h2>
                        <p className="text-sm text-neutral-700 mt-1">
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
                    <label htmlFor="ticket-category" className="block text-sm font-semibold text-neutral-800 mb-1">Categoria</label>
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
                    <label htmlFor="ticket-title" className="block text-sm font-semibold text-neutral-800 mb-1">Título</label>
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
                    <label htmlFor="ticket-description" className="block text-sm font-semibold text-neutral-800 mb-1">Descrição</label>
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
                    <label htmlFor="ticket-process" className="block text-sm font-semibold text-neutral-800 mb-1">
                        Número do processo <span className="font-normal text-neutral-600">(opcional)</span>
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
                    <label htmlFor="ticket-attachment" className="block text-sm font-semibold text-neutral-800 mb-1">
                        Anexo <span className="font-normal text-neutral-600">(opcional — PDF, JPG ou PNG, até 10 MB)</span>
                    </label>
                    <input
                        key={fileKey}
                        id="ticket-attachment"
                        type="file"
                        accept=".pdf,.jpg,.jpeg,.png"
                        className="block w-full text-sm text-neutral-800"
                        onChange={(e) => setData("attachment", e.target.files?.[0] ?? null)}
                    />
                    <InputError message={errors.attachment} className="mt-1" />
                </div>

                <p className="text-xs text-neutral-700 bg-neutral-50 rounded-lg p-3">
                    Não escreva nomes, NIF ou outros dados de clientes: o número do processo chega para a
                    equipa o encontrar.
                </p>

                <div className="flex justify-end gap-3">
                    <button type="button" onClick={close} className="px-4 py-2 text-sm font-semibold text-neutral-800 hover:underline">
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
