import React from "react";
import { FaCheck, FaPlus, FaSortDown } from "react-icons/fa";
import Checkbox from "@/Components/Checkbox";
import { Button } from "@headlessui/react";

const CardResult = ({ name, mandatory, optional, optional2, simple }) => {
    return (
        <div className="p-2">
            <div className="bg-lf-orange rounded-3xl">
                <div className="p-4 pl-6 relative">
                    <div className="flex justify-between">
                        <div className="flex flex-col space-y-2">
                            <p className="text-2xl uppercase">
                                <b>{name}</b>
                            </p>
                            <p>
                                <small className="cursor-pointer text-xs  bg-white p-2 rounded-full text-lf-blue">
                                    Saiba mais
                                </small>
                            </p>
                        </div>

                        <div className="flex flex-col space-y-2">
                            <span className="font-bold text-lf-blue bg-white p-1 px-2 text-lg rounded-lg">
                                <b>20,23 €</b>
                            </span>
                            <div className=" cursor-pointer text-white flex justify-end text-xs rounded-full">
                                MENSAL <FaSortDown />
                            </div>
                        </div>
                    </div>
                </div>
                <div className="bg-white p-6 text-lf-blue rounded-3xl">
                    {mandatory.map((item, i) => {
                        return (
                            <div
                                key={i}
                                className="flex justify-between space-x-10 border-b-2 p-2 border-lf-blue"
                            >
                                <span className="font-light abs">
                                    {item.l}
                                </span>
                                <span className="font-bold whitespace-nowrap">{item.r}</span>
                            </div>
                        );
                    })}
                    <div className="w-full pb-4 mt-4">
                        <div className="bg-lf-blue text-white p-4 text-sm font-bold rounded-full w-1/4 text-center">
                            Opcionais
                        </div>
                    </div>
                    <div className="bg-lf-blue p-4 text-lf-blue rounded-3xl">
                        <div className="uppercase text-lf-orange">
                            <span>Ambulatório</span>
                        </div>
                        <div className="w-full uppercase text-white ">
                            {optional.map((item, i) => {
                                return (
                                    <div
                                        key={i}
                                        className="p-2 pl-8 pr-0 relative"
                                    >
                                        <Checkbox className="left-0 top-4 absolute bg-gray-100 p-3 checked:bg-lf-orange text-lf-orange focus:ring-lf-orange"></Checkbox>
                                        <p
                                            className={`font-light pt-1 ${
                                                !item.r && "pt-3"
                                            }`}
                                        >
                                            {item.l}
                                        </p>
                                        <p
                                            style={{
                                                fontSize: 10,
                                            }}
                                        >
                                            {item.r}
                                        </p>
                                    </div>
                                );
                            })}
                        </div>

                        <div className="uppercase text-lf-orange">
                            <span>Estomatologia / Rede Dentária</span>
                        </div>
                        <div className="w-full uppercase text-white ">
                            {optional2.map((item, i) => {
                                return (
                                    <div
                                        key={i}
                                        className="p-2 pl-8 pr-0 relative"
                                    >
                                        <Checkbox className="left-0 top-4 absolute bg-gray-100 p-3 checked:bg-lf-orange text-lf-orange focus:ring-lf-orange"></Checkbox>
                                        <p
                                            className={`font-light pt-1 ${
                                                !item.r && "pt-3"
                                            }`}
                                        >
                                            {item.l}
                                        </p>
                                        <p
                                            style={{
                                                fontSize: 10,
                                            }}
                                        >
                                            {item.r}
                                        </p>
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
};

export default function SimulatorHealthResult() {
    const simple = {
        mandatory: [
            { l: "Hospitalização", r: "20.000 €" },
            { l: "Acesso à rede", r: "Sem limite" },
            { l: "Médico Online", r: "Sem limite" },
            { l: "Médico ao Domicílio", r: "Sem limite" },
            { l: "MindCare", r: "Sem limite" },
            { l: "Nutrição Online", r: "Sem limite" },
            { l: "Criopreservação", r: "Sem limite" },
        ],
        optional: [
            { l: "Capital Ambulatório", r: "1.000€" },
            {
                l: "Ambulatório Consultas",
                r: "8 Consultas, 2 Exames e 2 Análises por Ano",
            },
            { l: "Morte por Acidente", r: "25.000€" },
            { l: "Ambulatório em Caso de Acidente", r: "2.500 €" },
            { l: "Segunda Opnião Médica Internacional", r: "Sem limite" },
            { l: "Acesso à Rede Ibérica", r: "Sem limite" },
            { l: "Acesso à Rede Bem-Estar", r: "Sem limite" },
            { l: "Programa de Acompanhamento do Doentes", r: "Sem limite" },
        ],
        optional2: [
            { l: "Acesso à Rede Dentinet", r: "Sem limite" },
            { l: "Estomatologia Capital", r: "250€" },
            { l: "Estomatologia Capital ", r: "500€" },
        ],
        benefit: [
            { l: "Hospitalização", r: "0%" },
            { l: "CO-pagamento (por sinistro)", r: "10% (min €200, máx €500)" },
            { l: "Parto", r: "(incluído na hospitalização)" },
            { l: "Médico ao Domíncilio", r: <FaCheck /> },
            {
                l: "Envio de Médico ao Domicilio em caso de urgencia",
                r: "15.00 €",
            },
            { l: "Co-Pagamento (Por sinistro)", r: "0%" },
            {
                l: "Envio de um profissional de enfermagem ao Dominílio",
                r: "15.00 €",
            },
            { l: "Co-Pagamento (por sinistro)", r: "10.00 € hora/serviço" },
            { l: "Ambulatório", r: "0%" },
            { l: "Consultas", r: "17.50%" },
            { l: "Consultas Ao Domicílio", r: "37.50%" },
            { l: "Tratamento e Exames de Diagnóstico", r: "15.00%" },
        ],
    };

    const complete = {
        mandatory: [
            { l: "Hospitalização", r: "50.000 €" },
            { l: "Parto", r: "Incl. na Hospitalização" },
            { l: "Acesso à rede", r: "Sem limite" },
            { l: "Médico Online", r: "Sem limite" },
            { l: "Médico ao Domicílio", r: "Sem limite" },
            { l: "MindCare", r: "Sem limite" },
            { l: "Nutrição Online", r: "Sem limite" },
            { l: "Criopreservação", r: "Sem limite" },
        ],
        optional: [
            { l: "Capital Ambulatório", r: "1.000€" },
            { l: "Capital Ambulatório", r: "2.000€" },
            {
                l: "Ambulatório Consultas",
                r: "8 Consultas, 2 Exames e 2 Análises por Ano",
            },
            { l: "Morte por Acidente", r: "25.000€" },
            { l: "Ambulatório em Caso de Acidente", r: "2.500 €" },
            {
                l: "Reforço de capital de Ambulatório por Doenças Graves5",
                r: "1.000€",
            },
            {
                l: "Reforço de capital de Hospitalização por Doenças Graves",
                r: "25.000€",
            },
            { l: "Segunda Opnião Médica Internacional", r: "Sem limite" },
            { l: "Acesso à Rede Ibérica", r: "Sem limite" },
            { l: "Acesso à Rede Bem-Estar", r: "Sem limite" },
            { l: "Programa de Acompanhamento do Doentes", r: "Sem limite" },
        ],
        optional2: [
            { l: "Acesso à Rede Dentinet", r: "Sem limite" },
            { l: "Estomatologia Capital", r: "250€" },
            { l: "Estomatologia Capital ", r: "500€" },
        ],
    };

    const total = {
        mandatory: [
            { l: "Hospitalização", r: "100.000 €" },
            { l: "Parto", r: "Incl. na Hospitalização" },
            { l: "Acesso à rede", r: "Sem limite" },
            { l: "Médico Online", r: "Sem limite" },
            { l: "Médico ao Domicílio", r: "Sem limite" },
            { l: "Ambulatório", r: "3.000€" },
            { l: "Morte por Acidente", r: "25.000€" },
            {
                l: "Reforço de Capital de Ambulatório por Doenças Graves",
                r: "1.500 €",
            },
            {
                l: "Reforço de Capital de Hospitalização por Doenças Graves",
                r: "50.000 €",
            },
            { l: "Segunda Opnião Médica Internacional", r: "Sem limite" },
            { l: "Acesso à Rede Ibérica", r: "Sem limite" },
            { l: "Acesso à Rede Bem-Estar", r: "Sem limite" },
            { l: "Programa de Acompanhamento de Doentes", r: "Sem limite" },
            { l: "MindCare", r: "Sem limite" },
            { l: "Nutrição Online", r: "Sem limite" },
            { l: "Criopreservação", r: "Sem limite" },
        ],
        optional: [],
        optional2: [
            { l: "Acesso à Rede Dentinet", r: "Sem limite" },
            { l: "Estomatologia Capital", r: "250€" },
            { l: "Estomatologia Capital", r: "500€" },
        ],
    };

    return (
        <>
            <section className="pt-32 pb-12 px-20 bg-gradient-to-br from-lf-blue to-lf-light-blue">
                <section className="flex justify-center">
                    <div className="w-full text-center">
                        <span className="uppercase font-black text-5xl text-white">
                            RESULTADOS DA SIMULAÇÃO
                        </span>
                    </div>
                </section>
                <section className="mb-18 mt-2 uppercase text-center text-lf-orange text-1xl">
                    SEGURO DE saúde para <b>1 pessoa</b>
                </section>
                <section className="text-white p-4 mt-4 w-full">
                    <div className="grid mb-4 grid-cols-3 gap-1 font-bold">
                        <CardResult
                            name="Simples"
                            mandatory={simple.mandatory}
                            optional={simple.optional}
                            optional2={simple.optional2}
                            simple={simple}
                        />

                        <CardResult
                            name="Completo"
                            mandatory={complete.mandatory}
                            optional={complete.optional}
                            optional2={complete.optional2}
                            simple={simple}
                        />

                        <CardResult
                            name="TOTAL"
                            mandatory={total.mandatory}
                            optional={total.optional}
                            optional2={total.optional2}
                            simple={simple}
                        />
                    </div>
                </section>
                <div className="w-full pb-8 text-center uppercase">
                    <Button
                        onClick={() => {}}
                        className="m-8 bg-lf-orange text-white p-4 text-lg font-bold pl-12 pr-12 rounded-full"
                    >
                        IMPRIMIR
                    </Button>
                    <Button
                        onClick={() => {}}
                        className="m-8 bg-lf-orange text-white p-4 text-lg font-bold pl-12 pr-12 rounded-full"
                    >
                        Nova Simulação
                    </Button>
                </div>
            </section>

            <section className="pt-12 pb-12 px-20 bg-gradient-to-br from-gray-100 to-gray-200">
                <div className="text-lf-blue p-4 mt-4 w-full">
                    <div className="grid mb-4 grid-cols-3 gap-1 font-bold">
                        <div className="p-2 text-center">
                            <p className="pb-4 text-4xl">
                                <b>SIMPLES</b>
                            </p>
                            <p>
                                <span className="font-bold text-lf-blue bg-white p-1 px-2 text-lg rounded-lg">
                                    <b>10,23 €</b>
                                </span>
                            </p>
                            <p>
                                <small className="cursor-pointer text-xs font-light">
                                    Na rede Fora da Rede
                                </small>
                            </p>
                            <div className="bg-white mt-8 p-6 text-lf-blue rounded-3xl">
                                {simple.benefit.map((item, i) => {
                                    return (
                                        <div key={i} className="w-full pb-4">
                                            <p className="font-bold text-2xl">
                                                {item.l}
                                            </p>
                                            <p className="font-light flex justify-center">
                                                {item.r}
                                            </p>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                        <div className="p-2 text-center">
                            <p className="pb-4 text-4xl">
                                <b>COMPLETO</b>
                            </p>
                            <p>
                                <span className="font-bold text-lf-blue bg-white p-1 px-2 text-lg rounded-lg">
                                    <b>20,23 €</b>
                                </span>
                            </p>
                            <p>
                                <small className="cursor-pointer text-xs font-light">
                                    Na rede Fora da Rede
                                </small>
                            </p>
                            <div className="bg-white mt-8 p-6 text-lf-blue rounded-3xl">
                                {simple.benefit.map((item, i) => {
                                    return (
                                        <div key={i} className="w-full pb-4">
                                            <p className="font-bold text-2xl">
                                                {item.l}
                                            </p>
                                            <p className="font-light flex justify-center">
                                                {item.r}
                                            </p>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                        <div className="p-2 text-center">
                            <p className="pb-4 text-4xl">
                                <b>TOTAL</b>
                            </p>
                            <p>
                                <span className="font-bold text-lf-blue bg-white p-1 px-2 text-lg rounded-lg">
                                    <b>76,23 €</b>
                                </span>
                            </p>
                            <p>
                                <small className="cursor-pointer text-xs font-light">
                                    Na rede Fora da Rede
                                </small>
                            </p>
                            <div className="bg-white mt-8 p-6 text-lf-blue rounded-3xl">
                                {simple.benefit.map((item, i) => {
                                    return (
                                        <div key={i} className="w-full pb-4">
                                            <p className="font-bold text-2xl">
                                                {item.l}
                                            </p>
                                            <p className="font-light flex justify-center">
                                                {item.r}
                                            </p>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </>
    );
}
