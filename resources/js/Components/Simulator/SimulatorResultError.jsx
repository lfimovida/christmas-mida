import React from "react";

/**
 * What the results slot shows when the insurer's API fails (LF-100172 review).
 * Same outer section and minimum height as SimulatorResultSkeleton, so the
 * slot the user was just scrolled to does not collapse (that collapse was a
 * CLS 0.27 shift with the footer jumping into view), and the failure is said
 * where the user is looking — the toast alone sits in a corner.
 */
export default function SimulatorResultError({
    title = "RESULTADOS DA SIMULAÇÃO",
    message = "Não foi possível obter os dados da simulação. Por favor, tente novamente.",
}) {
    return (
        <section
            role="alert"
            className="pt-8 md:pt-16 lg:pt-32 pb-8 md:pb-12 px-4 md:px-8 lg:px-20 bg-gradient-to-br from-lf-blue to-lf-light-blue min-h-[70vh]"
        >
            <section className="flex justify-center">
                <div className="w-full text-center mb-8">
                    <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                        {title}
                    </span>
                </div>
            </section>
            <div className="bg-white rounded-3xl p-8 md:p-12 text-center max-w-2xl mx-auto">
                <p className="text-primary text-xl md:text-2xl font-bold mb-4">
                    Dados não disponíveis
                </p>
                <p className="text-gray-600 text-base md:text-lg">{message}</p>
            </div>
        </section>
    );
}
