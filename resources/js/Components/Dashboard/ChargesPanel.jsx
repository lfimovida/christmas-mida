import React from "react";
import MonthSelect from "@/Components/Dashboard/MonthSelect";
import CardObjective from "@/Components/Dashboard/CardObjective";
import CardSingle from "./CardSingle";

export default function ChargesPanel({ resultados }) {
    const apolices_recibo_cobranca = resultados?.apolices_recibo_cobranca || [];
    const apolices_anulacao = resultados?.apolices_anulacao || [];
    const recibos_cobrados = resultados?.recibos_cobrados || [];
    const recibos_anulados = resultados?.recibos_anulados || [];

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8 md:space-y-10">
            {/* Apólices com recibos em cobranças e Apólices em processo de anulação */}
            <div className="flex flex-col xl:flex-row justify-between gap-6 sm:gap-8">
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-lf-blue">
                            Apólices com recibos em cobranças
                        </span>
                        <MonthSelect />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                        {apolices_recibo_cobranca.map((item, index) => (
                            <CardSingle
                                key={index}
                                title={item.label}
                                value={item.value}
                            />
                        ))}
                    </div>
                </div>
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-lf-blue">
                            Apólices em processo de anulação
                        </span>
                        <MonthSelect />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                        {apolices_anulacao.map((item, index) => (
                            <CardSingle
                                key={index}
                                title={item.label}
                                value={item.value}
                            />
                        ))}
                    </div>
                </div>
            </div>

            {/* Recibos cobrados e Recibos Anulados */}
            <div className="flex flex-col xl:flex-row justify-between gap-6 sm:gap-8">
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-lf-orange">
                            Recibos cobrados
                        </span>
                        <MonthSelect />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                        {recibos_cobrados.map((item, index) => (
                            <CardSingle
                                key={index}
                                title={item.label}
                                value={item.value}
                                backgroundColor={"bg-orange-100"}
                                textColor={"text-lf-orange"}
                            />
                        ))}
                    </div>
                </div>

                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-lf-orange">
                            Recibos Anulados
                        </span>
                        <MonthSelect />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                        {recibos_anulados.map((item, index) => (
                            <CardSingle
                                key={index}
                                title={item.label}
                                value={item.value}
                                backgroundColor={"bg-orange-100"}
                                textColor={"text-lf-orange"}
                            />
                        ))}
                    </div>
                </div>
            </div>
        </div>
    );
}
