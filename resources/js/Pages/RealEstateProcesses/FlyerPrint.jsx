import { useState } from "react";
import { Head } from "@inertiajs/react";
import { FaExclamationTriangle, FaPrint } from "react-icons/fa";
import FlyerPreview from "@/Components/RealEstateProcesses/FlyerPreview";
import { Button } from "@/Components/ui/button";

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
    // Medido na folha que está aqui desenhada — que é a mesma que vai sair na
    // impressora. O aviso é `print:hidden`: quem está prestes a imprimir tem de
    // o ver, e o papel não leva recados nossos.
    const [clipped, setClipped] = useState(false);

    return (
        <>
            <Head title={`Flyer — Processo N° ${process.number}`} />
            <style>{`
                @media print {
                    @page { size: A4 portrait; margin: 0; }
                    html, body { background: #fff; }
                    .flyer-page { width: 100%; max-width: none; padding: 0; }
                    .flyer-sheet { width: 100%; box-shadow: none !important; border: 0 !important; }
                    /* Texto branco sobre fundo: o Moderno (gradiente sobre a foto ou fundo azul) e a
                       faixa azul do preço do Clássico (LF-100998). Sem isto, com «Gráficos de fundo»
                       desligado, o preço saía cinzento-claro sobre branco. O Minimal não tem fundos. */
                    .flyer-sheet[data-flyer-template=moderno],
                    .flyer-sheet[data-flyer-template=moderno] *,
                    .flyer-sheet[data-flyer-template=classico],
                    .flyer-sheet[data-flyer-template=classico] * {
                        -webkit-print-color-adjust: exact;
                        print-color-adjust: exact;
                    }
                }
            `}</style>

            <div className="min-h-screen bg-neutral-50 py-6 px-3 sm:px-6 print:p-0 print:bg-white">
                <div className="flyer-page mx-auto w-full max-w-[210mm]">
                    <div className="print:hidden mb-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                        <div className="min-w-0">
                            <p className="font-extrabold text-primary text-lg">Flyer — {flyer.template_label}</p>
                            <p className="text-xs text-neutral-600">Processo N° {process.number}</p>
                        </div>
                        <Button variant="primary" className="w-full sm:w-auto"
                            type="button"
                            onClick={() => window.print()}
                        >
                            <FaPrint className="w-3.5 h-3.5" />
                            Imprimir / guardar em PDF
                        </Button>
                    </div>

                    {flyer.hero_status !== "ok" && (
                        <p className="print:hidden mb-3 text-sm text-amber-800 bg-amber-50 border-l-8 border-accent rounded-2xl px-4 py-3 flex items-start gap-2">
                            <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            Este flyer vai sair sem fotografia.
                        </p>
                    )}

                    {flyer.property_missing && (
                        <p className="print:hidden mb-3 text-sm text-amber-900 bg-amber-50 border-l-8 border-accent rounded-2xl px-4 py-3 flex items-start gap-2">
                            <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            O imóvel deste processo foi apagado na Gestão de Imóveis. O criativo gravado é o que vai sair.
                        </p>
                    )}

                    {!flyer.property_missing && flyer.changes?.length > 0 && (
                        <div className="print:hidden mb-3 text-sm text-amber-900 bg-amber-50 border-l-8 border-accent rounded-2xl px-4 py-3">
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

                    {clipped && (
                        <p className="print:hidden mb-3 text-sm text-amber-900 bg-amber-50 border-l-8 border-accent rounded-2xl px-4 py-3 flex items-start gap-2">
                            <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            <span>
                                <strong className="block">O criativo não cabe na folha.</strong>
                                O fim — normalmente a linha de contacto — vai ser cortado. Volta ao processo e encurta o texto.
                            </span>
                        </p>
                    )}

                    <FlyerPreview flyer={flyer} onOverflow={setClipped} className="shadow-lg" />
                </div>
            </div>
        </>
    );
}
