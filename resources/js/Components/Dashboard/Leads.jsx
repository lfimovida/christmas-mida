import React from "react";
import MonthSelect from "@/Components/Dashboard/MonthSelect";
import CardObjective from "@/Components/Dashboard/CardObjective";
import CardSingle from "@/Components/Dashboard/CardSingle";
import Maps from "./Maps";

export default function LeadsDashboard({ resultados }) {

    const data = resultados || [];

    const maps1 = {
        regiao1: '10% de adesão',
        regiao2: '30% de adesão',
        regiao3: '40% de adesão',
        regiao4: '50% de adesão',
        regiao5: '70% de adesão'
    }
    const maps2 = {
        regiao1: '30% de adesão',
        regiao2: '20% de adesão',
        regiao3: '10% de adesão',
        regiao4: '40% de adesão',
        regiao5: '60% de adesão'
    }

    return (
        <div className="py-4 px-10 pt-10 mb-4 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-8">
            <div className="flex justify-between space-x-8">
                <div className="w-1/2">
                    {/* Leads - Recrutamento */}
                    <div className="flex justify-between items-center mb-4">
                        <h2 className="text-lf-blue font-bold text-2xl">Leads - Recrutamento</h2>
                        <MonthSelect />
                    </div>
                    <div className="flex flex-wrap justify-between gap-4 mb-8">
                        {data.recrutamento.map((item, index) => (
                            <CardSingle
                                key={index}
                                title={item.title}
                                value={item.value}
                                backgroundColor="bg-blue-50"
                                textColor="text-lf-blue"
                            />
                        ))}
                    </div>
                    <p className="text-lf-orange text-right text-sm cursor-pointer">Ver mais &gt;&gt;</p>
                </div>

                {/* Leads - Produto */}
                <div className="w-1/2">
                    <div className="flex justify-between items-center mb-4">
                        <h2 className="text-lf-orange font-bold text-2xl">Leads - Produto</h2>
                        <MonthSelect />
                    </div>
                    <div className="flex flex-wrap justify-between gap-4 mb-8">
                        {data.produto.map((item, index) => (
                            <CardSingle
                                key={index}
                                title={item.title}
                                value={item.value}
                                backgroundColor="bg-orange-100"
                                textColor="text-lf-orange"
                            />
                        ))}
                    </div>
                    <p className="text-lf-orange text-right text-sm cursor-pointer">Ver mais &gt;&gt;</p>
                </div>
            </div>
            <div className="flex justify-between space-x-8">
                <div className="w-1/2">
                    <div className="flex justify-between items-center mb-4">
                        <h2 className="text-lf-blue font-bold text-2xl">Percentagem de Adesão - Recrutamento</h2>
                        <MonthSelect />
                    </div>
                    <Maps params={maps1}></Maps>
                </div>
                <div className="w-1/2">
                    <div className="flex justify-between items-center mb-4">
                        <h2 className="text-lf-orange font-bold text-2xl">Percentagem de Adesão - Produto</h2>
                        <MonthSelect />
                    </div>
                    <Maps params={maps2}></Maps>
                </div>
            </div>
            {/* Emissões na Real Vida Seguros */}
            <div className="flex justify-between space-x-8">

                {/* Navegar por Objetivo */}
                <div className="w-full">
                    <div className="flex justify-center items-center mb-4">
                        <span className="font-black text-xl text-lf-blue">Navegar por objetivo</span>
                    </div>
                    <div className="relative flex items-center bg-lf-light-blue rounded-3xl h-36 pl-5 space-x-4">
                        <span className="text-sm text-lf-blue cursor-pointer hover:text-lf-orange">{`<< Mais`}</span>
                        <div className="flex space-x-2">
                            <CardObjective textColor="text-lf-orange" title="Apoio ao Cliente" route={route("homepage")} />
                            <CardObjective textColor="text-lf-orange" title="Propostas" route={route("homepage")} />
                            <CardObjective textColor="text-lf-orange" title="Produção" route={route("homepage")} />
                            <CardObjective textColor="text-lf-orange" title="Criar User" route={route("homepage")} />
                            <CardObjective textColor="text-lf-orange" title="Homepage" route={route("homepage")} />
                            <CardObjective textColor="text-lf-orange" title="Pagamentos em Atraso" route={route("homepage")} />
                            <CardObjective textColor="text-lf-orange" title="Emitir Proposta" route={route("homepage")} />
                        </div>
                        <div className="absolute right-0 translate-x-5">
                            <CardObjective backgroundColor="bg-lf-blue" title="Leads" route={route("dashboard.leads")} />
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
