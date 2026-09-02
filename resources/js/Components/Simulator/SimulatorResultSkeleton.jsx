import React from "react";

/**
 * Placeholder for the simulator results while the insurer's API answers
 * (LF-100172). Same outer section as the real result, fixed minimum height,
 * three pulsing card shapes in the same grid — so the slot is already the
 * size and place of the result and the page does not move when the cards
 * swap in.
 */
export default function SimulatorResultSkeleton({ title = "RESULTADOS DA SIMULAÇÃO", cards = 3 }) {
    return (
        <section
            aria-busy="true"
            aria-live="polite"
            className="pt-8 md:pt-16 lg:pt-32 pb-8 md:pb-12 px-4 md:px-8 lg:px-20 bg-gradient-to-br from-lf-blue to-lf-light-blue min-h-[70vh]"
        >
            <section className="flex justify-center mb-8">
                <div className="w-full text-center">
                    <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                        {title}
                    </span>
                </div>
            </section>
            <section className="mb-8 mt-2 text-center text-accent text-lg md:text-xl">
                A calcular a sua simulação…
            </section>
            <section className="p-2 md:p-4 mt-4 w-full">
                <div className="grid mb-4 grid-cols-1 md:grid-cols-3 gap-2 md:gap-1 animate-pulse">
                    {Array.from({ length: cards }).map((_, i) => (
                        <div key={i} className="p-2">
                            <div className="bg-accent/60 rounded-3xl">
                                <div className="p-4 pl-6 h-24" />
                                <div className="bg-white/80 p-6 rounded-3xl space-y-3">
                                    <div className="h-4 bg-gray-200 rounded w-3/4" />
                                    <div className="h-4 bg-gray-200 rounded w-2/3" />
                                    <div className="h-4 bg-gray-200 rounded w-1/2" />
                                    <div className="h-40 bg-gray-100 rounded-3xl mt-6" />
                                </div>
                            </div>
                        </div>
                    ))}
                </div>
            </section>
        </section>
    );
}
