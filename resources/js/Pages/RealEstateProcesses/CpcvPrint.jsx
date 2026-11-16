import { Head } from "@inertiajs/react";
import { FaExclamationTriangle, FaInfoCircle, FaPrint } from "react-icons/fa";

/**
 * The CPCV on its own, ready to print or save as PDF — LF-100244.
 *
 * Generated part (parties, property, price — from the process data, 24/09
 * meeting) followed by the consultant's clauses. Same printing approach as the
 * flyers: the browser's print dialog, where «Guardar como PDF» is an option.
 *
 * The warnings are `print:hidden`: whoever is about to print has to see them,
 * and the paper carries no notes of ours. The gaps the system cannot fill stay
 * visible on paper as «[a preencher]», on purpose — a blank line would read as
 * "nothing to add".
 */
export default function CpcvPrint({ process, sections = [], clauses = [], deal_is_live, deal_status_label, changes_since_snapshot = [], viewer_is_validator = false }) {
    const missing = sections.flatMap((s) => s.lines).filter((l) => l.missing).length;
    // Place and date close the contract, under the signatures — not a section at the top.
    const signing = sections.find((s) => s.key === "signing");
    const body = sections.filter((s) => s.key !== "signing");
    const place = signing?.lines.find((l) => l.field === "signing_place");
    const date = signing?.lines.find((l) => l.field === "signing_date");

    return (
        <>
            <Head title={`CPCV — Processo N° ${process.number}`} />
            <style>{`
                @media print {
                    @page { size: A4 portrait; margin: 18mm 16mm; }
                    html, body { background: #fff; }
                    .cpcv-sheet { box-shadow: none !important; border: 0 !important; padding: 0 !important; }
                }
            `}</style>

            <div className="min-h-screen bg-neutral-50 py-6 px-3 sm:px-6 print:p-0 print:bg-white">
                <div className="mx-auto w-full max-w-[210mm]">
                    <div className="print:hidden mb-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                        <div className="min-w-0">
                            <p className="font-extrabold text-primary text-lg">CPCV — minuta</p>
                            <p className="text-xs text-neutral-600">Processo N° {process.number}</p>
                        </div>
                        <div className="flex flex-col sm:flex-row gap-2">
                            <button
                                type="button"
                                onClick={() => window.print()}
                                className="w-full sm:w-auto bg-accent text-accent-foreground px-6 py-2.5 rounded-full text-sm font-bold hover:bg-accent-hover inline-flex items-center justify-center gap-2"
                            >
                                <FaPrint className="w-3.5 h-3.5" />
                                Imprimir / guardar em PDF
                            </button>
                        </div>
                    </div>

                    {missing > 0 ? (
                        <p className="print:hidden mb-3 text-sm text-amber-900 bg-amber-50 border-l-8 border-accent rounded-2xl px-4 py-3 flex items-start gap-2">
                            <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            <span>
                                <strong className="block">Minuta — não é para assinar tal como está.</strong>
                                O texto tem de ser validado pelo Francisco Barbosa antes de ser assinado.
                                {" "}Faltam <strong>{missing}</strong> {missing === 1 ? "elemento" : "elementos"} marcados entre [parêntesis retos] — completam-se no bloco CPCV do processo.
                            </span>
                        </p>
                    ) : (
                        // Complete: nothing is wrong any more, only the validation is left — information, not an alert.
                        <p className="print:hidden mb-3 text-sm text-blue-900 bg-blue-50 border-l-8 border-blue-500 rounded-2xl px-4 py-3 flex items-start gap-2">
                            <FaInfoCircle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            <span>
                                <strong>Minuta completa.</strong>{" "}
                                {viewer_is_validator ? "Revê o texto antes da assinatura." : "Falta a validação do Francisco Barbosa antes da assinatura."}
                            </span>
                        </p>
                    )}

                    {deal_is_live === false && (
                        <p className="print:hidden mb-3 text-sm text-red-800 bg-red-50 border-l-8 border-red-500 rounded-2xl px-4 py-3 flex items-start gap-2">
                            <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            <span>A proposta em que este CPCV assenta está <strong>{(deal_status_label || "").toLowerCase()}</strong>. Fala com a Gestora de Crédito antes de o usar.</span>
                        </p>
                    )}

                    {changes_since_snapshot.length > 0 && (
                        <div className="print:hidden mb-3 text-sm text-amber-900 bg-amber-50 border-l-8 border-accent rounded-2xl px-4 py-3">
                            <p className="font-bold flex items-start gap-2">
                                <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                                <span>O negócio mudou desde que as cláusulas foram escritas. Relê-as antes de imprimir.</span>
                            </p>
                            <ul className="mt-1.5 ml-6 list-disc space-y-0.5">
                                {changes_since_snapshot.map((c) => (
                                    <li key={c.field} className="break-words"><strong>{c.label}:</strong> {c.before ?? "—"} → {c.after ?? "—"}</li>
                                ))}
                            </ul>
                        </div>
                    )}

                    <article className="cpcv-sheet bg-white shadow-lg rounded-2xl px-5 py-8 sm:px-14 sm:py-12 text-[13px] sm:text-sm leading-relaxed text-black">
                        <h1 className="text-center text-lg sm:text-xl font-black uppercase tracking-wide">Contrato-Promessa de Compra e Venda</h1>

                        {body.map((section) => (
                            <section key={section.key} className="mt-7 break-inside-avoid">
                                <h2 className="font-extrabold uppercase text-xs tracking-wider text-neutral-800 border-b border-neutral-200 pb-1">{section.title}</h2>
                                <dl className="mt-2 grid grid-cols-1 sm:grid-cols-[minmax(0,14rem)_1fr] gap-x-4 gap-y-1">
                                    {section.lines.map((line) => (
                                        <div key={line.label} className="contents">
                                            <dt className="text-neutral-700">{line.label}</dt>
                                            <dd className={`mb-1.5 sm:mb-0 break-words ${line.missing ? "text-amber-800 print:text-black italic" : "font-bold"}`}>{line.value}</dd>
                                        </div>
                                    ))}
                                </dl>
                            </section>
                        ))}

                        <section className="mt-8">
                            <h2 className="font-extrabold uppercase text-xs tracking-wider text-neutral-800 border-b border-neutral-200 pb-1">Cláusulas</h2>
                            {clauses.length === 0 ? (
                                <p className="mt-3 italic text-amber-800 print:text-black">[Ainda não há cláusulas — acrescenta-as no cartão CPCV do processo.]</p>
                            ) : (
                                <ol className="mt-3 space-y-5">
                                    {clauses.map((clause, i) => (
                                        <li key={i} className="break-inside-avoid">
                                            <p className="font-extrabold">
                                                Cláusula {i + 1}.ª{clause.title ? ` — ${clause.title}` : ""}
                                            </p>
                                            {clause.body && <p className="mt-1 whitespace-pre-wrap break-words text-justify">{clause.body}</p>}
                                        </li>
                                    ))}
                                </ol>
                            )}
                        </section>

                        {/* LF-100942 — assinaturas e «Local e data» num só bloco indivisível:
                            na impressão a linha do local e data ficava sozinha numa folha 2
                            (a minuta curta passava 12 px da folha; o espaço menor no papel devolve-a a uma folha). */}
                        <section className="mt-12 print:mt-8 break-inside-avoid">
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-10">
                                {["O promitente-vendedor", "O promitente-comprador"].map((who) => (
                                    <div key={who} className="text-center">
                                        <div className="border-t border-black pt-2 mt-10">{who}</div>
                                    </div>
                                ))}
                            </div>
                            <p className="mt-8 print:mt-4 text-neutral-700">
                                Local e data:{" "}
                                <span className={place?.missing ? "text-amber-800 print:text-black italic" : "text-black"}>{place?.value ?? "[a preencher]"}</span>,{" "}
                                <span className={date?.missing ? "text-amber-800 print:text-black italic" : "text-black"}>{date?.value ?? "[a preencher]"}</span>
                            </p>
                        </section>
                    </article>
                </div>
            </div>
        </>
    );
}
