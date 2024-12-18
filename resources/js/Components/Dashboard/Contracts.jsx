import React from "react";
import MonthSelect from "@/Components/Dashboard/MonthSelect";
import CardObjective from "@/Components/Dashboard/CardObjective";
import CardSingle from "./CardSingle";

export default function ContractsDashboard({ resultados }) {
    const porcargo = resultados?.porcargo || [];
    const mediadores = resultados?.mediadores || [];
    const pdeads = resultados?.pdeads || [];

    return (
        <div className="py-4 px-10 pt-10 mb-4 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-8">
            <div className="flex justify-between space-x-8">
                <div className="w-1/2">
                    <div className="flex justify-between items-center mb-4">
                        <span className="font-black text-xl text-lf-blue">Contratos - Por cargo</span>
                        <MonthSelect />
                    </div>
                    <div className="relative flex items-center w-full h-36 space-x-4">
                        {porcargo.map((item, index) => (
                            <CardSingle key={index} title={item.label} value={item.value} />
                        ))}
                    </div>
                </div>
                <div className="w-1/2">
                    <div className="flex justify-between items-center mb-4">
                        <span className="font-black text-xl text-lf-blue">Contratos - Mediadores</span>
                        <MonthSelect />
                    </div>
                    <div className="relative flex items-center w-full h-36 space-x-4">
                        {mediadores.map((item, index) => (
                            <CardSingle key={index} title={item.label} value={item.value} />
                        ))}
                    </div>
                </div>
            </div>
            {/* Emissões na Real Vida Seguros */}
            <div className="flex justify-between space-x-8">
                <div className="w-1/2">
                    <div className="flex justify-between items-center mb-4">
                        <span className="font-black text-xl text-lf-blue ">Emissões na Real Vida Seguros</span>
                        <MonthSelect />
                    </div>
                    <div className="relative flex items-center w-full h-36 space-x-4">
                        {pdeads.map((item, index) => (
                            <CardSingle key={index} title={item.label} value={item.value} />
                        ))}
                    </div>
                </div>

                {/* Navegar por Objetivo */}
                <div className="w-1/2">
                    <div className="flex justify-between items-center mb-4">
                        <span className="font-black text-xl text-lf-blue">Navegar por objetivo</span>
                    </div>
                    <div className="relative flex items-center bg-lf-light-blue rounded-3xl h-36 pl-5 space-x-4">
                        <span className="text-sm text-lf-blue">{`<< Mais`}</span>
                        <div className="flex space-x-2">
                            <CardObjective textColor="text-lf-orange" title="Propostas" route={route("homepage")} />
                            <CardObjective textColor="text-lf-orange" title="Apoio ao Cliente" route={route("homepage")} />
                            <CardObjective textColor="text-lf-orange" title="Pagamento em Atraso" route={route("homepage")} />
                        </div>
                        <div className="absolute right-0 translate-x-12">
                            <CardObjective backgroundColor="bg-lf-blue" title="Pagamentos em Atraso" route={route("homepage")} />
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
