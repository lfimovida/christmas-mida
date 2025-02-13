import { useState } from "react";
import { FaCheck, FaPlus, FaSortDown } from "react-icons/fa";

import TextInput from "@/Components/TextInput";
import Checkbox from "@/Components/Checkbox";
import { Button } from "@headlessui/react";
import { IoChevronDown } from "react-icons/io5";
import GuestLayout from "@/Layouts/GuestLayout";
import TextInput2 from "./TextInput2";

export default function SimulatorHealth({ familyRelationships }) {
    console.log(familyRelationships);
    const [capitalAtualizado, setCapitalAtualizado] = useState("Débito Direto");
    const [isResult, setIsResult] = useState(false);

    const single = {
        options: [
            { l: "Hospitalização", r: "20.000 €" },
            { l: "Acesso à rede", r: "Sem limite" },
            { l: "Médico Online", r: "Sem limite" },
            { l: "Médico a Domicílio", r: "Sem limite" },
        ],
        ambulatorio: [
            { l: "Ambulatório Capital", r: "1.000 €" },
            {
                l: "Ambulatório Consultas",
                r: "8 Consultas, 2 Exames e 2 Análises por Ano",
            },
            { l: "Morte por Acidente", r: "" },
            { l: "Ambulatório em Caso de Acidente", r: "25.000 €" },
            { l: "Segunda Opnião Médica Internacional", r: "2.500 €" },
            { l: "Acesso à Rede Ibérica", r: "Sem limite" },
            { l: "Acesso à Rede Bem-Estar", r: "Sem limite" },
            { l: "Programa de Acompanhamento do Doentes", r: "Sem limite" },
        ],
        ambulatorio2: [
            { l: "Acesso à Rede Dentinet", r: "Sem limite" },
            { l: "Capital Estomatologia", r: "240 € 500 €" },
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

    const completeOptions = [
        { l: "Hospitalização", r: "100.000 €" },
        { l: "Parto", r: "Incluído na Hospitalização" },
        { l: "Acesso à rede", r: "Sem limite" },
        { l: "Médico Online", r: "Sem limite" },
        { l: "Médico a Domicílio", r: "Sem limite" },
    ];

    const totalOptions = [
        { l: "Hospitalização", r: "100.000 €" },
        { l: "Parto", r: "Incluído na Hospitalização" },
        { l: "Acesso à rede", r: "Sem limite" },
        { l: "Médico Online", r: "Sem limite" },
        { l: "Médico a Domicílio", r: "Sem limite" },
        { l: "Amblutatório Capital", r: "3.000 €" },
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
        { l: "Morte por Acidente", r: "25.000 €" },
    ];

    return (
        <>
            <GuestLayout title="SIMULADOR">
                <div className="pt-12 px-40">
                    <section className="flex justify-center">
                        <div className="w-full flex justify-between items-center">
                            <span className="uppercase font-black text-5xl text-lf-blue">
                                SIMULADOR
                            </span>
                        </div>
                    </section>
                    <section className="mb-12">
                        <span className="uppercase text-1xl text-lf-orange">
                            SEGURO DE SAÚDE
                        </span>
                    </section>

                    <div className="w-1/5">
                        <span className="uppercase text-lf-blue font-semibold">
                            Nif do Tomador
                        </span>
                        <TextInput
                            className={` bg-white text-lf-blue p-4 uppercase font-semibold placeholder:font-light placeholder:text-lf-blue text-center mb-10`}
                        ></TextInput>
                    </div>

                    <div className="w-full p-8 mb-8 bg-white rounded-3xl">
                        <div className="p-4 pb-2 uppercase text-lf-blue">
                            <div>
                                <Checkbox className="bg-gray-100 p-3 checked:bg-lf-blue"></Checkbox>
                                <span className="p-4">
                                    O Tomador é uma pessoa segura
                                </span>
                            </div>
                            <div className="pl-8 w-1/2 rounded-3xl">
                                <TextInput
                                    className={`text-center font-semibold bg-gray-100 text-lf-blue p-4 uppercase placeholder:text-lf-blue placeholder:font-light`}
                                    placeholder={"IDADE"}
                                ></TextInput>
                            </div>
                        </div>
                        <div className="p-4 mt-2 pb-2 uppercase text-lf-blue">
                            <div>
                                <Checkbox className="bg-gray-100 p-3 checked:bg-lf-blue"></Checkbox>
                                <span className="p-4">
                                    Adicione o seu agregado familiar e beneficie
                                    de descontos
                                </span>
                            </div>
                        </div>

                        <div className="w-full flex bg-white rounded-3xl">
                            <div className="pl-8 w-1/2 relative rounded-3xl">
                                <TextInput
                                    className={`text-center font-semibold bg-gray-100 text-lf-blue p-4 uppercase placeholder:text-lf-blue placeholder:font-light`}
                                    placeholder={"IDADE"}
                                ></TextInput>
                            </div>
                            <div className="pl-8 w-1/2 relative rounded-3xl">
                                <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-orange font-bold">
                                    <IoChevronDown />
                                </span>
                                <TextInput
                                    className={`text-center font-semibold bg-gray-100 text-lf-blue p-4 uppercase placeholder:text-lf-blue placeholder:font-light`}
                                    placeholder={"100% (100.000,00 €)"}
                                ></TextInput>
                            </div>
                        </div>
                    </div>

                    <div className="w-full pb-8 text-center">
                        <Button
                            onClick={() => {
                                setIsResult(true);
                            }}
                            className="bg-lf-orange hover:bg-lf-blue text-white p-4 text-2xl font-bold pl-12 pr-12 rounded-full"
                        >
                            SIMULAR
                        </Button>
                    </div>
                </div>
                {isResult && (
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
                                <div className="p-2">
                                    <div className="bg-lf-orange rounded-3xl">
                                        <div className="p-4 pl-8 relative">
                                            <p className="text-2xl">
                                                <b>SIMPLES</b>
                                            </p>
                                            <p>
                                                <small className="cursor-pointer text-xs font-light">
                                                    Saiba mais
                                                </small>
                                            </p>
                                            <div className="absolute right-4 top-4 text-2xl font-bold text-lf-blue bg-white p-1 px-2 text-lg rounded-lg">
                                                <b>20,23 €</b>
                                            </div>
                                            <div className="absolute cursor-pointer flex right-4 top-12 text-2xl font-light text-white p-2 px-4 text-xs rounded-full">
                                                MENSAL <FaSortDown />
                                            </div>
                                        </div>
                                        <div className="bg-white p-6 text-lf-blue rounded-3xl">
                                            {single.options.map((item) => {
                                                return (
                                                    <div className="w-full relative border-b-2 p-2 border-lf-blue">
                                                        <div className="absolute right-2">
                                                            <span className="font-bold">
                                                                {item.r}
                                                            </span>
                                                        </div>
                                                        <span className="font-light">
                                                            {item.l}
                                                        </span>
                                                    </div>
                                                );
                                            })}
                                            <div className="w-full mt-4 mb-4 text-center">
                                                <Button className="bg-lf-blue hover:bg-white hover:text-lf-blue text-white p-4 text-sm font-bold pl-12 pr-12 rounded-full">
                                                    Opcionais
                                                </Button>
                                            </div>
                                            <div className="bg-lf-blue p-4 text-lf-blue rounded-3xl">
                                                <div className="uppercase text-lf-orange">
                                                    <span>Ambulatório</span>
                                                </div>
                                                <div className="w-full uppercase text-white ">
                                                    {single.ambulatorio.map(
                                                        (item) => {
                                                            return (
                                                                <div className="p-2 pl-8 pr-0 relative">
                                                                    <Checkbox className="left-0 top-4 absolute bg-gray-100 p-3 checked:bg-lf-orange text-lf-orange focus:ring-lf-orange"></Checkbox>
                                                                    <p
                                                                        className={`font-light pt-1 ${
                                                                            !item.r &&
                                                                            "pt-3"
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
                                                        }
                                                    )}
                                                </div>

                                                <div className="uppercase text-lf-orange">
                                                    <span>
                                                        Estomatologia / Rede
                                                        Dentária
                                                    </span>
                                                </div>
                                                <div className="w-full uppercase text-white ">
                                                    {single.ambulatorio2.map(
                                                        (item) => {
                                                            return (
                                                                <div className="p-2 pl-8 pr-0 relative">
                                                                    <Checkbox className="left-0 top-4 absolute bg-gray-100 p-3 checked:bg-lf-orange text-lf-orange focus:ring-lf-orange"></Checkbox>
                                                                    <p
                                                                        className={`font-light pt-1 ${
                                                                            !item.r &&
                                                                            "pt-3"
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
                                                        }
                                                    )}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div className="p-2">
                                    <div className="bg-lf-orange rounded-3xl">
                                        <div className="p-4 pl-6 relative">
                                            <p className="text-2xl">
                                                <b>COMPLETO</b>
                                            </p>
                                            <p>
                                                <small className="cursor-pointer text-xs font-light">
                                                    Saiba mais
                                                </small>
                                            </p>
                                            <div className="absolute right-4 top-4 text-2xl font-bold text-lf-blue bg-white p-1 px-2 text-lg rounded-lg">
                                                <b>20,23 €</b>
                                            </div>
                                            <div className="absolute cursor-pointer flex right-4 top-12 text-2xl font-light text-white p-2 px-4 text-xs rounded-full">
                                                MENSAL <FaSortDown />
                                            </div>
                                        </div>
                                        <div className="bg-white p-6 text-lf-blue rounded-3xl">
                                            {completeOptions.map((item) => {
                                                return (
                                                    <div className="w-full relative border-b-2 p-2 border-lf-blue">
                                                        <div className="absolute right-2">
                                                            <span className="font-bold">
                                                                {item.r}
                                                            </span>
                                                        </div>
                                                        <span className="font-light">
                                                            {item.l}
                                                        </span>
                                                    </div>
                                                );
                                            })}
                                            <div className="w-full pb-4 mt-4 text-center">
                                                <Button className="bg-lf-blue hover:bg-white hover:text-lf-blue text-white p-4 text-sm font-bold pl-12 pr-12 rounded-full">
                                                    Opcionais
                                                </Button>
                                            </div>
                                            <div className="bg-lf-blue p-4 text-lf-blue rounded-3xl">
                                                <div className="uppercase text-lf-orange">
                                                    <span>Ambulatório</span>
                                                </div>
                                                <div className="w-full uppercase text-white ">
                                                    {single.ambulatorio.map(
                                                        (item) => {
                                                            return (
                                                                <div className="p-2 pl-8 pr-0 relative">
                                                                    <Checkbox className="left-0 top-4 absolute bg-gray-100 p-3 checked:bg-lf-orange text-lf-orange focus:ring-lf-orange"></Checkbox>
                                                                    <p
                                                                        className={`font-light pt-1 ${
                                                                            !item.r &&
                                                                            "pt-3"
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
                                                        }
                                                    )}
                                                </div>

                                                <div className="uppercase text-lf-orange">
                                                    <span>
                                                        Estomatologia / Rede
                                                        Dentária
                                                    </span>
                                                </div>
                                                <div className="w-full uppercase text-white ">
                                                    {single.ambulatorio2.map(
                                                        (item) => {
                                                            return (
                                                                <div className="p-2 pl-8 pr-0 relative">
                                                                    <Checkbox className="left-0 top-4 absolute bg-gray-100 p-3 checked:bg-lf-orange text-lf-orange focus:ring-lf-orange"></Checkbox>
                                                                    <p
                                                                        className={`font-light pt-1 ${
                                                                            !item.r &&
                                                                            "pt-3"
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
                                                        }
                                                    )}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div className="p-2">
                                    <div className="bg-lf-orange rounded-3xl">
                                        <div className="p-4 pl-6 relative">
                                            <p className="text-2xl">
                                                <b>TOTAL</b>
                                            </p>
                                            <p>
                                                <small className="cursor-pointer text-xs font-light">
                                                    Saiba mais
                                                </small>
                                            </p>
                                            <div className="absolute right-4 top-4 text-2xl font-bold text-lf-blue bg-white p-1 px-2 text-lg rounded-lg">
                                                <b>20,23 €</b>
                                            </div>
                                            <div className="absolute cursor-pointer flex right-4 top-12 text-2xl font-light text-white p-2 px-4 text-xs rounded-full">
                                                MENSAL <FaSortDown />
                                            </div>
                                        </div>
                                        <div className="bg-white p-6 text-lf-blue rounded-3xl">
                                            {totalOptions.map((item) => {
                                                return (
                                                    <div className="w-full relative border-b-2 p-2 border-lf-blue">
                                                        <div className="absolute right-2">
                                                            <span className="font-bold">
                                                                {item.r}
                                                            </span>
                                                        </div>
                                                        <span className="font-light">
                                                            {item.l}
                                                        </span>
                                                    </div>
                                                );
                                            })}
                                            <div className="w-full pb-4 mt-4 text-center">
                                                <Button className="bg-lf-blue hover:bg-white hover:text-lf-blue text-white p-4 text-sm font-bold pl-12 pr-12 rounded-full">
                                                    Opcionais
                                                </Button>
                                            </div>

                                            <div className="bg-lf-blue p-4 text-lf-blue rounded-3xl">
                                                <div className="uppercase text-lf-orange">
                                                    <span>
                                                        Estomatologia / Rede
                                                        Dentária
                                                    </span>
                                                </div>
                                                <div className="w-full uppercase text-white ">
                                                    {single.ambulatorio2.map(
                                                        (item) => {
                                                            return (
                                                                <div className="p-2 pl-8 pr-0 relative">
                                                                    <Checkbox className="left-0 top-4 absolute bg-gray-100 p-3 checked:bg-lf-orange text-lf-orange focus:ring-lf-orange"></Checkbox>
                                                                    <p
                                                                        className={`font-light pt-1 ${
                                                                            !item.r &&
                                                                            "pt-3"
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
                                                        }
                                                    )}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div className="bg-lf-orange rounded-3xl">
                                <div className="p-6 pl-16 relative">
                                    <div className="text-2xl font-bold">
                                        <b>DESCONTO REAL VIDA</b>{" "}
                                        <span className="relative">
                                            <FaPlus className="absolute top-1 left-2" />
                                        </span>
                                    </div>
                                </div>
                                <div className="bg-white pl-16 pr-16 p-6 text-lf-blue rounded-3xl">
                                    <table className="table-auto w-full text-center border-collapse">
                                        <thead>
                                            <tr>
                                                <th className="px-4 py-2 text-left">
                                                    {" "}
                                                </th>
                                                <th className="px-4 py-2 text-orange-500">
                                                    SIMPLES
                                                </th>
                                                <th className="px-4 py-2 text-orange-500">
                                                    COMPLETO
                                                </th>
                                                <th className="px-4 py-2 text-orange-500">
                                                    TOTAL
                                                </th>
                                                <th className="px-4 py-2 text-orange-500">
                                                    DESCONTO
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr className="text-lf-blue">
                                                <td className="px-4 py-2 text-left">
                                                    Caso subscreva 2 tipos de
                                                    produtos
                                                </td>
                                                <td className="px-4 py-2 font-bold">
                                                    9,56 €
                                                </td>
                                                <td className="px-4 py-2 font-bold">
                                                    25,58 €
                                                </td>
                                                <td className="px-4 py-2 font-bold">
                                                    73,06 €
                                                </td>
                                                <td className="px-4 py-2 font-bold">
                                                    9,56 €
                                                </td>
                                            </tr>
                                            <tr className="text-lf-blue">
                                                <td className="px-4 py-2 text-left">
                                                    Caso subscreva 3 tipos de
                                                    produtos
                                                </td>
                                                <td className="px-4 py-2 font-bold">
                                                    9,31 €
                                                </td>
                                                <td className="px-4 py-2 font-bold">
                                                    24,91 €
                                                </td>
                                                <td className="px-4 py-2 font-bold">
                                                    71,14 €
                                                </td>
                                                <td className="px-4 py-2 font-bold">
                                                    9,31 €
                                                </td>
                                            </tr>
                                            <tr className="text-lf-blue">
                                                <td className="px-4 py-2 text-left">
                                                    Caso subscreva 4 tipos de
                                                    produtos
                                                </td>
                                                <td className="px-4 py-2 font-bold">
                                                    9,06 €
                                                </td>
                                                <td className="px-4 py-2 font-bold">
                                                    24,24 €
                                                </td>
                                                <td className="px-4 py-2 font-bold">
                                                    69,21 €
                                                </td>
                                                <td className="px-4 py-2 font-bold">
                                                    9,06 €
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </section>
                        <div className="text-center text-blue-100">
                            <div className="p-6 pl-16 relative">
                                <div className="text-xs font-bold">
                                    Lorem Ipsum is simply dummy text of the
                                    printing and typesetting industry. Lorem
                                    Ipsum has been the industry's standard dummy
                                    text ever since the 1500s, when an unknown
                                    printer took a galley of type and scrambled
                                    it to make a type specimen book. It has
                                    survived not only five centuries, but also
                                    the leap into electronic typesetting,
                                    remaining essentially unchanged. It was
                                    popularised in the 1960s with the release of
                                    Letraset sheets containing Lorem Ipsum
                                    passages, and more recently with desktop
                                    publishing software like Aldus PageMaker
                                    including versions of Lorem Ipsum.
                                </div>
                            </div>
                        </div>
                        <div className="w-full pb-8 text-center uppercase">
                            <Button
                                onClick={() => {}}
                                className="m-8 bg-lf-orange hover:bg-white hover:text-lf-blue text-white p-4 text-lg font-bold pl-12 pr-12 rounded-full"
                            >
                                SIMULAR
                            </Button>
                            <Button
                                onClick={() => {}}
                                className="m-8 bg-lf-orange hover:bg-white hover:text-lf-blue text-white p-4 text-lg font-bold pl-12 pr-12 rounded-full"
                            >
                                IMPRIMIR
                            </Button>
                            <Button
                                onClick={() => {}}
                                className="m-8 bg-white hover:bg-lf-orange hover:text-white text-lf-blue p-4 text-lg font-bold pl-12 pr-12 rounded-full"
                            >
                                IMPRIMIR
                            </Button>
                            <Button
                                onClick={() => {}}
                                className="m-8 bg-lf-orange hover:bg-white hover:text-lf-blue text-white p-4 text-lg font-bold pl-12 pr-12 rounded-full"
                            >
                                Nova Simulação
                            </Button>
                        </div>
                    </section>
                )}
                {isResult && (
                    <section className="pt-12 pb-12 px-20 bg-gradient-to-br from-gray-100 to-gray-200">
                        <div className="text-lf-blue p-4 mt-4 w-full">
                            <div className="grid mb-4 grid-cols-3 gap-1 font-bold">
                                <div className="p-2 text-center">
                                    <p className="pb-4 text-4xl">
                                        <b>SIMPLES</b>
                                    </p>
                                    <p>
                                        <span className="text-2xl font-bold text-lf-blue bg-white p-1 px-2 text-lg rounded-lg">
                                            <b>10,23 €</b>
                                        </span>
                                    </p>
                                    <p>
                                        <small className="cursor-pointer text-xs font-light">
                                            Na rede Fora da Rede
                                        </small>
                                    </p>
                                    <div className="bg-white mt-8 p-6 text-lf-blue rounded-3xl">
                                        {single.benefit.map((item) => {
                                            return (
                                                <div className="w-full pb-4">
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
                                        <span className="text-2xl font-bold text-lf-blue bg-white p-1 px-2 text-lg rounded-lg">
                                            <b>20,23 €</b>
                                        </span>
                                    </p>
                                    <p>
                                        <small className="cursor-pointer text-xs font-light">
                                            Na rede Fora da Rede
                                        </small>
                                    </p>
                                    <div className="bg-white mt-8 p-6 text-lf-blue rounded-3xl">
                                        {single.benefit.map((item) => {
                                            return (
                                                <div className="w-full pb-4">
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
                                        <span className="text-2xl font-bold text-lf-blue bg-white p-1 px-2 text-lg rounded-lg">
                                            <b>76,23 €</b>
                                        </span>
                                    </p>
                                    <p>
                                        <small className="cursor-pointer text-xs font-light">
                                            Na rede Fora da Rede
                                        </small>
                                    </p>
                                    <div className="bg-white mt-8 p-6 text-lf-blue rounded-3xl">
                                        {single.benefit.map((item) => {
                                            return (
                                                <div className="w-full pb-4">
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
                )}
            </GuestLayout>
        </>
    );
}
