import React from "react";
import { resultSkeletonClasses } from "@/lib/simulatorResultsSlot";

/**
 * Placeholder for the simulator results while the insurer's API answers
 * (LF-100172), and — with `error` set — the "unavailable" panel shown in the
 * very same box when the API fails (post-Chrome fix of 05/09: a separate
 * error component with its own min-height shrank the slot by up to 400 px
 * and pulled the footer into the viewport, CLS up to 0.142).
 *
 * The box is the result's box: same wrapper classes (`wrapperClassName`,
 * defaulting to the health result's), same heading spacing/alignment
 * (`headingClassName`, `align`), same number of cards in the same grid, so
 * the page does not move when the cards — or the error — swap in.
 *
 * `variant="gradient"` (default) is the blue «RESULTADOS DA SIMULAÇÃO» block
 * of the health / VH / VP results; `variant="card"` is the white card with a
 * small h2 and four columns of the Acidentes Pessoais result.
 */
export default function SimulatorResultSkeleton({
    title = "RESULTADOS DA SIMULAÇÃO",
    cards = 3,
    variant = "gradient",
    align = "center",
    wrapperClassName,
    headingClassName,
    error = null,
    // LF-100369 D4 — { href, label }: saída do painel de erro para o contacto.
    contact = null,
}) {
    const c = resultSkeletonClasses({ variant, align, wrapperClassName, headingClassName, error: Boolean(error) });
    const shapes = Array.from({ length: cards });
    const statusText = error ? "Simulação não concluída" : "A calcular a sua simulação…";

    // Absolutely positioned over the (faded) card shapes so it adds no height
    // of its own: the slot keeps exactly the skeleton's footprint.
    const errorPanel = error ? (
        <div role="alert" className="absolute inset-0 flex items-center justify-center p-4">
            <div className="w-full max-w-2xl bg-white rounded-2xl p-8 md:p-12 text-center shadow-lg border border-neutral-100">
                <p className="text-primary text-xl md:text-2xl font-bold mb-4">Dados não disponíveis</p>
                <p className="text-neutral-700 text-base md:text-lg">{error}</p>
                {contact && (
                    <div className="mt-6 border-t border-neutral-100 pt-6">
                        <p className="text-primary font-bold mb-3">Falamos consigo?</p>
                        <p className="text-neutral-700 text-sm md:text-base mb-4">
                            Deixe o seu contacto e um consultor L&amp;F faz a simulação consigo.
                        </p>
                        <a
                            href={contact.href}
                            className="inline-flex items-center justify-center rounded-full bg-accent px-6 py-3 font-bold text-accent-foreground hover:bg-accent-hover focus:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900 focus-visible:ring-offset-2"
                        >
                            {contact.label}
                        </a>
                    </div>
                )}
            </div>
        </div>
    ) : null;

    const live = error ? {} : { "aria-busy": "true", "aria-live": "polite" };

    if (c.variant === "card") {
        return (
            <section {...live} className={c.wrapper}>
                <div className="p-4 md:p-8 bg-white rounded-2xl">
                    <h2 className="text-xl md:text-2xl font-bold text-primary mb-6">{title}</h2>
                    <div className="mb-6 p-4 bg-blue-50 border-l-4 border-blue-500 rounded-r-lg">
                        <p className="text-primary text-sm md:text-base leading-relaxed">{statusText}</p>
                    </div>
                    <div className="space-y-6">
                        <div className="h-7 w-48 bg-neutral-100 rounded-lg mb-4" />
                        <div className="relative">
                            <div className={c.grid}>
                                {shapes.map((_, i) => (
                                    <div key={i} className="border-2 border-neutral-100 rounded-lg p-4">
                                        <div className="text-center mb-4">
                                            <div className="h-9 w-12 bg-neutral-100 rounded-lg mx-auto mb-2" />
                                            <div className="h-10 w-3/4 bg-neutral-100 rounded-lg mx-auto mb-2" />
                                            <div className="h-4 w-1/3 bg-neutral-50 rounded-lg mx-auto" />
                                        </div>
                                        <div className="mt-4 pt-4 border-t border-neutral-100 space-y-4">
                                            <div className="h-4 w-2/3 bg-neutral-100 rounded-lg" />
                                            {[0, 1, 2, 3].map((j) => (
                                                <div key={j} className="space-y-2">
                                                    <div className="h-5 w-full bg-neutral-100 rounded-lg" />
                                                    <div className="ml-2 pl-2 border-l-2 border-neutral-200 space-y-1.5">
                                                        <div className="h-3 w-5/6 bg-neutral-50 rounded-lg" />
                                                        <div className="h-3 w-4/5 bg-neutral-50 rounded-lg" />
                                                        <div className="h-3 w-3/4 bg-neutral-50 rounded-lg" />
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                ))}
                            </div>
                            {errorPanel}
                        </div>
                    </div>
                </div>
            </section>
        );
    }

    return (
        <section {...live} className={c.wrapper}>
            <section className={c.heading}>
                <div className={c.title}>
                    <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                        {title}
                    </span>
                </div>
            </section>
            <section className={`mb-8 mt-2 ${c.status} text-accent-ink text-lg md:text-xl`}>
                {statusText}
            </section>
            <section className="relative p-2 md:p-4 mt-4 w-full">
                <div className={c.grid}>
                    {shapes.map((_, i) => (
                        <div key={i} className="p-2">
                            <div className="bg-accent/60 rounded-2xl">
                                <div className="p-4 pl-6 h-24" />
                                <div className="bg-white/80 p-6 rounded-2xl space-y-3">
                                    <div className="h-4 bg-neutral-100 rounded-lg w-3/4" />
                                    <div className="h-4 bg-neutral-100 rounded-lg w-2/3" />
                                    <div className="h-4 bg-neutral-100 rounded-lg w-1/2" />
                                    <div className="h-40 bg-neutral-50 rounded-2xl mt-6" />
                                </div>
                            </div>
                        </div>
                    ))}
                </div>
                {errorPanel}
            </section>
        </section>
    );
}
