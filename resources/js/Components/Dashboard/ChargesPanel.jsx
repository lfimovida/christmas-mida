import React from "react";
import MonthSelect from "@/Components/Dashboard/MonthSelect";
import CardObjective from "@/Components/Dashboard/CardObjective";
import CardSingle from "./CardSingle";

export default function ChargesPanel({ resultados }) {
    console.log(resultados)
    const apolices_recibo_cobranca = resultados?.apolices_recibo_cobranca || [];
    const apolices_anulacao = resultados?.apolices_anulacao || [];
    const recibos_cobrados = resultados?.recibos_cobrados || [];
    const recibos_anulados = resultados?.recibos_anulados || [];

    return (
        <div className="py-4 px-10 pt-10 mb-4 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-8">
            <div className="flex justify-between space-x-8">
                <div className="w-1/2">
                    <div className="flex justify-between items-center mb-4">
                        <span className="font-black text-xl text-lf-blue">
                            Apólices com recibos em cobranças
                        </span>
                        <MonthSelect />
                    </div>
                    <div className="relative flex items-center w-full h-36 space-x-4">
                        {apolices_recibo_cobranca.map((item, index) => (
                            <CardSingle
                                key={index}
                                title={item.label}
                                value={item.value}
                            />
                        ))}
                    </div>
                </div>
                <div className="w-1/2">
                    <div className="flex justify-between items-center mb-4">
                        <span className="font-black text-xl text-lf-blue">
                            Apólices em processo de anulação
                        </span>
                        <MonthSelect />
                    </div>
                    <div className="relative flex items-center w-full h-36 space-x-4">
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
            {/* Emissões na Real Vida Seguros */}
            <div className="flex justify-between space-x-8">
                <div className="w-1/2">
                    <div className="flex justify-between items-center mb-4">
                        <span className="font-black text-xl text-lf-orange ">
                            Recibos cobrados
                        </span>
                        <MonthSelect />
                    </div>
                    <div className="relative flex items-center w-full h-36 space-x-4">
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

                <div className="w-1/2">
                    <div className="flex justify-between items-center mb-4">
                        <span className="font-black text-xl text-lf-orange ">
                            Recibos Anulados
                        </span>
                        <MonthSelect />
                    </div>
                    <div className="relative flex items-center w-full h-36 space-x-4">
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
