import { useForm } from "@inertiajs/react";
import SeoHead from "@/Components/SeoHead";
import FileInput from "@/Components/FileInput";
import { formatPercent } from "@/lib/realEstateProcess";

const TYPE_LABELS = { exclusivo: "Exclusivo", aberto: "Aberto" };

/**
 * Página pública onde o proprietário revê as condições do contrato de
 * angariação e nos envia o exemplar assinado — a irmã de
 * Public/RealEstateRgpdConsent.jsx, com a mesma moldura e o mesmo tom.
 *
 * As condições são SÓ DE LEITURA: quem as regista é o consultor. Aqui elas
 * existem para o proprietário saber o que está a confirmar antes de enviar o
 * ficheiro — não para as negociar.
 */
export default function RealEstateListingContract({ state, token, clientName, propertyLabel, propertyCity, terms, hasDocument = false, uploadedAt, uploadedName, acceptedFormats }) {
    const { data, setData, post, processing, errors, progress, reset } = useForm({ file: null });

    const submit = (e) => {
        e.preventDefault();
        post(route("public.real-estate-listing-contract.upload", { token }), {
            forceFormData: true,
            // The page moves to «recebido» with a fresh replace form: the file just
            // sent must not show there as if it were already picked.
            onSuccess: () => reset("file"),
        });
    };

    const formatDate = (iso) => { try { return iso ? new Date(iso).toLocaleString("pt-PT") : ""; } catch { return iso; } };
    const formatDay = (iso) => { try { return iso ? new Date(iso).toLocaleDateString("pt-PT") : ""; } catch { return iso; } };

    // As condições que o consultor registou. Uma linha por cada uma que exista
    // — não se mostram campos vazios, que só levantariam a pergunta «e isto?».
    const termRows = [
        terms?.type ? { label: "Tipo de contrato", value: TYPE_LABELS[terms.type] || terms.type } : null,
        terms?.commissionPct !== null && terms?.commissionPct !== undefined ? { label: "Comissão", value: formatPercent(terms.commissionPct) } : null,
        terms?.startsAt ? { label: "Início", value: formatDay(terms.startsAt) } : null,
        terms?.endsAt ? { label: "Fim / validade", value: formatDay(terms.endsAt) } : null,
    ].filter(Boolean);

    const accepted = (acceptedFormats || "pdf,jpg,jpeg,png").split(",").map((f) => `.${f.trim()}`).join(",");

    // The agency drafts the contract; the owner only signs it. This is where he
    // gets it — shown only when there is one, so an old request made before
    // prepared contracts existed never offers a link that leads to a 404.
    const downloadBlock = hasDocument ? (
        <div className="mt-8">
            <p className="font-bold text-black">1. Descarrega o contrato</p>
            <p className="mt-1 text-sm text-neutral-600">Lê-o com calma, confirma que as condições são as de cima e assina todas as páginas onde for pedido.</p>
            <a href={route("public.real-estate-listing-contract.document", { token })} target="_blank" rel="noopener noreferrer" className="mt-3 inline-flex items-center gap-2 rounded-full bg-black px-6 py-2.5 text-sm font-bold text-white hover:bg-neutral-800">
                Descarregar o contrato
            </a>
        </div>
    ) : null;

    return (
        <div className="relative flex min-h-screen w-full items-center justify-center overflow-hidden bg-neutral-100 px-4 py-10 font-sans">
            <SeoHead title="Contrato de angariação — Imobiliário" noindex />
            <img src="/img/rgpd-flame.webp" alt="" aria-hidden="true" className="pointer-events-none absolute bottom-0 right-[2%] z-0 w-[42%] max-w-[560px] translate-y-[16%] select-none" />

            <div className="relative z-10 mx-auto w-full max-w-5xl rounded-2xl bg-white px-6 py-12 text-left shadow-[0_12px_40px_rgba(0,0,0,0.08)] sm:px-16 sm:py-16">
                {state === "pending" && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">O teu contrato de angariação</h1>
                        <h2 className="mt-5 text-xl font-bold text-black sm:text-2xl">Olá{clientName ? `, ${clientName}` : ""}!</h2>
                        <p className="mt-4 leading-relaxed text-neutral-700">
                            Para avançarmos com a angariação do teu imóvel{propertyLabel ? <> (<span className="font-bold text-black">{propertyLabel}{propertyCity ? `, ${propertyCity}` : ""}</span>)</> : ""}, preparámos o <span className="font-bold text-black">contrato de angariação</span>. Confirma as condições, descarrega-o, assina e envia-nos de volta.
                        </p>

                        {termRows.length > 0 && (
                            <>
                                <p className="mt-8 font-bold text-black">Condições registadas:</p>
                                <div className="mt-3 overflow-hidden rounded-2xl">
                                    {termRows.map(({ label, value }) => (
                                        <div key={label} className="flex items-center justify-between gap-4 border-b border-white bg-neutral-100 px-5 py-3 last:border-0">
                                            <span className="text-sm font-bold text-black">{label}</span>
                                            <span className="text-sm text-neutral-600">{value}</span>
                                        </div>
                                    ))}
                                </div>
                                <p className="mt-2 text-sm text-neutral-600">Se alguma destas condições não corresponder ao que combinaste, fala com o teu consultor antes de enviares o documento.</p>
                            </>
                        )}

                        {downloadBlock}

                        <form onSubmit={submit} noValidate>
                            <p className="mt-8 font-bold text-black">{hasDocument ? "2. Envia-nos o contrato assinado" : "O contrato assinado:"}</p>
                            <p className="mt-1 text-sm text-neutral-600">Podes enviar o PDF ou uma fotografia legível de todas as páginas assinadas.</p>
                            <FileInput
                                id="file"
                                accept={accepted}
                                file={data.file}
                                onChange={(e) => setData("file", e.target.files?.[0] || null)}
                                className="mt-3"
                                buttonClassName="py-2.5 bg-[#E2A90C] text-black hover:bg-[#c9970b]"
                            />
                            {errors.file && <p className="mt-2 text-xs text-red-600">{errors.file}</p>}

                            {progress && (
                                <div className="mt-3 h-1.5 w-full overflow-hidden rounded-full bg-neutral-100">
                                    <div className="h-full bg-accent transition-all" style={{ width: `${progress.percentage}%` }} />
                                </div>
                            )}

                            <div className="mt-8 flex flex-wrap gap-3">
                                <button type="submit" disabled={processing} className="rounded-full bg-accent px-8 py-3 text-sm font-bold text-black hover:bg-accent-hover disabled:opacity-50">
                                    {processing ? "A enviar…" : "Enviar contrato assinado"}
                                </button>
                            </div>
                        </form>
                    </>
                )}

                {state === "received" && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">Recebemos o teu contrato</h1>
                        <p className="mt-5 leading-relaxed text-neutral-700">
                            Obrigado{clientName ? `, ${clientName}` : ""}. Recebemos o documento{uploadedName ? <> <span className="font-bold text-black">{uploadedName}</span></> : ""}{uploadedAt ? ` em ${formatDate(uploadedAt)}` : ""}. O teu consultor vai confirmá-lo e damos seguimento ao processo.
                        </p>
                        <p className="mt-4 text-sm text-neutral-600">Enviaste o ficheiro errado? Podes substituí-lo aqui enquanto o teu consultor não o confirmar.</p>
                        {downloadBlock}

                        <form onSubmit={submit} noValidate>
                            <FileInput
                                id="file"
                                accept={accepted}
                                file={data.file}
                                onChange={(e) => setData("file", e.target.files?.[0] || null)}
                                className="mt-4"
                                buttonClassName="py-2.5 bg-[#E6E6E6] text-black hover:bg-[#d9d9d9]"
                            />
                            {errors.file && <p className="mt-2 text-xs text-red-600">{errors.file}</p>}
                            <button type="submit" disabled={processing} className="mt-4 rounded-full bg-neutral-100 px-6 py-2.5 text-sm font-bold text-black hover:bg-neutral-200 disabled:opacity-50">
                                {processing ? "A enviar…" : "Substituir o documento"}
                            </button>
                        </form>
                    </>
                )}

                {state === "expired" && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">Este link já não está ativo</h1>
                        <p className="mt-5 leading-relaxed text-neutral-700">
                            Ou o contrato já ficou tratado, ou o teu consultor enviou-te um pedido mais recente. Procura o email mais recente do Grupo L&amp;F, ou fala com o teu consultor.
                        </p>
                    </>
                )}
            </div>
        </div>
    );
}
