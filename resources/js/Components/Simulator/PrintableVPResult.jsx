import React from "react";
import { Button } from "@headlessui/react";
import CustomTable from "./CustomTable";

const PrintableVPResult = React.forwardRef((props, ref) => {

    const { formData } = props;

    return (
        <div
            ref={ref}
            className="pt-32 px-40 bg-gradient-to-br from-lf-blue to-lf-light-blue"
        >
            <section className="flex justify-center">
                <div className="w-full flex justify-between items-center">
                    <span className="uppercase font-black text-5xl text-white">
                        RESULTADOS DA SIMULAÇÃO
                    </span>
                </div>
            </section>

            <section className="mb-18">
                <span className="uppercase text-1xl text-white">
                    SEGURO DE VIDA HABITAÇÃO
                </span>
            </section>

            <section className="mt-8 w-full flex uppercase">
                <div className="w-1/2 p-2 pl-0 ">
                    <div className="p-8 bg-white rounded-3xl text-lf-blue">
                        <p>
                            <b>1º PESSOA</b>
                        </p>
                        <p>
                            <small>
                                data de nascimento da 1º pessoa segura
                            </small>
                        </p>
                        <br />
                        <p>
                            <b>2º PESSOA</b>
                        </p>
                        <p>
                            <small>
                                data de nascimento da 2º pessoa segura
                            </small>
                        </p>
                    </div>
                    <div className="p-8 mt-8 bg-white rounded-3xl text-lf-blue">
                        <p>
                            <b>COBERTURAS</b>
                        </p>
                        {[
                            "Morte",
                            "Morte por acidente",
                            "Filhos menos a cargo",
                            "Invalidez Absoluta Definitiva",
                            "Invalidez Total e Permantente 60%",
                        ].map((item) => {
                            return (
                                <p key={item}>
                                    <small>{item}</small>
                                </p>
                            );
                        })}
                    </div>
                </div>
                <div className="w-1/2 p-2 pr-0 ">
                    <div className="p-8 bg-white rounded-3xl text-lf-blue">
                        <p>
                            <b>DATA DO INÍCIO DO CONTRATO</b>
                        </p>
                        <p>
                            <small>10/12/2025</small>
                        </p>
                        <br />
                        <p>
                            <b>FORMA DE PAGAMENTO</b>
                        </p>
                        <p>
                            <small>{formData.paymentOption}</small>
                        </p>
                    </div>
                    <div className="mt-44 text-end">
                        <Button className="bg-lf-orange hover:bg-white hover:text-lf-blue text-white p-4 text-1xl font-bold pl-12 pr-12 rounded-full">
                            PRÊMIO POR MÊS
                        </Button>
                    </div>
                </div>
            </section>
            <CustomTable
                columns={["Anos", "Capital", "Prêmio total mensal"]}
                rows={[
                    [1, "200.000,00", "88,00"],
                    [2, "200.000,00", "88,00"],
                ]}
            />

            <section className="flex mt-8 pl-4 justify-center">
                <div className="w-full flex justify-between items-center">
                    <span className="uppercase font-black text-5xl text-white">
                        DESCONTOS
                    </span>
                </div>
            </section>

            <section className="mb-18 pl-4">
                <span className="uppercase text-1xl text-white">REAL VIDA</span>
            </section>

            <CustomTable
                columns={[
                    "OPÇÕES DISPONÍVEIS",
                    "PRÉMIO TOTAL FRACIONADO",
                    "DESCONTO",
                ]}
                rows={[
                    ["CASO SUBSCREVA 3 TIPOS DE PRODUTOS", "15,37 €", "7,50 €"],
                    [
                        "CASO SUBSCREVA 4 TIPOS DE PRODUTOS",
                        "22,37 €",
                        "12,50 €",
                    ],
                ]}
            />
        </div>
    );
});

export default PrintableVPResult;
