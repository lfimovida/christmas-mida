import { useForm } from "@inertiajs/react";
import { useState } from "react";
import SeoHead from "@/Components/SeoHead";
import { formatAskingPrice, formatEuros, hasPrice } from "@/lib/realEstateProcess";

/**
 * A página onde o PROPRIETÁRIO escolhe entre as propostas — LF-100244.
 *
 * O ecrã que a Margarida disse estar «por desenhar» (09/09). A moldura é a das
 * outras páginas públicas do módulo, de propósito: quem recebeu o link do RGPD
 * e o do contrato reconhece esta.
 *
 * O que o distingue: **o que está aqui é o que foi enviado**, e o que mudou
 * desde então está dito em vez de escondido. Uma proposta retirada aparece
 * marcada e não se escolhe; propostas novas que ainda não lhe foram enviadas
 * são contadas, não mostradas.
 */
const eur = (v) => formatEuros(v);
const dt = (iso) => { try { return iso ? new Date(iso).toLocaleString("pt-PT") : ""; } catch { return iso; } };

export default function RealEstateOfferChoice({
    state, token, ownerName, propertyLabel, propertyCity, sentAt,
    askingPrice, askingPriceNow, offers = [], chosenOfferId, chosenAt, newOffersSinceSent = 0, registerUrl,
}) {
    const { data, setData, post, processing, errors } = useForm({ offer_id: "" });
    const [confirming, setConfirming] = useState(null);

    const submit = (e) => {
        e.preventDefault();
        if (!data.offer_id) return;
        post(route("public.real-estate-offer-choice.choose", { token }), { preserveScroll: true });
    };

    const difference = (amount) => {
        if (!hasPrice(askingPrice)) return null;
        const diff = amount - askingPrice;
        const pct = (diff / askingPrice) * 100;
        return { diff, pct };
    };

    // O preço pedido mudou desde que a lista saiu? Dizê-lo é mais honesto do
    // que mostrar diferenças contra um número que já não é o de hoje.
    // 0 = sem preço (regra da F4): de «sem preço» para um preço não se diz «era 0,00 €».
    const priceMoved = hasPrice(askingPrice) && hasPrice(askingPriceNow)
        && Math.abs(askingPrice - askingPriceNow) > 0.005;
    const askingLabel = formatAskingPrice(askingPrice, null);
    // The owner chose, and that offer has since been rejected or withdrawn:
    // "A tua escolha está registada" in green would contradict the red line below it.
    const chosenGone = state === "chosen" && offers.some((o) => o.is_chosen && !o.selectable);

    return (
        <div className="relative flex min-h-screen w-full items-center justify-center overflow-hidden bg-[#E6E6E6] px-4 py-10 font-sans">
            <SeoHead title="Propostas para o teu imóvel — Imobiliário" />
            <img src="/img/rgpd-flame.webp" alt="" aria-hidden="true" className="pointer-events-none absolute bottom-0 right-[2%] z-0 w-[42%] max-w-[560px] translate-y-[16%] select-none" />

            <div className="relative z-10 mx-auto w-full max-w-4xl rounded-[20px] bg-white px-5 py-10 text-left shadow-[0_12px_40px_rgba(0,0,0,0.08)] sm:px-16 sm:py-16">
                {state === "expired" && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">Este link já não está ativo</h1>
                        <p className="mt-5 leading-relaxed text-neutral-700">
                            O teu consultor enviou-te uma lista mais recente. Procura o email mais recente do Grupo L&amp;F, ou fala com o teu consultor.
                        </p>
                    </>
                )}

                {/* Processo fechado (escriturado, recusado, cancelado): o link
                    fecha com ele. Não se diz em que estado ficou — quem abre
                    este link pode não ser quem o recebeu. */}
                {state === "closed" && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">Este processo já está fechado</h1>
                        <p className="mt-5 leading-relaxed text-neutral-700">
                            Já não há propostas para escolher. Se precisares de alguma coisa sobre este imóvel, fala com o teu consultor do Grupo L&amp;F.
                        </p>
                    </>
                )}

                {state !== "expired" && state !== "closed" && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">
                            {chosenGone
                                ? "A proposta que escolheste já não está disponível"
                                : state === "chosen" ? "A tua escolha está registada" : "As propostas para o teu imóvel"}
                        </h1>
                        <h2 className="mt-5 text-lg font-bold text-black sm:text-2xl">Olá{ownerName ? `, ${ownerName}` : ""}!</h2>
                        <p className="mt-4 leading-relaxed text-neutral-700">
                            {chosenGone
                                ? <>Registámos a tua escolha{chosenAt ? ` em ${dt(chosenAt)}` : ""}, mas essa proposta entretanto deixou de estar disponível. O teu consultor vai falar contigo sobre os passos seguintes.</>
                                : state === "chosen"
                                ? <>Registámos a tua escolha{chosenAt ? ` em ${dt(chosenAt)}` : ""}. O teu consultor vai falar contigo sobre os passos seguintes. Se mudaste de ideias, diz-lhe — a escolha só se altera por essa via.</>
                                : <>Estas são as propostas de compra que recebemos{propertyLabel ? <> para <span className="font-bold text-black">{propertyLabel}{propertyCity ? `, ${propertyCity}` : ""}</span></> : ""}{sentAt ? `, tal como te foram enviadas em ${dt(sentAt)}` : ""}. Escolhe a que preferes.</>}
                        </p>

                        {askingLabel && (
                            <p className="mt-4 text-sm text-neutral-600">
                                Preço pedido: <span className="font-bold text-black">{askingLabel}</span>. As diferenças abaixo são face a este valor.
                            </p>
                        )}

                        {priceMoved && (
                            <div className="mt-4 rounded-xl border-l-8 border-[#E2A90C] bg-[#FFF8E1] px-5 py-3 text-sm text-neutral-800">
                                O preço pedido do imóvel mudou desde que esta lista te foi enviada: era {eur(askingPrice)} e está agora em {eur(askingPriceNow)}. As diferenças abaixo continuam a ser calculadas face ao valor em vigor quando as propostas foram feitas.
                            </div>
                        )}

                        {newOffersSinceSent > 0 && (
                            <div className="mt-4 rounded-xl border-l-8 border-neutral-400 bg-[#E6E6E6] px-5 py-3 text-sm text-neutral-800">
                                Entretanto {newOffersSinceSent === 1 ? "chegou mais 1 proposta que ainda não te foi enviada" : `chegaram mais ${newOffersSinceSent} propostas que ainda não te foram enviadas`}. Podes escolher entre as que estão aqui, ou falar com o teu consultor para te enviar a lista atualizada.
                            </div>
                        )}

                        <form onSubmit={submit} noValidate className="mt-8">
                            <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                                {offers.length === 0 && <p className="text-neutral-600">Não há propostas nesta lista.</p>}
                                {offers.map((offer, i) => {
                                    const d = difference(offer.amount);
                                    const selected = String(data.offer_id) === String(offer.id);
                                    const isChosen = offer.is_chosen;
                                    const chosenLive = isChosen && offer.selectable;
                                    const disabled = state === "chosen" || !offer.selectable;

                                    return (
                                        <label
                                            key={offer.id ?? i}
                                            className={`block rounded-2xl border-2 p-5 transition ${
                                                chosenLive ? "border-green-600 bg-green-50"
                                                    : selected ? "border-[#E2A90C] bg-[#FFF8E1]"
                                                    : disabled ? "border-neutral-200 bg-neutral-50 opacity-70"
                                                    : "border-neutral-200 bg-white hover:border-[#E2A90C]"
                                            } ${disabled ? "cursor-not-allowed" : "cursor-pointer"}`}
                                        >
                                            <div className="flex items-start gap-3">
                                                <input
                                                    type="radio"
                                                    name="offer_id"
                                                    className="mt-1 h-5 w-5 flex-shrink-0 text-[#E2A90C] focus:ring-[#E2A90C]"
                                                    checked={selected || isChosen}
                                                    disabled={disabled}
                                                    onChange={() => setData("offer_id", offer.id)}
                                                />
                                                <div className="min-w-0 flex-1">
                                                    <p className="text-xl font-black text-black">{eur(offer.amount)}</p>
                                                    {d && (
                                                        <p className={`mt-0.5 text-sm font-bold ${d.diff < 0 ? "text-red-600" : "text-green-700"}`}>
                                                            {d.diff >= 0 ? "+" : "−"}{eur(Math.abs(d.diff))} ({d.pct >= 0 ? "+" : "−"}{Math.abs(d.pct).toFixed(2).replace(".", ",")}%) face ao preço pedido
                                                        </p>
                                                    )}
                                                    <p className="mt-2 text-sm text-neutral-700 break-words">{offer.buyer_name}</p>
                                                    <p className="mt-0.5 text-xs text-neutral-500">{offer.received_at ? dt(offer.received_at) : "—"}</p>
                                                    <p className="mt-2 text-xs text-neutral-600">
                                                        Crédito connosco: <span className="font-bold">{offer.wants_our_credit === null || offer.wants_our_credit === undefined ? "não indicado" : offer.wants_our_credit ? "sim" : "não"}</span>
                                                    </p>
                                                    {offer.message && <p className="mt-2 whitespace-pre-wrap break-words rounded-lg bg-[#E6E6E6] px-3 py-2 text-xs text-neutral-700">{offer.message}</p>}
                                                    {isChosen && <p className={`mt-3 text-xs font-black uppercase tracking-wide ${chosenLive ? "text-green-700" : "text-neutral-600"}`}>A tua escolha</p>}
                                                    {offer.unavailable_reason && <p className="mt-3 text-xs font-bold text-red-600">{offer.unavailable_reason}</p>}
                                                </div>
                                            </div>
                                        </label>
                                    );
                                })}
                            </div>

                            {errors.offer_id && <p className="mt-4 text-sm text-red-600">{errors.offer_id}</p>}

                            <div className="mt-8 flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                                {state !== "chosen" && (
                                    <button
                                        type="submit"
                                        disabled={processing || !data.offer_id}
                                        onClick={(e) => {
                                            if (!confirming) {
                                                e.preventDefault();
                                                setConfirming(true);
                                            }
                                        }}
                                        className="w-full rounded-full bg-[#E2A90C] px-8 py-3 text-sm font-bold text-black hover:bg-[#c9970b] disabled:opacity-50 sm:w-auto"
                                    >
                                        {processing ? "A registar…" : confirming ? "Confirmar a minha escolha" : "Escolher esta proposta"}
                                    </button>
                                )}
                                <a href={registerUrl} className="w-full rounded-full bg-[#E6E6E6] px-8 py-3 text-center text-sm font-bold text-black hover:bg-[#d9d9d9] sm:w-auto">
                                    Descarregar o registo de propostas
                                </a>
                            </div>
                            {confirming && state !== "chosen" && (
                                <p className="mt-3 text-xs text-neutral-600">A escolha fica registada com a data e a hora. Para a alterar depois, tens de falar com o teu consultor.</p>
                            )}
                        </form>
                    </>
                )}
            </div>
        </div>
    );
}
