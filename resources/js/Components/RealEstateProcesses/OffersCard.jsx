import { useEffect, useState } from "react";
import { router } from "@inertiajs/react";
import { FaChevronDown, FaCopy, FaDownload, FaExclamationTriangle, FaLink, FaPaperPlane, FaPlus, FaTimes } from "react-icons/fa";
import { handleToast, toastFlash } from "@/Components/toast";
import { DialogShell, dialogButtonClass, useAskDialog } from "@/Components/AskDialog";
import NifInput from "@/Components/NifInput";
import { formatAskingPrice, formatEuros, hasPrice, hasReachedStage } from "@/lib/realEstateProcess";

/**
 * «Propostas Recebidas» — LF-100244 (ecrã 53 do XD).
 *
 * Três coisas num cartão, e a ordem é a do trabalho:
 *
 *  1. **O que chegou e ainda não foi registado.** Fica em cima e em destaque,
 *     porque é a única coisa que exige uma decisão imediata. «Recebida» não é
 *     «registada»: enquanto o consultor não carregar em Registar, a proposta
 *     não vai ao proprietário, não pode ser aceite e não move nada.
 *  2. **As propostas do processo**, com a diferença face ao preço pedido.
 *  3. **O proprietário**: o link onde ele escolhe, e o que ele escolheu.
 *
 * Nada aqui promete frescura: as diferenças vêm calculadas do servidor contra
 * o preço de agora, e quando o preço mudou desde que a proposta entrou, a
 * proposta di-lo.
 */
const eur = (v) => formatEuros(v);

const STATUS_STYLE = {
    recebida: "bg-amber-100 text-amber-800",
    registada: "bg-blue-100 text-blue-800",
    aceite: "bg-green-100 text-green-800",
    recusada: "bg-neutral-100 text-neutral-800",
    retirada: "bg-neutral-100 text-neutral-800",
};

const toastErrors = (errors, fallback) => handleToast({ message: Object.values(errors || {})[0] || fallback, type: "error" });

