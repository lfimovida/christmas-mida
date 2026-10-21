import { useForm } from "@inertiajs/react";
import SeoHead from "@/Components/SeoHead";
import FileInput from "@/Components/FileInput";

/**
 * Página pública onde chega o CPCV assinado — LF-100244.
 *
 * Decalque de Public/RealEstateListingContract.jsx: mesma moldura, mesmos
 * estados (pendente / recebido / expirado) e a mesma frase honesta no estado
 * «recebido» — o documento está connosco, **ainda não está confirmado**.
 */
export default function RealEstateCpcvSignature({ state, token, recipientName, propertyLabel, propertyCity, uploadedAt, uploadedName, acceptedFormats }) {
    const { data, setData, post, processing, errors, progress, reset } = useForm({ file: null });

    const submit = (e) => {
        e.preventDefault();
        post(route("public.real-estate-cpcv.upload", { token }), {
            forceFormData: true,
            // The page moves to «recebido» with a fresh replace form: the file just
            // sent must not show there as if it were already picked.
            onSuccess: () => reset("file"),
        });
    };

    const formatDate = (iso) => { try { return iso ? new Date(iso).toLocaleString("pt-PT") : ""; } catch { return iso; } };
    const accepted = (acceptedFormats || "pdf,jpg,jpeg,png").split(",").map((f) => `.${f.trim()}`).join(",");

    return (
        <div className="relative flex min-h-screen w-full items-center justify-center overflow-hidden bg-neutral-100 px-4 py-10 font-sans">
            <SeoHead title="CPCV assinado — Imobiliário" />
            <img src="/img/rgpd-flame.webp" alt="" aria-hidden="true" className="pointer-events-none absolute bottom-0 right-[2%] z-0 w-[42%] max-w-[560px] translate-y-[16%] select-none" />

            <div className="relative z-10 mx-auto w-full max-w-5xl rounded-2xl bg-white px-5 py-10 text-left shadow-[0_12px_40px_rgba(0,0,0,0.08)] sm:px-16 sm:py-16">
                {state === "pending" && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">Envia-nos o CPCV assinado</h1>
                        <h2 className="mt-5 text-lg font-bold text-black sm:text-2xl">Olá{recipientName ? `, ${recipientName}` : ""}!</h2>
                        <p className="mt-4 leading-relaxed text-neutral-700">
                            Para avançarmos com o negócio{propertyLabel ? <> do imóvel (<span className="font-bold text-black">{propertyLabel}{propertyCity ? `, ${propertyCity}` : ""}</span>)</> : ""}, falta-nos o <span className="font-bold text-black">contrato-promessa de compra e venda (CPCV) assinado</span>.
                        </p>

                        <form onSubmit={submit} noValidate>
                            <p className="mt-8 font-bold text-black">O CPCV assinado:</p>
                            <p className="mt-1 text-sm text-neutral-500">Podes enviar o PDF ou uma fotografia legível de todas as páginas assinadas.</p>
                            <FileInput
                                id="file"
                                accept={accepted}
                                file={data.file}
                                onChange={(e) => setData("file", e.target.files?.[0] || null)}
                                className="mt-3"
                                buttonClassName="py-2.5 bg-accent text-black hover:bg-accent-hover"
                            />
                            {errors.file && <p className="mt-2 text-xs text-red-600">{errors.file}</p>}

                            {progress && (
                                <div className="mt-3 h-1.5 w-full overflow-hidden rounded-full bg-neutral-100">
                                    <div className="h-full bg-accent transition-all" style={{ width: `${progress.percentage}%` }} />
                                </div>
                            )}

                            <div className="mt-8 flex flex-wrap gap-3">
                                <button type="submit" disabled={processing} className="w-full rounded-full bg-accent px-8 py-3 text-sm font-bold text-black hover:bg-accent-hover disabled:opacity-50 sm:w-auto">
                                    {processing ? "A enviar…" : "Enviar CPCV assinado"}
                                </button>
                            </div>
                        </form>
                    </>
                )}

                {state === "received" && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">Recebemos o teu CPCV</h1>
                        <p className="mt-5 leading-relaxed text-neutral-700">
                            Obrigado{recipientName ? `, ${recipientName}` : ""}. Recebemos o documento{uploadedName ? <> <span className="font-bold text-black">{uploadedName}</span></> : ""}{uploadedAt ? ` em ${formatDate(uploadedAt)}` : ""}. O consultor vai confirmá-lo e damos seguimento ao processo.
                        </p>
                        <p className="mt-4 text-sm text-neutral-500">Enviaste o ficheiro errado? Podes substituí-lo aqui enquanto o consultor não o confirmar.</p>

                        <form onSubmit={submit} noValidate>
                            <FileInput
                                id="file"
                                accept={accepted}
                                file={data.file}
                                onChange={(e) => setData("file", e.target.files?.[0] || null)}
                                className="mt-4"
                                buttonClassName="py-2.5 bg-neutral-100 text-black hover:bg-neutral-200"
                            />
                            {errors.file && <p className="mt-2 text-xs text-red-600">{errors.file}</p>}
                            <button type="submit" disabled={processing} className="mt-4 w-full rounded-full bg-neutral-100 px-6 py-2.5 text-sm font-bold text-black hover:bg-neutral-200 disabled:opacity-50 sm:w-auto">
                                {processing ? "A enviar…" : "Substituir o documento"}
                            </button>
                        </form>
                    </>
                )}

                {state === "expired" && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">Este link já não está ativo</h1>
                        <p className="mt-5 leading-relaxed text-neutral-700">
                            Ou o CPCV já ficou tratado, ou o consultor enviou um pedido mais recente. Procura o email mais recente do Grupo L&amp;F, ou fala com o teu consultor.
                        </p>
                    </>
                )}
            </div>
        </div>
    );
}
