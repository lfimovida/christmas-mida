import { Link } from "@inertiajs/react";
import { useState } from "react";
import { AiOutlineMenu } from "react-icons/ai";
import { FaUser } from "react-icons/fa";
import { VscSearch } from "react-icons/vsc";

import ApplicationLogo from "@/Components/ApplicationLogo";
import NewsContainer from "@/Components/NewsContainer";
import Dropdown from "@/Components/Dropdown";
import ButtonStyle1 from "@/Components/Simulator/ButtonStyle1";
import TextInput from "@/Components/TextInput";
import { BiChevronDown } from "react-icons/bi";
import Checkbox from "@/Components/Checkbox";
import { Button } from "@headlessui/react";
import GuestLayout from "@/Layouts/GuestLayout";
import TextInput2 from "./TextInput2";

export default function SimulatorVH({ }) {

    const [numPessoas, setNumPessoas] = useState(1);
    const [capitalAtualizado, setCapitalAtualizado] = useState(true);
    const [campanha, setCampanha] = useState();
    const [isResult, setIsResult] = useState(false);

    return (
        <>
            <GuestLayout title="Simulador">
                <div className="pt-12 px-40">
                    <section className="flex justify-center">
                        <div className="w-full flex justify-between items-center">
                            <span className="uppercase font-black text-5xl text-lf-blue">
                                SIMULADOR
                            </span>
                            <TextInput
                                className={`bg-white text-lf-blue p-4 uppercase font-semibold placeholder:font-light placeholder:text-lf-blue text-center`}
                                placeholder={"NIF DO TOMADOR"}
                            ></TextInput>
                        </div>
                    </section>
                    <section className="mb-8">
                        <span className="uppercase text-1xl text-lf-orange">
                            SEGURO DE VIDA HABITAÇÃO
                        </span>
                    </section>
                    <section className="mb-8 pt-8">
                        <span className="uppercase text-1xl font-bold text-lf-blue">
                            SELECIONE O NÚMERO DE PESSOAS SEGURAS
                            <ButtonStyle1
                                click={(ref) => {
                                    setNumPessoas(ref);
                                }}
                                label="1 PESSOA"
                                value={1}
                                active={true}
                            ></ButtonStyle1>
                            <ButtonStyle1
                                click={(ref) => {
                                    setNumPessoas(ref);
                                }}
                                label="2 PESSOA"
                                value={2}
                                active={numPessoas == 2}
                            ></ButtonStyle1>
                        </span>
                    </section>
                    <div className="w-full flex p-8 mb-8 bg-white rounded-3xl">
                        <div className="w-1/2 p-4">
                            <p className="text-center">
                                <span className="cursor-pointer font-bold bg-lf-blue ml-4 text-white p-3 pl-8 pr-8 rounded-3xl">
                                    1 PESSOA SEGURA
                                </span>
                            </p>
                            <div className="bg-lf-blue p-4 mt-8 rounded-3xl">
                                <TextInput
                                    className={`bg-white text-lf-blue p-4 uppercase font-semibold placeholder:text-lf-blue placeholder:font-light`}
                                    placeholder={
                                        "Data de nascimento da 1º Pessoa Segura"
                                    }
                                ></TextInput>
                                <TextInput
                                    className={`bg-white text-lf-blue p-4 mt-4 uppercase font-semibold placeholder:text-lf-blue placeholder:font-light`}
                                    placeholder={"Nome da 1º Pessoa Segura"}
                                ></TextInput>
                            </div>
                        </div>
                        <div className="w-1/2 p-4">
                            <p className="text-center">
                                <span
                                    className={`cursor-pointer font-bold ml-4 ${
                                        numPessoas == 2
                                            ? "bg-lf-blue text-white"
                                            : "bg-gray-100 text-gray-400"
                                    }  ml-4 p-3 pl-8 pr-8 rounded-3xl`}
                                >
                                    2 PESSOA SEGURA
                                </span>
                            </p>
                            <div
                                className={`${
                                    numPessoas == 2
                                        ? "bg-lf-blue  text-white"
                                        : "bg-gray-100 text-gray-400"
                                } p-4 mt-8 rounded-3xl`}
                            >
                                <TextInput
                                    className={`bg-white text-lf-blue p-4 font-semibold uppercase placeholder:font-light ${
                                        numPessoas == 2
                                            ? "placeholder:text-lf-blue"
                                            : "placeholder:font-light placeholder:text-gray-300"
                                    }`}
                                    placeholder={
                                        "Data de nascimento da 2º Pessoa Segura"
                                    }
                                    disabled={numPessoas == 2 ? false : true}
                                ></TextInput>
                                <TextInput
                                    className={`bg-white text-lf-blue p-4 mt-4 font-semibold uppercase placeholder:font-light ${
                                        numPessoas == 2
                                            ? "placeholder:text-lf-blue"
                                            : "placeholder:font-light placeholder:text-gray-300"
                                    }`}
                                    placeholder={"Nome da 2º Pessoa Segura"}
                                    disabled={numPessoas == 2 ? false : true}
                                ></TextInput>
                            </div>
                        </div>
                    </div>
                    <div className="w-full flex p-8 bg-white rounded-3xl">
                        <div className="w-1/2 p-4">
                            <div className="w-full pb-2 uppercase text-lf-blue flex justify-between ">
                                <div>Atualização de Capitais</div>
                                <div className="space-x-2">
                                    {["SIM", "NÃO"].map((label, index) => {
                                        const isActive =
                                            (label === "SIM" &&
                                                capitalAtualizado) ||
                                            (label === "NÃO" &&
                                                !capitalAtualizado);
                                        return (
                                            <ButtonStyle1
                                                key={label}
                                                styleDefault={`bg-gray-200 ${
                                                    isActive
                                                        ? "bg-blue-500 text-white"
                                                        : "text-gray-700 text-lf-blue"
                                                }`}
                                                click={() =>
                                                    setCapitalAtualizado(
                                                        label === "SIM"
                                                    )
                                                }
                                                label={label}
                                                value={label === "SIM"}
                                                active={isActive}
                                            />
                                        );
                                    })}
                                </div>
                            </div>
                            <div className="w-full mt-4 pb-2 uppercase text-lf-blue flex justify-between ">
                                <div className="pt-4 pb-4">SPREAD</div>
                                <div className="w-3/4 relative">
                                    <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-bold font-bold">
                                        %
                                    </span>
                                    <TextInput
                                        className={`bg-gray-200 text-lf-blue font-semibold p-4 uppercase placeholder:text-lf-blue placeholder:font-light`}
                                        placeholder="0"
                                    ></TextInput>
                                </div>
                            </div>
                            <div className="w-full pb-2 uppercase text-lf-blue flex justify-between ">
                                <div className="pt-4 pb-4">EURIBOR</div>
                                <div className="w-3/4 relative">
                                    <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-bold font-bold">
                                        %
                                    </span>
                                    <TextInput
                                        className={`bg-gray-200 text-lf-blue p-4 uppercase font-semibold placeholder:font-light placeholder:text-lf-blue`}
                                        placeholder="0"
                                    ></TextInput>
                                </div>
                            </div>
                            <div className="w-full pb-2 uppercase text-lf-blue flex justify-between ">
                                <div className="pt-4 pb-4">
                                    CAPITAL EM DÍVIDA
                                </div>
                                <div className="w-2/4 relative">
                                    <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-bold font-bold">
                                        €
                                    </span>
                                    <TextInput
                                        className={`bg-gray-200 text-lf-blue p-4 uppercase font-semibold placeholder:font-light placeholder:text-lf-blue`}
                                        placeholder="0"
                                    ></TextInput>
                                </div>
                            </div>
                            <div className="w-full pb-2 uppercase text-lf-blue flex justify-between ">
                                <div className="pt-4 pb-4">FRACIONAMENTO</div>
                                <div className="w-2/4 relative">
                                    <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-orange font-bold">
                                        <BiChevronDown></BiChevronDown>
                                    </span>
                                    <TextInput
                                        className={`bg-gray-200 text-lf-blue p-4 uppercase font-semibold placeholder:font-light placeholder:text-lf-blue`}
                                    ></TextInput>
                                </div>
                            </div>
                            <div className="w-full pb-2 uppercase text-lf-blue flex justify-between ">
                                <div className="pt-4 pb-4">CAMPANHA</div>
                                <div className="w-2/4 relative">
                                    <span className="absolute right-8 top-2/4 transform -translate-y-2/4 text-lf-blue font-bold">
                                        %
                                    </span>
                                    <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-orange font-bold">
                                        <BiChevronDown></BiChevronDown>
                                    </span>
                                    <TextInput
                                        className={`bg-gray-200 text-lf-blue p-4 uppercase font-semibold placeholder:font-light placeholder:text-lf-blue`}
                                    ></TextInput>
                                </div>
                            </div>
                        </div>
                        <div className="w-1/2 p-4 pt-0">
                            <div className="w-full pb-2 uppercase text-lf-blue flex justify-between"></div>
                            <div className="w-full pb-2 uppercase text-lf-blue flex justify-between">
                                <div className="w-full relative">
                                    <TextInput
                                        className={`text-center bg-gray-200 text-lf-blue p-4 uppercase font-semibold placeholder:font-light placeholder:text-lf-blue`}
                                        placeholder="Data de ínicio do Contrato"
                                    ></TextInput>
                                </div>
                            </div>
                            <div className="w-full pb-2 uppercase text-lf-blue flex justify-between ">
                                <div className="pt-4 pb-4">
                                    PRAZO{" "}
                                    <span className="text-red-500">*</span>
                                </div>
                                <div className="w-3/4 relative">
                                    <span className="absolute right-8 top-2/4 transform -translate-y-2/4 text-lf-blue font-semibold lowercase">
                                        anos
                                    </span>
                                    <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-orange font-bold">
                                        <BiChevronDown></BiChevronDown>
                                    </span>
                                    <TextInput
                                        className={`bg-gray-200 text-lf-blue p-4 uppercase font-semibold placeholder:font-light placeholder:text-lf-blue`}
                                    ></TextInput>
                                </div>
                            </div>
                            <div className="w-full pb-2 uppercase text-lf-blue flex justify-between ">
                                <div className="pt-4 pb-4">
                                    PROJEÇÃO{" "}
                                    <span className="text-red-500">*</span>
                                </div>
                                <div className="w-3/4 relative">
                                    <span className="absolute right-8 top-2/4 transform -translate-y-2/4 text-lf-blue font-bold lowercase">
                                        anos
                                    </span>
                                    <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-orange font-bold">
                                        <BiChevronDown></BiChevronDown>
                                    </span>
                                    <TextInput
                                        className={`bg-gray-200 text-lf-blue p-4 uppercase font-semibold placeholder:font-light placeholder:text-lf-blue`}
                                    ></TextInput>
                                </div>
                            </div>
                            <div className="w-full pb-2 text-lf-blue flex justify-between ">
                                <div className="pt-4 pb-4">PROJEÇÃO</div>
                                <div className="w-3/4 relative">
                                    <div
                                        className={`text-white bg-lf-blue p-4 rounded-full text-center font-bold placeholder:text-lf-blue`}
                                    >
                                        Débito Direto
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div className="w-full uppercase flex p-2 pt-8 font-bold text-lf-blue rounded-3xl">
                        <p>Coberturas</p>
                    </div>
                    <div className="w-full flex">
                        <div className="w-1/2 p-2 pl-0 ">
                            <div className="p-8 bg-white rounded-3xl">
                                <div className="w-full mt-2 pb-2 uppercase text-lf-blue flex justify-between ">
                                    <div>
                                        <Checkbox className="bg-gray-100 p-3"></Checkbox>
                                        <span className="p-4">Morte</span>
                                    </div>
                                </div>
                                <div className="w-full mt-2 pb-2 uppercase text-lf-blue flex justify-between ">
                                    <div>
                                        <Checkbox className="bg-gray-100 p-3"></Checkbox>
                                        <span className="p-4">
                                            Morte por acidente (Oferta)
                                        </span>
                                    </div>
                                </div>
                                <div className="w-full mt-2 pb-2 uppercase text-lf-blue flex justify-between ">
                                    <div>
                                        <Checkbox className="bg-gray-100 p-3"></Checkbox>
                                        <span className="p-4">
                                            Filhos menores a cargo (Oferta)
                                        </span>
                                    </div>
                                </div>
                                <div className="w-full mt-2 pb-2 uppercase text-lf-blue flex justify-between ">
                                    <div>
                                        <Checkbox className="bg-gray-100 p-3"></Checkbox>
                                        <span className="p-4">
                                            Invalidez absoluta e definitiva
                                        </span>
                                    </div>
                                </div>
                                <div className="w-full mt-2 pb-2 uppercase text-lf-blue flex justify-between ">
                                    <div>
                                        <Checkbox className="bg-gray-100 p-3"></Checkbox>
                                        <span className="p-4">
                                            Invalidez total e permanente 60%
                                        </span>
                                    </div>
                                </div>
                                <div className="w-full mt-4 pb-2 uppercase text-lf-orange flex justify-between ">
                                    <div>
                                        <span>
                                            para uma maior proteção dos seus
                                            clientes aconselhamos que subscreva
                                            a invalidez total e permanente.
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div className="w-1/2 p-2 pr-0 pb-12">
                            <div className="p-8 bg-white rounded-3xl">
                                <div className="w-full mt-2 font-bold pb-2 uppercase text-lf-blue flex justify-between ">
                                    AGRAVAMENTOS
                                </div>
                                <div className="w-full mt-2 pb-2 uppercase text-lf-blue flex justify-between ">
                                    <div>
                                        <Checkbox className="bg-gray-100 p-3"></Checkbox>
                                        <span className="p-4">
                                            1º Pessoa Segura
                                        </span>
                                    </div>
                                </div>
                                <div className="w-full mt-2 pb-2 uppercase text-lf-blue flex justify-between ">
                                    <div>
                                        <Checkbox className="bg-gray-100 p-3"></Checkbox>
                                        <span className="p-4">
                                            2º Pessoa Segura
                                        </span>
                                    </div>
                                </div>
                            </div>
                            <div className="mt-28 text-end">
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
                    </div>
                </div>
                {isResult && (
                    <div className="pt-32 mt-8 pb-12 px-40 bg-gradient-to-br from-lf-blue to-lf-light-blue">
                        <section className="flex mt-8 pl-4 justify-center">
                            <div className="w-full flex justify-between items-center">
                                <span className="uppercase font-black text-5xl text-white">
                                    RESULTADOS DA SIMULAÇÃO
                                </span>
                            </div>
                        </section>

                        <section className="mb-18 pl-4">
                            <span className="uppercase text-1xl text-white">
                                SEGURO DE VIDA HABITAÇÃO
                            </span>
                        </section>
                        <section className="mt-8 w-full flex uppercase">
                            <div className="w-1/2 p-2 pl-0 ">
                                <div className="p-8 bg-white rounded-3xl text-lf-blue">
                                    <p>
                                        <b>NOME DA 1º PESSOA</b>
                                    </p>
                                    <p>
                                        <small>
                                            data de nascimento da 1º pessoa
                                            segura
                                        </small>
                                    </p>
                                    <br />
                                    <p>
                                        <b>NOME DA 1º PESSOA</b>
                                    </p>
                                    <p>
                                        <small>
                                            data de nascimento da 1º pessoa
                                            segura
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
                                        <b>PRAZO DO CONTRATO</b>
                                    </p>
                                    <p>
                                        <small>10 anos</small>
                                    </p>
                                </div>
                                <div className="mt-44 text-end">
                                    <Button className="bg-lf-orange hover:bg-white hover:text-lf-blue text-white p-4 text-1xl font-bold pl-12 pr-12 rounded-full">
                                        PRÊMIO POR MÊS
                                    </Button>
                                </div>
                            </div>
                        </section>
                        <section className="text-white p-4 mt-4 w-full uppercase">
                            <div className="grid mb-4 grid-cols-3 text-center gap-1 font-bold">
                                <div className="bg-lf-orange p-3">ANOS</div>
                                <div className="bg-lf-orange p-3">CAPITAL</div>
                                <div className="bg-lf-orange p-3">
                                    PRÊMIO TOTAL FRACIONADO
                                </div>
                            </div>
                            {Array.from({ length: 10 }, (_, i) => (
                                <div
                                    key={i}
                                    className="grid mb-1 grid-cols-3 text-center gap-1 font-bold text-lf-blue"
                                >
                                    <div className="bg-white p-3">{i + 1}</div>
                                    <div className="bg-white p-3">
                                        200.000,00 €
                                    </div>
                                    <div className="bg-white p-3">88,00 €</div>
                                </div>
                            ))}
                        </section>
                        <section className="flex mt-8 pl-4 justify-center">
                            <div className="w-full flex justify-between items-center">
                                <span className="uppercase font-black text-5xl text-white">
                                    DESCONTOS
                                </span>
                            </div>
                        </section>

                        <section className="mb-18 pl-4">
                            <span className="uppercase text-1xl text-white">
                                REAL VIDA
                            </span>
                        </section>

                        <section className="text-white p-4 mt-4 w-full uppercase">
                            <div className="grid mb-4 grid-cols-3 text-center gap-1 font-bold">
                                <div className="bg-lf-orange p-3">
                                    OPÇÕES DISPONÍVEIS
                                </div>
                                <div className="bg-lf-orange p-3">
                                    PRÉMIO TOTAL FRACIONADO
                                </div>
                                <div className="bg-lf-orange p-3">DESCONTO</div>
                            </div>
                            <div className="grid mb-1 grid-cols-3 text-center gap-1 font-bold text-lf-blue">
                                <div className="bg-white p-3">
                                    CASO SUBSCREVA 3 TIPOS DE PRODUTOS
                                    <span className="text-red-400">*</span>
                                </div>
                                <div className="bg-white p-3">15,37 €</div>
                                <div className="bg-white p-3">7,50 €</div>
                            </div>
                            <div className="grid mb-1 grid-cols-3 text-center gap-1 font-bold text-lf-blue">
                                <div className="bg-white p-3">
                                    CASO SUBSCREVA 4 TIPOS DE PRODUTOS
                                    <span className="text-red-400">*</span>
                                </div>
                                <div className="bg-white p-3">14,95 €</div>
                                <div className="bg-white p-3">11,50 €</div>
                            </div>
                        </section>
                        <div className="mt-4 text-center">
                            <Button className="bg-lf-orange hover:bg-white hover:text-lf-blue text-white p-4 text-1xl font-bold pl-12 pr-12 rounded-full">
                                IMPRIMIR SIMULAÇÃO
                            </Button>
                        </div>
                    </div>
                )}
            </GuestLayout>
        </>
    );
}