export default function OffersCard({ process, constants = {}, canManage }) {
    const offers = process.offers || {};
    const items = offers.items || [];
    // Same rule as the F2–F4 cards: collapsed until the process reaches the
    // stage this card belongs to — here «Anúncio do Imóvel». Offers already in
    // the process open it anyway, so no work is hidden.
    const reached = hasReachedStage(process.stage, constants.advertisingStage, constants.stages || []) || items.length > 0;
    const [collapsed, setCollapsed] = useState(!reached);
    useEffect(() => { if (reached) setCollapsed(false); }, [reached]);
    // The server refuses every offer write before «Anúncio do Imóvel» (or the
    // F2 gate): hide those buttons and say why, instead of a click that fails.
    const lockedReason = offers.locked_reason;
    const canWrite = canManage && !lockedReason;
    const [showForm, setShowForm] = useState(false);
    const [ask, askDialog] = useAskDialog();
    const [registering, setRegistering] = useState(null);
    const [selected, setSelected] = useState([]);
    // Only offers that can still go to the owner count. An offer rejected or
    // withdrawn after being ticked loses its checkbox, so it must also leave the
    // selection — otherwise the button kept counting it and the send failed.
    const sendable = new Set(items.filter((o) => isSendable(o)).map((o) => o.id));
    const picked = selected.filter((id) => sendable.has(id));
    const [busy, setBusy] = useState(false);

    const post = (routeName, params, payload, okMsg, failMsg, onOk, onErrors) => {
        setBusy(true);
        router.post(route(routeName, params), payload, {
            preserveScroll: true,
            onSuccess: (page) => { toastFlash(page, okMsg); onOk?.(); },
            onError: (e) => { onErrors?.(e); toastErrors(e, failMsg); },
            onFinish: () => setBusy(false),
        });
    };

    const registerOffer = (offer, { notes, nif, nifForeign }, onErrors) => post(
        "real-estate.process.register-offer",
        { id: process.id, offerId: offer.id },
        { consultant_notes: notes || null, buyer_nif: nif || null, buyer_nif_foreign: nifForeign },
        "Proposta registada.",
        "Não foi possível registar a proposta.",
        () => setRegistering(null),
        onErrors,
    );

    const rejectOffer = async (offer) => {
        const reason = await ask({
            title: `Recusar a proposta de ${offer.buyer_name}?`,
            input: { label: "Porquê? (fica no registo)", required: true },
            confirmLabel: "Recusar proposta",
            tone: "danger",
        });
        if (!reason) return;
        post("real-estate.process.reject-offer", { id: process.id, offerId: offer.id }, { reason }, "Proposta recusada.", "Não foi possível recusar a proposta.");
    };

    const withdrawOffer = async (offer) => {
        const reason = await ask({
            title: `Marcar a proposta de ${offer.buyer_name} como retirada pelo comprador?`,
            input: { label: "Motivo" },
            confirmLabel: "Marcar como retirada",
        });
        if (reason === null) return;
        post("real-estate.process.withdraw-offer", { id: process.id, offerId: offer.id }, { reason: reason || null }, "Proposta marcada como retirada.", "Não foi possível marcar a proposta.");
    };

    const acceptOffer = async (offer) => {
        const chosen = offers.choice?.chosen_offer_id;
        // Aceitar uma proposta diferente da que o proprietário escolheu é
        // possível (pode ter sido decidido ao telefone), mas nunca em silêncio.
        const warning = chosen && Number(chosen) !== Number(offer.id)
            ? "ATENÇÃO: o proprietário escolheu outra proposta. Vais aceitar uma diferente."
            : null;
        if (!(await ask({ title: `Aceitar a proposta de ${offer.buyer_name} por ${eur(offer.amount)}?`, warning, confirmLabel: "Aceitar proposta" }))) return;
        post("real-estate.process.accept-offer", { id: process.id, offerId: offer.id }, {}, "Proposta aceite.", "Não foi possível aceitar a proposta.");
    };

    const createLink = () => post("real-estate.process.create-offer-link", { id: process.id }, {}, "Link de propostas criado.", "Não foi possível criar o link.");

    const revokeLink = async () => {
        if (!(await ask({ title: "Revogar o link?", message: "Deixa de aceitar propostas novas. As que já entraram ficam como estão.", confirmLabel: "Revogar link", tone: "danger" }))) return;
        setBusy(true);
        router.delete(route("real-estate.process.revoke-offer-link", { id: process.id, linkId: offers.link.id }), {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Link revogado."),
            onError: (e) => toastErrors(e, "Não foi possível revogar o link."),
            onFinish: () => setBusy(false),
        });
    };

    const sendToOwner = () => {
        if (!picked.length) return;
        post("real-estate.process.send-offer-choice", { id: process.id }, { offer_ids: picked }, "Propostas enviadas ao proprietário.", "Não foi possível enviar as propostas.", () => setSelected([]));
    };

    const acknowledge = () => post("real-estate.process.acknowledge-offer-choice", { id: process.id }, {}, "Escolha registada.", "Não foi possível registar a escolha.");

    const copy = (text) => {
        navigator.clipboard?.writeText(text).then(
            () => handleToast({ message: "Link copiado.", type: "success" }),
            () => handleToast({ message: "Não foi possível copiar. Seleciona o link à mão.", type: "error" }),
        );
    };

    const toggle = (id) => setSelected((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]));

    const pending = items.filter((o) => o.awaits_registration);
    const rest = items.filter((o) => !o.awaits_registration);
    // «CPCV» never moves on its own (LF-100385): after an accepted offer, say
    // that the next stage is the consultant's call, while it is still listed.
    const suggestCpcv = canManage && offers.still_advertised && rest.some((o) => o.status === "aceite");

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            {askDialog}
            {registering && (
                <RegisterOfferDialog
                    offer={registering}
                    busy={busy}
                    onCancel={() => setRegistering(null)}
                    onConfirm={(values, onErrors) => registerOffer(registering, values, onErrors)}
                />
            )}
            <div className="flex items-center justify-between gap-3 mb-4">
                <h3 className="text-primary font-extrabold text-lg sm:text-xl">
                    Propostas para este processo
                    {items.length > 0 && <span className="text-neutral-600 text-sm font-normal"> ({items.length})</span>}
                </h3>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>

            {!collapsed && (
                <div className="space-y-5">
                    {/* 0 = sem preço (regra da F4): cai no aviso de baixo, nunca «0,00 €». */}
                    {formatAskingPrice(offers.asking_price, null) ? (
                        <p className="text-sm text-neutral-700">
                            Preço pedido: <span className="font-bold text-black">{formatAskingPrice(offers.asking_price, null)}</span>. As diferenças abaixo são face a este valor, calculadas agora.
                        </p>
                    ) : (
                        <p className="text-sm text-amber-700 bg-amber-50 rounded-lg px-3 py-2 flex items-start gap-2">
                            <FaExclamationTriangle className="w-3 h-3 mt-1 flex-shrink-0" />
                            O imóvel não tem preço pedido registado, por isso não há diferença que se possa mostrar. Preenche o preço nos Detalhes do Imóvel.
                        </p>
                    )}

                    {lockedReason && (
                        <p className="text-sm text-amber-800 bg-amber-50 border-l-8 border-accent rounded-2xl px-4 py-3 flex items-start gap-2">
                            <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            <span>{lockedReason}</span>
                        </p>
                    )}

                    {/* ------------------------- recebidas, por registar */}
                    {pending.length > 0 && (
                        <div className="rounded-2xl border-l-8 border-accent bg-amber-50 px-4 py-4">
                            <p className="font-extrabold text-black flex items-start gap-2">
                                <FaExclamationTriangle className="w-4 h-4 mt-1 flex-shrink-0 text-accent" />
                                {pending.length === 1 ? "1 proposta recebida por registar" : `${pending.length} propostas recebidas por registar`}
                            </p>
                            <p className="text-sm text-neutral-900 mt-1 ml-6">
                                Chegaram pelo link público. <strong>Enquanto não as registares não contam para nada</strong>: não vão ao proprietário, não podem ser aceites e não movem o processo.
                            </p>
                            <div className="mt-4 space-y-3">
                                {pending.map((offer) => (
                                    <OfferRow key={offer.id} offer={offer} canManage={canManage} busy={busy}
                                        onRegister={canWrite ? () => setRegistering(offer) : undefined} onReject={() => rejectOffer(offer)} />
                                ))}
                            </div>
                        </div>
                    )}

                    {suggestCpcv && (
                        <p className="text-sm text-blue-900 bg-blue-50 rounded-2xl px-4 py-3">
                            <strong>Proposta aceite.</strong> Quando o CPCV avançar, muda a etapa para «CPCV» em «Em que etapa se encontra o processo?» — o imóvel sai do site{offers.link ? " e o link de propostas fecha" : ""}.
                        </p>
                    )}

                    {/* ------------------------------------ as propostas */}
                    <div className="space-y-3">
                        {rest.length === 0 && pending.length === 0 && <p className="text-neutral-600 text-sm">Ainda não há propostas neste processo.</p>}
                        {rest.map((offer) => (
                            <OfferRow
                                key={offer.id}
                                offer={offer}
                                canManage={canManage}
                                busy={busy}
                                selectable={canWrite && isSendable(offer)}
                                checked={selected.includes(offer.id)}
                                onToggle={() => toggle(offer.id)}
                                onAccept={canWrite ? () => acceptOffer(offer) : undefined}
                                onReject={() => rejectOffer(offer)}
                                onWithdraw={() => withdrawOffer(offer)}
                            />
                        ))}
                    </div>

                    {canManage && (
                        <div className="flex flex-col sm:flex-row sm:flex-wrap gap-3">
                            {canWrite && (
                                <>
                                    <button type="button" onClick={() => setShowForm((v) => !v)} className="w-full sm:w-auto inline-flex items-center justify-center gap-2 bg-accent text-accent-foreground px-5 py-2.5 rounded-full text-sm font-bold hover:bg-accent-hover">
                                        {showForm ? <FaTimes className="w-3 h-3" /> : <FaPlus className="w-3 h-3" />}
                                        {showForm ? "Cancelar" : "Registar proposta à mão"}
                                    </button>
                                    <button type="button" onClick={sendToOwner} disabled={busy || !picked.length} title={!picked.length ? "Seleciona as propostas registadas que queres enviar" : undefined}
                                        className="w-full sm:w-auto inline-flex items-center justify-center gap-2 bg-primary text-white px-5 py-2.5 rounded-full text-sm font-bold hover:opacity-90 disabled:opacity-40">
                                        <FaPaperPlane className="w-3 h-3" />
                                        Enviar a proprietário{picked.length ? ` (${picked.length})` : ""}
                                    </button>
                                </>
                            )}
                            <a href={offers.register_url} className="w-full sm:w-auto inline-flex items-center justify-center gap-2 bg-neutral-50 text-primary px-5 py-2.5 rounded-full text-sm font-bold hover:bg-neutral-100">
                                <FaDownload className="w-3 h-3" />
                                Descarregar registo
                            </a>
                        </div>
                    )}

                    {showForm && canWrite && <ManualOfferForm processId={process.id} onDone={() => setShowForm(false)} />}

                    {/* ------------------------------ link público (compradores) */}
                    <div className="rounded-2xl bg-neutral-50 px-4 py-4">
                        <p className="font-extrabold text-primary text-sm sm:text-base flex items-center gap-2"><FaLink className="w-3 h-3" />Link público para compradores</p>
                        {offers.link ? (
                            <>
                                <p className="text-sm text-neutral-800 mt-1">
                                    {offers.link.collecting
                                        ? "Aberto — qualquer pessoa com este link pode enviar uma proposta."
                                        : "O link existe mas NÃO está a recolher propostas: a página só abre enquanto o imóvel estiver anunciado no site."}
                                </p>
                                <div className="mt-3 flex flex-col sm:flex-row gap-2 sm:items-center">
                                    <code className="flex-1 min-w-0 break-all bg-white rounded-lg px-3 py-2 text-xs text-neutral-700">{offers.link.url}</code>
                                    <div className="flex gap-2">
                                        <button type="button" onClick={() => copy(offers.link.url)} className="inline-flex items-center gap-2 bg-neutral-100 text-primary px-4 py-2 rounded-full text-xs font-bold hover:bg-neutral-200"><FaCopy className="w-3 h-3" />Copiar</button>
                                        {canManage && <button type="button" onClick={revokeLink} disabled={busy} className="inline-flex items-center gap-2 bg-black text-white px-4 py-2 rounded-full text-xs font-bold disabled:opacity-40">Revogar</button>}
                                    </div>
                                </div>
                            </>
                        ) : (
                            <>
                                <p className="text-sm text-neutral-800 mt-1">Ainda não há link. É por aqui que os compradores enviam propostas — a via principal.</p>
                                {canWrite && <button type="button" onClick={createLink} disabled={busy} className="mt-3 w-full sm:w-auto bg-accent text-accent-foreground px-5 py-2.5 rounded-full text-sm font-bold hover:bg-accent-hover disabled:opacity-40">Criar link de propostas</button>}
                            </>
                        )}
                    </div>

                    {/* --------------------------------- escolha do proprietário */}
                    {offers.choice && (
                        <div className={`rounded-2xl px-4 py-4 border-l-8 ${offers.choice.awaits_acknowledgement ? "bg-green-50 border-green-500" : "bg-neutral-50 border-neutral-200"}`}>
                            <p className="font-extrabold text-black">Escolha do proprietário</p>
                            {!offers.choice.email_sent && (
                                <p className="text-sm text-red-700 mt-1">O pedido foi criado mas <strong>o email não saiu</strong>. Confirma o email do proprietário e envia de novo.</p>
                            )}
                            <p className="text-sm text-neutral-900 mt-1">
                                {offers.choice.chosen_at_formatted
                                    ? <>{offers.choice.offers_count === 1 ? "Escolheu a proposta enviada" : `Escolheu uma das ${offers.choice.offers_count} propostas enviadas`}, em <strong>{offers.choice.chosen_at_formatted}</strong>.</>
                                    : <>{offers.choice.offers_count === 1 ? "Enviada 1 proposta" : `Enviadas ${offers.choice.offers_count} propostas`} {offers.choice.sent_at_formatted ? <>em <strong>{offers.choice.sent_at_formatted}</strong></> : null}. Ainda não escolheu.</>}
                            </p>
                            {offers.choice.not_sent_count > 0 && (
                                <p className="text-sm text-amber-800 mt-2 flex items-start gap-2">
                                    <FaExclamationTriangle className="w-3 h-3 mt-1 flex-shrink-0" />
                                    <span>
                                        {offers.choice.not_sent_count === 1
                                            ? "Há 1 proposta registada que não foi nesta lista."
                                            : `Há ${offers.choice.not_sent_count} propostas registadas que não foram nesta lista.`}{" "}
                                        O proprietário está a escolher entre as que lhe enviaste. Envia de novo para atualizar a lista do proprietário.
                                    </span>
                                </p>
                            )}
                            <div className="mt-3 flex flex-col sm:flex-row gap-2 sm:items-center">
                                <code className="flex-1 min-w-0 break-all bg-white rounded-lg px-3 py-2 text-xs text-neutral-700">{offers.choice.url}</code>
                                <button type="button" onClick={() => copy(offers.choice.url)} className="inline-flex items-center justify-center gap-2 bg-neutral-100 text-primary px-4 py-2 rounded-full text-xs font-bold hover:bg-neutral-200"><FaCopy className="w-3 h-3" />Copiar</button>
                            </div>
                            {canManage && offers.choice.awaits_acknowledgement && (
                                <button type="button" onClick={acknowledge} disabled={busy} className="mt-3 w-full sm:w-auto bg-accent text-accent-foreground px-5 py-2.5 rounded-full text-sm font-bold hover:bg-accent-hover disabled:opacity-40">
                                    Tomei conhecimento da escolha
                                </button>
                            )}
                            {offers.choice.acknowledged_at_formatted && (
                                <p className="text-xs text-neutral-600 mt-2">Escolha registada em {offers.choice.acknowledged_at_formatted}.</p>
                            )}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}

/** Registered and still in play: what may go to the owner (mirrors RealEstateOffer::isLive). */
const isSendable = (offer) => offer.status === "registada" || offer.status === "aceite";

function OfferRow({ offer, canManage, busy, selectable, checked, onToggle, onRegister, onReject, onWithdraw, onAccept }) {
    const chosenLive = offer.chosen_by_owner && isSendable(offer);

    return (
        <div className={`rounded-2xl border p-4 ${chosenLive ? "border-green-500 bg-green-50" : "border-neutral-100 bg-white"}`}>
            <div className="flex flex-col sm:flex-row sm:items-start gap-3">
                {selectable && canManage && (
                    <input type="checkbox" checked={!!checked} onChange={onToggle} className="mt-1 w-5 h-5 rounded-lg text-accent focus:ring-accent flex-shrink-0" aria-label={`Selecionar a proposta de ${offer.buyer_name}`} />
                )}
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="text-lg sm:text-xl font-black text-black">{offer.amount_formatted}</span>
                        <span className={`text-xs font-bold uppercase tracking-wide px-2 py-0.5 rounded-full ${STATUS_STYLE[offer.status] || "bg-neutral-50 text-neutral-700"}`}>{offer.status_label}</span>
                        {chosenLive && <span className="text-xs font-bold uppercase tracking-wide px-2 py-0.5 rounded-full bg-green-600 text-white">Escolhida pelo proprietário</span>}
                        {/* Chosen, then rejected or withdrawn: say it, without the green that reads as "this is the deal". */}
                        {offer.chosen_by_owner && !chosenLive && <span className="text-xs font-bold uppercase tracking-wide px-2 py-0.5 rounded-full bg-neutral-100 text-neutral-800">Escolhida pelo proprietário — já não em vigor</span>}
                        {offer.sent_to_owner && !offer.chosen_by_owner && <span className="text-xs font-bold uppercase tracking-wide px-2 py-0.5 rounded-full bg-blue-100 text-blue-800">Enviada</span>}
                    </div>

                    {offer.difference_formatted && (
                        <p className={`text-sm font-bold mt-0.5 ${offer.difference.amount < 0 ? "text-red-600" : "text-green-700"}`}>
                            {offer.difference_formatted} face ao preço pedido
                        </p>
                    )}

                    {/* O snapshot contra o presente — nunca se afirma uma
                        diferença sobre um preço que já mudou sem o dizer. */}
                    {offer.asking_price_change && hasPrice(offer.asking_price_change.before) && hasPrice(offer.asking_price_change.after) && (
                        <p className="text-xs text-amber-800 mt-1 flex items-start gap-1.5">
                            <FaExclamationTriangle className="w-3 h-3 mt-0.5 flex-shrink-0" />
                            <span>O preço pedido era {eur(offer.asking_price_change.before)} quando esta proposta chegou e está agora em {eur(offer.asking_price_change.after)}.</span>
                        </p>
                    )}

                    <p className="text-sm text-neutral-900 mt-2 break-words">{offer.buyer_name}</p>
                    <p className="text-xs text-neutral-600">
                        {[offer.buyer_email, offer.buyer_phone].filter(Boolean).join(" · ") || "sem contacto"}
                        {offer.buyer_nif ? ` · NIF ${offer.buyer_nif}` : ""}
                    </p>
                    <p className="text-xs text-neutral-600 mt-1">
                        {/* A manual entry is received and registered in the same act: say it once. */}
                        {offer.source === "consultor"
                            ? `Registada à mão${offer.registered_by ? ` por ${offer.registered_by}` : ""}${offer.received_at_formatted ? ` · ${offer.received_at_formatted}` : ""}`
                            : <>
                                {offer.source_label}{offer.received_at_formatted ? ` · ${offer.received_at_formatted}` : ""}
                                {offer.registered_at_formatted ? ` · registada em ${offer.registered_at_formatted}${offer.registered_by ? ` por ${offer.registered_by}` : ""}` : ""}
                            </>}
                    </p>
                    <p className="text-xs text-neutral-700 mt-1">
                        Crédito connosco: <span className="font-bold">{offer.wants_our_credit === null || offer.wants_our_credit === undefined ? "não indicado" : offer.wants_our_credit ? "sim" : "não"}</span>
                    </p>
                    {offer.message && <p className="mt-2 whitespace-pre-wrap break-words bg-neutral-50 rounded-lg px-3 py-2 text-xs text-neutral-800">{offer.message}</p>}
                    {offer.consultant_notes && <p className="mt-2 whitespace-pre-wrap break-words bg-blue-50 rounded-lg px-3 py-2 text-xs text-blue-900"><span className="font-bold">Notas internas: </span>{offer.consultant_notes}</p>}
                    {offer.rejection_reason && <p className="mt-2 text-xs text-neutral-700"><span className="font-bold">Recusada: </span>{offer.rejection_reason}</p>}
                    {offer.withdrawal_reason && <p className="mt-2 text-xs text-neutral-700"><span className="font-bold">Retirada: </span>{offer.withdrawal_reason}</p>}
                </div>
            </div>

            {canManage && (
                <div className="mt-3 flex flex-wrap gap-2">
                    {onRegister && offer.awaits_registration && (
                        <button type="button" onClick={onRegister} disabled={busy} className="bg-accent text-white px-4 py-2 rounded-full text-xs font-bold hover:bg-accent-hover disabled:opacity-40">Registar</button>
                    )}
                    {onAccept && offer.status === "registada" && (
                        <button type="button" onClick={onAccept} disabled={busy} className="bg-green-600 text-white px-4 py-2 rounded-full text-xs font-bold hover:bg-green-700 disabled:opacity-40">Aceitar</button>
                    )}
                    {onWithdraw && (offer.status === "registada" || offer.status === "aceite" || offer.status === "recebida") && (
                        <button type="button" onClick={onWithdraw} disabled={busy} className="bg-neutral-100 text-primary px-4 py-2 rounded-full text-xs font-bold hover:bg-neutral-200 disabled:opacity-40">Marcar retirada</button>
                    )}
                    {onReject && offer.status !== "recusada" && offer.status !== "retirada" && (
                        <button type="button" onClick={onReject} disabled={busy} className="bg-black text-white px-4 py-2 rounded-full text-xs font-bold disabled:opacity-40">Recusar</button>
                    )}
                </div>
            )}
        </div>
    );
}

// Same rule as the rest of the app (NifInput, SimulateController::validateNIF):
// 9 digits, or 5–20 letters/digits when marked as foreign. Empty is allowed.
export const nifError = (nif, foreign) => {
    if (!nif) return null;
    if (foreign) return /^[A-Za-z0-9]{5,20}$/.test(nif) ? null : "O NIF estrangeiro deve ter entre 5 e 20 letras ou números.";
    return /^\d{9}$/.test(nif) ? null : "O NIF deve ter exatamente 9 dígitos.";
};

// A NIF stored before this rule (the offer update route still takes free
// text, e.g. «123 456 789») opens already in the shape the rule accepts.
// Only a value with letters opens as foreign: digits that are not 9 (a
// mistyped Portuguese NIF) open as Portuguese, so the 9-digit error shows
// instead of the foreign rule letting them through to the CPCV.
export const initialNif = (stored) => {
    const compact = (stored || "").replace(/[^A-Za-z0-9]/g, "");
    return /[A-Za-z]/.test(compact)
        ? { nif: compact.toUpperCase().slice(0, 20), foreign: true }
        : { nif: compact, foreign: false };
};

/**
 * LF-100384 — registering an offer received by link asks for the internal
 * notes and, when the buyer did not give it, the buyer's NIF: the CPCV reads
 * it from the offer (LF-100386), so it no longer comes out «[a preencher]».
 */
function RegisterOfferDialog({ offer, busy, onCancel, onConfirm }) {
    const [notes, setNotes] = useState(offer.consultant_notes || "");
    const [nif, setNif] = useState(() => initialNif(offer.buyer_nif).nif);
    const [nifForeign, setNifForeign] = useState(() => initialNif(offer.buyer_nif).foreign);
    const [serverError, setServerError] = useState(null);
    const [tried, setTried] = useState(false);
    const localError = nifError(nif, nifForeign);
    const error = serverError || (tried ? localError : null);

    const submit = () => {
        setTried(true);
        if (localError || busy) return;
        onConfirm({ notes: notes.trim(), nif, nifForeign }, (errors) => setServerError(errors?.buyer_nif || null));
    };

    return (
        <DialogShell
            title={`Registar a proposta de ${offer.buyer_name} (${eur(offer.amount)})?`}
            onCancel={() => !busy && onCancel()}
            footer={(
                <>
                    <button type="button" onClick={onCancel} disabled={busy} className={dialogButtonClass.cancel}>Cancelar</button>
                    <button type="button" onClick={submit} disabled={busy} className={dialogButtonClass.default}>{busy ? "A registar…" : "Registar proposta"}</button>
                </>
            )}
        >
            <div className="space-y-4">
                <NifInput
                    title={<>NIF do comprador <span className="font-normal text-neutral-600">(opcional)</span></>}
                    titleColor="text-neutral-900"
                    noUppercase
                    optional
                    value={nif}
                    isForeign={nifForeign}
                    onChange={(e) => { setNif(e.target.value); setServerError(null); }}
                    onForeignChange={(foreign) => { setNifForeign(foreign); setNif(""); setServerError(null); }}
                    errorMessage={error}
                    errorPositionBottom
                    hint="Vai para o CPCV. Se não o souberes agora, podes completá-lo depois no cartão do CPCV."
                    disabled={busy}
                />
                <div>
                    <label htmlFor="register-offer-notes" className="block font-bold text-neutral-900 mb-1">
                        Notas internas <span className="font-normal text-neutral-600">(opcional)</span>
                    </label>
                    <textarea
                        id="register-offer-notes"
                        rows={3}
                        maxLength={2000}
                        value={notes}
                        onChange={(e) => setNotes(e.target.value)}
                        disabled={busy}
                        className="w-full rounded-2xl border-none bg-primary-light px-4 py-3 text-black focus:ring-2 focus:ring-accent"
                    />
                </div>
            </div>
        </DialogShell>
    );
}

/** A outra via da Q5: o consultor regista a proposta que lhe chegou por fora. */
function ManualOfferForm({ processId, onDone }) {
    const [form, setForm] = useState({ buyer_name: "", buyer_email: "", buyer_phone: "", buyer_nif: "", amount: "", wants_our_credit: "", message: "", consultant_notes: "" });
    const [saving, setSaving] = useState(false);
    const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }));

    const save = () => {
        setSaving(true);
        router.post(route("real-estate.process.store-offer", { id: processId }), {
            ...form,
            wants_our_credit: form.wants_our_credit === "" ? null : form.wants_our_credit === "1",
        }, {
            preserveScroll: true,
            onSuccess: (page) => { toastFlash(page, "Proposta registada."); onDone(); },
            onError: (e) => toastErrors(e, "Não foi possível registar a proposta."),
            onFinish: () => setSaving(false),
        });
    };

    return (
        <div className="rounded-2xl bg-neutral-50 p-4 space-y-3">
            <p className="text-sm text-neutral-700">Uma proposta registada à mão nasce já <strong>registada</strong>: quem a escreveu foste tu.</p>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <Field label="Nome do comprador"><input type="text" value={form.buyer_name} onChange={set("buyer_name")} className="w-full rounded-2xl border-0 bg-white px-4 py-2.5 text-sm focus:ring-2 focus:ring-accent" /></Field>
                <Field label="Valor (€)"><input type="number" min="1" step="0.01" inputMode="decimal" value={form.amount} onChange={set("amount")} className="w-full rounded-2xl border-0 bg-white px-4 py-2.5 text-sm focus:ring-2 focus:ring-accent" /></Field>
                <Field label="Email"><input type="email" value={form.buyer_email} onChange={set("buyer_email")} className="w-full rounded-2xl border-0 bg-white px-4 py-2.5 text-sm focus:ring-2 focus:ring-accent" /></Field>
                <Field label="Telefone"><input type="tel" value={form.buyer_phone} onChange={set("buyer_phone")} className="w-full rounded-2xl border-0 bg-white px-4 py-2.5 text-sm focus:ring-2 focus:ring-accent" /></Field>
                <Field label="NIF"><input type="text" value={form.buyer_nif} onChange={set("buyer_nif")} className="w-full rounded-2xl border-0 bg-white px-4 py-2.5 text-sm focus:ring-2 focus:ring-accent" /></Field>
                <Field label="Quer crédito connosco?">
                    <select value={form.wants_our_credit} onChange={set("wants_our_credit")} className="w-full rounded-2xl border-0 bg-white px-4 py-2.5 text-sm focus:ring-2 focus:ring-accent">
                        <option value="">Não indicado</option>
                        <option value="1">Sim</option>
                        <option value="0">Não</option>
                    </select>
                </Field>
                <Field label="Mensagem do comprador" className="sm:col-span-2"><textarea rows={2} value={form.message} onChange={set("message")} className="w-full resize-none rounded-2xl border-0 bg-white px-4 py-2.5 text-sm focus:ring-2 focus:ring-accent" /></Field>
                <Field label="Notas internas" className="sm:col-span-2"><textarea rows={2} value={form.consultant_notes} onChange={set("consultant_notes")} className="w-full resize-none rounded-2xl border-0 bg-white px-4 py-2.5 text-sm focus:ring-2 focus:ring-accent" /></Field>
            </div>
            <div className="flex flex-col sm:flex-row gap-2">
                <button type="button" onClick={save} disabled={saving || !form.buyer_name.trim() || !form.amount} className="w-full sm:w-auto bg-accent text-accent-foreground px-6 py-2.5 rounded-full text-sm font-bold hover:bg-accent-hover disabled:opacity-40">{saving ? "A guardar…" : "Guardar proposta"}</button>
                <button type="button" onClick={onDone} className="w-full sm:w-auto bg-black text-white px-6 py-2.5 rounded-full text-sm font-bold">Cancelar</button>
            </div>
        </div>
    );
}

function Field({ label, children, className = "" }) {
    return (
        <div className={className}>
            <label className="mb-1 block text-xs font-bold text-neutral-800">{label}</label>
            {children}
        </div>
    );
}
