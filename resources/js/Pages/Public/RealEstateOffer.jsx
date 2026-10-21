import { useEffect, useState } from "react";
import { useForm } from "@inertiajs/react";
import SeoHead from "@/Components/SeoHead";
import { formatAskingPrice } from "@/lib/realEstateProcess";

/**
 * Página pública onde o COMPRADOR envia uma proposta de compra — LF-100244.
 *
 * Irmã de Public/RealEstateListingContract.jsx: a mesma moldura, o mesmo tom.
 * A diferença é a audiência — este link circula com o anúncio e qualquer
 * pessoa o pode abrir. Por isso aqui não há nome de proprietário, nem número
 * de processo, nem nada que não esteja já público no site.
 */
export default function RealEstateOffer({ state, justSent, token, property }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        buyer_name: "",
        buyer_email: "",
        buyer_phone: "",
        amount: "",
        wants_our_credit: "",
        message: "",
    });

    const submit = (e) => {
        e.preventDefault();
        post(route("public.real-estate-offer.store", { token }), {
            // Keep the position only when there are errors to fix next to the
            // fields; on success the page goes back to the top, where the
            // confirmation is — it used to stay by the button, over an empty form.
            preserveScroll: "errors",
            onSuccess: () => reset(),
        });
    };

    // After a send the confirmation replaces the form, so an empty form never
    // reads as "nothing happened"; «Fazer outra proposta» brings it back.
    const [another, setAnother] = useState(false);
    useEffect(() => { if (justSent) setAnother(false); }, [justSent]);
    const confirmed = justSent && !another;

    // null quando a casa não tem preço (0 = «Sob consulta» no site): a linha
    // «Preço pedido» desaparece, como a área e os quartos a 0.
    const askingLabel = property ? formatAskingPrice(property.asking_price, null) : null;

    const specs = property
        ? [
              property.property_type ? { label: "Tipologia", value: property.property_type } : null,
              property.area ? { label: "Área", value: `${property.area} m²` } : null,
              property.bedrooms ? { label: "Quartos", value: property.bedrooms } : null,
              property.bathrooms ? { label: "Casas de banho", value: property.bathrooms } : null,
          ].filter(Boolean)
        : [];

    return (
        <div className="relative flex min-h-screen w-full items-center justify-center overflow-hidden bg-neutral-100 px-4 py-10 font-sans">
            <SeoHead title="Proposta de compra — Imobiliário" />
            <img src="/img/rgpd-flame.webp" alt="" aria-hidden="true" className="pointer-events-none absolute bottom-0 right-[2%] z-0 w-[42%] max-w-[560px] translate-y-[16%] select-none" />

            <div className="relative z-10 mx-auto w-full max-w-3xl rounded-2xl bg-white px-5 py-10 text-left shadow-[0_12px_40px_rgba(0,0,0,0.08)] sm:px-16 sm:py-16">
                {confirmed && (
                    <div className="rounded-2xl border-l-8 border-accent bg-amber-50 px-5 py-4">
                        <p className="font-black text-black">Recebemos a tua proposta</p>
                        <p className="mt-1 text-sm leading-relaxed text-neutral-700">
                            O consultor responsável vai analisá-la e entrar em contacto contigo. A proposta ainda não está fechada: só o consultor a confirma, e o proprietário decide depois.
                        </p>
                        {state === "open" && (
                            <button type="button" onClick={() => setAnother(true)} className="mt-4 w-full rounded-full bg-black px-6 py-2.5 text-sm font-bold text-white hover:bg-neutral-800 sm:w-auto">
                                Fazer outra proposta
                            </button>
                        )}
                    </div>
                )}

                {state === "closed" && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">Este imóvel já não recebe propostas</h1>
                        <p className="mt-5 leading-relaxed text-neutral-700">
                            Ou o imóvel saiu do mercado, ou o link deixou de estar ativo. Fala com o teu consultor do Grupo L&amp;F, ou vê os imóveis disponíveis no nosso site.
                        </p>
                    </>
                )}

                {state === "open" && !confirmed && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">Faz a tua proposta</h1>
                        <p className="mt-5 leading-relaxed text-neutral-700">
                            Estás a fazer uma proposta de compra{property?.label ? <> para <span className="font-bold text-black">{property.label}{property.city ? `, ${property.city}` : ""}</span></> : ""}. Preenche os teus dados e o valor que queres propor — o consultor responsável analisa-a e entra em contacto contigo.
                        </p>

                        {property && (
                            <div className="mt-8 overflow-hidden rounded-2xl">
                                {askingLabel && (
                                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-white bg-neutral-100 px-5 py-3">
                                        <span className="text-sm font-bold text-black">Preço pedido</span>
                                        <span className="text-sm font-bold text-neutral-700">{askingLabel}</span>
                                    </div>
                                )}
                                {specs.map(({ label, value }) => (
                                    <div key={label} className="flex flex-wrap items-center justify-between gap-2 border-b border-white bg-neutral-100 px-5 py-3 last:border-0">
                                        <span className="text-sm font-bold text-black">{label}</span>
                                        <span className="text-sm text-neutral-600">{value}</span>
                                    </div>
                                ))}
                            </div>
                        )}

                        <form onSubmit={submit} noValidate className="mt-8">
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <Field label="O teu nome" error={errors.buyer_name} className="sm:col-span-2">
                                    <input type="text" value={data.buyer_name} onChange={(e) => setData("buyer_name", e.target.value)} className="w-full rounded-2xl border-0 bg-neutral-100 px-4 py-3 text-sm text-neutral-800 focus:ring-2 focus:ring-accent" />
                                </Field>
                                <Field label="Email" error={errors.buyer_email}>
                                    <input type="email" value={data.buyer_email} onChange={(e) => setData("buyer_email", e.target.value)} className="w-full rounded-2xl border-0 bg-neutral-100 px-4 py-3 text-sm text-neutral-800 focus:ring-2 focus:ring-accent" />
                                </Field>
                                <Field label="Telefone" error={errors.buyer_phone}>
                                    <input type="tel" value={data.buyer_phone} onChange={(e) => setData("buyer_phone", e.target.value)} className="w-full rounded-2xl border-0 bg-neutral-100 px-4 py-3 text-sm text-neutral-800 focus:ring-2 focus:ring-accent" />
                                </Field>
                                <p className="-mt-2 text-xs text-neutral-500 sm:col-span-2">Basta um dos dois contactos, mas com os dois é mais fácil falarmos contigo.</p>

                                <Field label="Valor da tua proposta (€)" error={errors.amount}>
                                    <input type="number" min="1" step="0.01" inputMode="decimal" value={data.amount} onChange={(e) => setData("amount", e.target.value)} className="w-full rounded-2xl border-0 bg-neutral-100 px-4 py-3 text-sm text-neutral-800 focus:ring-2 focus:ring-accent" />
                                </Field>
                                <Field label="Queres tratar do crédito connosco?" error={errors.wants_our_credit}>
                                    <select value={data.wants_our_credit} onChange={(e) => setData("wants_our_credit", e.target.value)} className="w-full rounded-2xl border-0 bg-neutral-100 px-4 py-3 text-sm text-neutral-800 focus:ring-2 focus:ring-accent">
                                        <option value="">Escolhe…</option>
                                        <option value="1">Sim, quero saber mais</option>
                                        <option value="0">Não, já tenho o crédito tratado</option>
                                    </select>
                                </Field>

                                <Field label="Queres dizer-nos mais alguma coisa? (opcional)" error={errors.message} className="sm:col-span-2">
                                    <textarea rows={4} value={data.message} onChange={(e) => setData("message", e.target.value)} className="w-full resize-none rounded-2xl border-0 bg-neutral-100 px-4 py-3 text-sm text-neutral-800 focus:ring-2 focus:ring-accent" placeholder="Condições, prazos, o que for importante para ti." />
                                </Field>
                            </div>

                            <p className="mt-6 text-xs leading-relaxed text-neutral-500">
                                Ao enviares, os teus dados são tratados pelo Grupo L&amp;F para dar seguimento a esta proposta. Consulta a{" "}
                                <a href={route("privacy-policy")} target="_blank" rel="noopener noreferrer" className="font-bold text-accent-ink">Política de Privacidade</a>.
                            </p>

                            <div className="mt-6 flex flex-wrap gap-3">
                                <button type="submit" disabled={processing} className="w-full rounded-full bg-accent px-8 py-3 text-sm font-bold text-black hover:bg-accent-hover disabled:opacity-50 sm:w-auto">
                                    {processing ? "A enviar…" : "Enviar proposta"}
                                </button>
                            </div>
                        </form>
                    </>
                )}
            </div>
        </div>
    );
}

function Field({ label, error, children, className = "" }) {
    return (
        <div className={className}>
            <label className="mb-1.5 block text-sm font-bold text-black">{label}</label>
            {children}
            {error && <p className="mt-1.5 text-xs text-red-600">{error}</p>}
        </div>
    );
}
