import React from "react";
import { router } from "@inertiajs/react";
import CardSingle from "./CardSingle";

// LF-100291 — os três blocos já não servem os mesmos três números:
//  · «Por cargo» e «Mediadores» vêm da biblioteca de contratos (PR #409) e
//    abrem a «Consulta de Contratos» já filtrada pelo que o cartão conta;
//  · «Emissões na Real Vida» é produção (apólices), não arquivo.
// Os selectores de mês saíram: o servidor nunca os leu, e o arquivo é o estado
// dos livros hoje, sem data.
export default function ContractsDashboard({ resultados }) {
    const porcargo = resultados?.porcargo || [];
    const mediadores = resultados?.mediadores || [];
    const emissoes = resultados?.emissoes || [];

    const openLibrary = (filters) => {
        router.get(route("consultant-contracts.index"), filters);
    };

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8 md:space-y-10">
            {/* Contratos - Por cargo e Mediadores */}
            <div className="flex flex-col xl:flex-row justify-between gap-6 sm:gap-8">
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-primary">Contratos - Por cargo</span>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                        {porcargo.map((item) => (
                            <CardSingle
                                key={item.role}
                                title={item.label}
                                value={item.value}
                                hint={`Pessoas ativas com este cargo cujo contrato está finalizado na biblioteca de contratos, sobre o total de pessoas com o cargo. Estado de hoje, sem filtro de data.`}
                                onClick={() => openLibrary({ cargo: item.role })}
                            />
                        ))}
                    </div>
                </div>
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-primary">Contratos - Mediadores</span>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                        {mediadores.map((item) => (
                            <CardSingle
                                key={item.status}
                                title={item.label}
                                value={item.value}
                                hint={`Consultores ativos cujo contrato na biblioteca de contratos está neste estado. Quem ainda não tem contrato carregado conta como pendente. Estado de hoje, sem filtro de data.`}
                                onClick={() => openLibrary({ cargo: "Consultant", estado: item.status })}
                            />
                        ))}
                    </div>
                </div>
            </div>

            {/* Emissões na Real Vida Seguros e Navegar por Objetivo */}
            <div className="flex flex-col xl:flex-row justify-between gap-6 sm:gap-8 items-stretch">
                <div className="w-full xl:w-1/2 min-w-0 flex flex-col">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-primary">Emissões na Real Vida Seguros</span>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4 flex-1">
                        {emissoes.map((item, index) => (
                            <CardSingle key={index} title={item.label} value={item.value} />
                        ))}
                    </div>
                </div>

                {/* "Navegar por objetivo" was a commented-out copy here (its
                    cards pointed at /em-breve). The section is now the shared
                    <NavigatePerObjective fixed={...} defaults={...} /> — one
                    line to bring back if this dashboard ever wants it. */}
            </div>
        </div>
    );
}
