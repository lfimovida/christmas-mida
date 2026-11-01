import { useState } from "react";
import { router } from "@inertiajs/react";
import { handleToast } from "@/Components/toast";
import { Button } from "@/Components/ui/button";
import { extraTitlesToSend } from "@/lib/extraDocumentRequests";

/**
 * LF-1101 — «Outros documentos»: pedidos de documentos OPCIONAIS que a gestora
 * acrescenta a este processo, com o título que ela escreve. Aparecem na página
 * do cliente como campos opcionais (nunca bloqueiam a submissão nem geram
 * lembretes) e o que o cliente lá carrega entra no painel acima, para validar.
 *
 * As flags vêm do servidor (FundingExtraDocumentRequestService::panelPayload),
 * das mesmas guardas que as rotas usam.
 */
export default function ExtraDocumentRequestsCard({ proposalId, requests = {} }) {
    const items = Array.isArray(requests.items) ? requests.items : [];
    const max = requests.max || 10;
    const titleMax = requests.title_max || 120;
    const [drafts, setDrafts] = useState([""]);
    const [notify, setNotify] = useState(true);
    const [busy, setBusy] = useState(null);
    const [editing, setEditing] = useState(null);
    const [editTitle, setEditTitle] = useState("");

    const canManage = !!requests.can_manage;
    const toSend = extraTitlesToSend(drafts, titleMax);
    const room = Math.max(0, max - items.length);

    const done = (fallback) => ({
        preserveScroll: true,
        onSuccess: (page) => {
            const flash = page?.props?.flash || {};
            if (flash.warning) handleToast({ message: flash.warning, type: "warning" });
            else handleToast({ message: flash.success || fallback, type: "success" });
        },
        onError: (errors) => handleToast({
            message: errors?.extra_requests || Object.values(errors || {})[0] || "Não foi possível concluir a ação.",
            type: "error",
        }),
        onFinish: () => setBusy(null),
    });

    const save = () => {
        if (busy || !toSend.length) return;
        setBusy("create");
        router.post(route("process.docs.extra-requests.store", { proposalId }), { titles: toSend, notify: notify && !!requests.can_notify }, {
            ...done("Pedido guardado."),
            onSuccess: (page) => {
                setDrafts([""]);
                done("Pedido guardado.").onSuccess(page);
            },
        });
    };

    const rename = (id) => {
        if (busy || !editTitle.trim()) return;
        setBusy(`rename-${id}`);
        router.patch(route("process.docs.extra-requests.update", { proposalId, requestId: id }), { title: editTitle }, {
            ...done("Título alterado."),
            onSuccess: (page) => {
                setEditing(null);
                done("Título alterado.").onSuccess(page);
            },
        });
    };

    const remove = (id) => {
        if (busy) return;
        setBusy(`remove-${id}`);
        router.delete(route("process.docs.extra-requests.destroy", { proposalId, requestId: id }), done("Pedido removido."));
    };

    if (!items.length && !canManage) {
        return null;
    }

    return (
        <div className="rounded-2xl border border-neutral-200 bg-white p-5">
            <h2 className="text-xl font-bold text-neutral-900">Outros documentos (pedidos opcionais)</h2>
            <p className="mt-1 text-sm text-neutral-600">
                Documentos que não estão na lista do tipo de financiamento (ex.: CV, relatório de contas). O cliente vê-os na página dele como opcionais: não bloqueiam a submissão nem geram lembretes.
            </p>

            {items.length > 0 && (
                <ul className="mt-4 divide-y divide-neutral-100 rounded-2xl border border-neutral-100">
                    {items.map((item) => (
                        <li key={item.id} className="flex flex-wrap items-center gap-3 px-3 py-2.5 sm:px-4">
                            {editing === item.id ? (
                                <input
                                    type="text"
                                    value={editTitle}
                                    maxLength={titleMax}
                                    onChange={(e) => setEditTitle(e.target.value)}
                                    className="min-w-0 flex-1 rounded-lg border border-neutral-300 px-3 py-1.5 text-sm"
                                    aria-label="Novo título do pedido"
                                />
                            ) : (
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-sm font-semibold text-neutral-900" title={item.title}>{item.title}</p>
                                    <p className="text-xs text-neutral-600">
                                        {item.files_count > 0
                                            ? `${item.files_count} ${item.files_count === 1 ? "ficheiro carregado" : "ficheiros carregados"}`
                                            : "Sem ficheiros"}
                                        {item.created_by_name ? ` · pedido por ${item.created_by_name}` : ""}
                                        {item.created_at_formatted ? ` em ${item.created_at_formatted}` : ""}
                                    </p>
                                </div>
                            )}
                            {canManage && (editing === item.id ? (
                                <>
                                    <Button size="sm" variant="dark" disabled={!!busy || !editTitle.trim()} onClick={() => rename(item.id)}>Guardar</Button>
                                    <Button size="sm" variant="secondary" disabled={!!busy} onClick={() => setEditing(null)}>Cancelar</Button>
                                </>
                            ) : (
                                <>
                                    <Button size="sm" variant="secondary" disabled={!!busy} onClick={() => { setEditing(item.id); setEditTitle(item.title); }}>Mudar título</Button>
                                    {item.files_count === 0 && (
                                        <Button size="sm" variant="secondary" disabled={!!busy} onClick={() => remove(item.id)}>Remover</Button>
                                    )}
                                </>
                            ))}
                        </li>
                    ))}
                </ul>
            )}

            {canManage && room > 0 && (
                <div className="mt-4 space-y-2">
                    {drafts.map((value, i) => (
                        <input
                            key={i}
                            type="text"
                            value={value}
                            maxLength={titleMax}
                            placeholder="Título do documento (ex.: CV, Relatório de contas)"
                            onChange={(e) => setDrafts(drafts.map((d, j) => (j === i ? e.target.value : d)))}
                            className="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm"
                            aria-label={`Título do pedido ${i + 1}`}
                        />
                    ))}
                    <div className="flex flex-wrap items-center gap-3">
                        {drafts.length < room && (
                            <button type="button" className="text-sm font-semibold text-accent-ink hover:underline" onClick={() => setDrafts([...drafts, ""])}>
                                + Outro título
                            </button>
                        )}
                        {requests.can_notify ? (
                            <label className="flex items-center gap-2 text-sm text-neutral-700">
                                <input type="checkbox" checked={notify} onChange={(e) => setNotify(e.target.checked)} />
                                Avisar o cliente por email (um email com todos os títulos)
                            </label>
                        ) : (
                            <span className="text-sm text-neutral-600">O cliente vê-os quando receber o pedido de documentos.</span>
                        )}
                        <Button size="sm" variant="dark" disabled={!!busy || !toSend.length} onClick={save}>
                            {busy === "create" ? "A guardar…" : (notify && requests.can_notify ? "Guardar e avisar o cliente" : "Guardar")}
                        </Button>
                    </div>
                </div>
            )}

            {!canManage && requests.refusal && (
                <p className="mt-3 text-sm text-neutral-600">{requests.refusal}</p>
            )}
        </div>
    );
}
