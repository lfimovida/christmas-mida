import { Head } from "@inertiajs/react";
import { FaExclamationTriangle, FaPrint } from "react-icons/fa";
import FlyerPreview from "@/Components/RealEstateProcesses/FlyerPreview";

/**
 * O flyer sozinho, pronto a imprimir — LF-100243.
 *
 * Sem layout da aplicação de propósito: o que está no ecrã é o que sai no
 * papel. «Imprimir» abre a caixa do browser, onde «Guardar como PDF» é uma das
 * opções — é isso o «formato à escolha do consultor» nesta fatia. Não há
 * gerador de imagem do lado do servidor e não se finge que há.
 *
 * O aviso de dados desactualizados aparece **no ecrã e não no papel**
 * (`print:hidden`): quem está prestes a imprimir tem de o ver, e o flyer
 * impresso não pode levar recados nossos.
 */
export default function FlyerPrint({ flyer, process }) {
    return (
        <>
            <Head title={`Flyer — Processo N° ${process.number}`} />
            <style>{`
                @media print {
                    @page { size: A4 portrait; margin: 0; }
                    html, body { background: #fff; }
                    .flyer-page { width: 100%; max-width: none; padding: 0; }
                    .flyer-sheet { width: 100%; box-shadow: none !important; border: 0 !important; }
                }
            `}</style>

            <div className="min-h-screen bg-gray-100 py-6 px-3 sm:px-6 print:p-0 print:bg-white">
                <div className="flyer-page mx-auto w-full max-w-[210mm]">
                    <div className="print:hidden mb-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                        <div className="min-w-0">
                            <p className="font-extrabold text-primary text-lg">Flyer — {flyer.template_label}</p>
                            <p className="text-xs text-gray-500">Processo N° {process.number}</p>
                        </div>
                        <button
                            type="button"
                            onClick={() => window.print()}
                            className="w-full sm:w-auto bg-accent text-white px-6 py-2.5 rounded-full text-sm font-bold hover:bg-accent-hover inline-flex items-center justify-center gap-2"
                        >
                            <FaPrint className="w-3.5 h-3.5" />
                            Imprimir / guardar em PDF
                        </button>
                    </div>

                    {flyer.hero_status !== "ok" && (
                        <p className="print:hidden mb-3 text-sm text-amber-800 bg-amber-50 border-l-8 border-accent rounded-xl px-4 py-3 flex items-start gap-2">
                            <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            Este flyer vai sair sem fotografia.
                        </p>
                    )}

                    {flyer.changes?.length > 0 && (
                        <div className="print:hidden mb-3 text-sm text-amber-900 bg-amber-50 border-l-8 border-accent rounded-xl px-4 py-3">
                            <p className="font-bold flex items-start gap-2">
                                <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                                Os dados do imóvel mudaram depois de este flyer ter sido gravado.
                            </p>
                            <ul className="mt-1.5 ml-6 list-disc space-y-0.5">
                                {flyer.changes.map((c) => (
                                    <li key={c.field} className="break-words">
                                        <strong>{c.label}:</strong> {c.before || "—"} → {c.after || "—"}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    <FlyerPreview flyer={flyer} className="shadow-lg" />
                </div>
            </div>
        </>
    );
}
