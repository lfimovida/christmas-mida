import React from "react";
import { router } from "@inertiajs/react";
import MonthSelect from "@/Components/Dashboard/MonthSelect";
import CardSingle from "./CardSingle";
import { unpadCount } from "@/lib/formatPt";

const MONTHS = { JAN: 1, FEV: 2, MAR: 3, ABR: 4, MAI: 5, JUN: 6, JUL: 7, AGO: 8, SET: 9, OUT: 10, NOV: 11, DEZ: 12 };

// LF-100291 — os três blocos já não servem os mesmos três números:
//  · «Por cargo» e «Mediadores» vêm da biblioteca de contratos (PR #409) e
//    abrem a «Consulta de Contratos» já filtrada pelo que o cartão conta;
//  · «Emissões na Real Vida» é produção (apólices), não arquivo.
// Selectores de mês: os dois blocos de arquivo não têm (um contrato pendente
// não tem data nenhuma), por isso saíram; o de «Emissões» filtra no servidor
// (emissoes_month / emissoes_year — ver DashboardController::contracts).
export default function ContractsDashboard({ resultados }) {
    const porcargo = resultados?.porcargo || [];
    const mediadores = resultados?.mediadores || [];
    const emissoes = resultados?.emissoes || [];

    const selectEmissoesMonth = (label) => {
        const params = Object.fromEntries(new URLSearchParams(window.location.search));
        const month = MONTHS[label];
        if (month) {
            params.emissoes_month = month;
            params.emissoes_year = new Date().getFullYear();
        } else {
            delete params.emissoes_month;
            delete params.emissoes_year;
        }
        router.get(route("dashboard.contracts"), params, {
            preserveState: true,
            preserveScroll: true,
            only: ["resultados"],
        });
    };

    // O mês aplicado sobrevive a um recarregamento (está no URL); o selector mostra-o.
    const appliedMonth = Number(new URLSearchParams(window.location.search).get("emissoes_month"));
    const emissoesMonthLabel = Object.keys(MONTHS).find((label) => MONTHS[label] === appliedMonth);

    const openLibrary = (filters) => {
        router.get(route("consultant-contracts.index"), filters);
    };

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-2xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8 md:space-y-10">
            {/* Contratos - Por cargo e Mediadores */}
            <div className="flex flex-col xl:flex-row justify-between gap-6 sm:gap-8">
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-primary">Contratos - Por cargo</span>
                    </div>
                    {/* LF-100369 D8 — grelha vazia = «sem dados», não um título sozinho. */}
                    {porcargo.length === 0 && (
                        <p className="text-sm text-neutral-700">Sem dados no período selecionado.</p>
                    )}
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
                    {/* LF-100369 D8 — grelha vazia = «sem dados», não um título sozinho. */}
                    {mediadores.length === 0 && (
                        <p className="text-sm text-neutral-700">Sem dados no período selecionado.</p>
                    )}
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
                        <MonthSelect onRangeSelect={selectEmissoesMonth} value={emissoesMonthLabel} />
                    </div>
                    {/* LF-100369 D8 — grelha vazia = «sem dados», não um título sozinho. */}
                    {emissoes.length === 0 && (
                        <p className="text-sm text-neutral-700">Sem dados no período selecionado.</p>
                    )}
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4 flex-1">
                        {emissoes.map((item, index) => (
                            <CardSingle key={index} title={item.label} value={unpadCount(item.value)} />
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
