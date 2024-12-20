import { Link } from "@inertiajs/react";
import { useState } from "react";
import { AiOutlineMenu } from "react-icons/ai";
import { FaSortDown, FaUser } from "react-icons/fa";
import { VscSearch } from "react-icons/vsc";

import ApplicationLogo from "@/Components/ApplicationLogo";
import NewsContainer from "@/Components/NewsContainer";
import Dropdown from "@/Components/Dropdown";
import ButtonStyle1 from "@/Components/Simulator/ButtonStyle1";
import TextInput from "@/Components/TextInput";
import { BiChevronDown, BiDownArrow } from "react-icons/bi";
import Checkbox from "@/Components/Checkbox";
import { Button } from "@headlessui/react";
import { IoChevronBack, IoChevronDown, IoChevronDownCircle, IoChevronDownCircleOutline, IoChevronDownOutline, IoChevronDownSharp } from "react-icons/io5";
import { IoMdDownload, IoMdPulse } from "react-icons/io";
import GuestLayout from "@/Layouts/GuestLayout";
import TextInput2 from "./TextInput2";
import { FaDownLong, FaUpDown } from "react-icons/fa6";

export default function SimulatorHealth({ }) {

    const [numPessoas, setNumPessoas] = useState(1);
    const [capitalAtualizado, setCapitalAtualizado] = useState('Débito Direto');
    const [nifTomador, setNifTomador] = useState(2);
    const [isResult, setIsResult] = useState(false);

    const singleOptions = [
        { l: 'Hospitalização', r: '20.000 €' },
        { l: 'Acesso à rede', r: 'Sem limite' },
        { l: 'Médico Online', r: 'Sem limite' },
        { l: 'Médico a Domicílio', r: 'Sem limite' },
    ]

    const completeOptions = [
        { l: 'Hospitalização', r: '100.000 €' },
        { l: 'Parto', r: 'Incluído na Hospitalização' },
        { l: 'Acesso à rede', r: 'Sem limite' },
        { l: 'Médico Online', r: 'Sem limite' },
        { l: 'Médico a Domicílio', r: 'Sem limite' },
    ]

    const totalOptions = [
        { l: 'Hospitalização', r: '100.000 €' },
        { l: 'Parto', r: 'Incluído na Hospitalização' },
        { l: 'Acesso à rede', r: 'Sem limite' },
        { l: 'Médico Online', r: 'Sem limite' },
        { l: 'Médico a Domicílio', r: 'Sem limite' },
    ]

    return (
        <>
            <GuestLayout title="SIMULADOR">
                <div className="pt-12 px-40">
                    <section className="flex justify-center">
                        <div className="w-full flex justify-between items-center">
                            <span className="uppercase font-black text-5xl text-lf-blue">
                                SIMULADOR
                            </span>
                            <TextInput2 placeholder={'NIF DO TOMADOR'} ></TextInput2>
                        </div>
                    </section>
                    <section className="mb-12">
                        <span className="uppercase text-1xl text-lf-orange">
                            SEGURO DE VIDA HABITAÇÃO
                        </span>
                    </section>
                    <div className="w-full p-8 mb-8 bg-white rounded-3xl">
                        <div className="p-4 mt-2 pb-2 uppercase text-lf-blue">
                            <div>
                                <Checkbox className="bg-gray-100 p-3 checked:bg-lf-blue"></Checkbox>
                                <span className="p-4">O Tomador é uma pessoa segura</span>
                            </div>
                            <div className="pl-8 w-1/2 rounded-3xl">
                                <TextInput className={`text-center bg-gray-100 text-gray-400 p-4 uppercase placeholder:text-lf-blue`} placeholder={'IDADE'} ></TextInput>
                            </div>
                        </div>
                        <div className="p-4 mt-2 pb-2 uppercase text-lf-blue">
                            <div>
                                <Checkbox className="bg-gray-100 p-3 checked:bg-lf-blue"></Checkbox>
                                <span className="p-4">Adicione o seu agregado familiar e beneficie de descontos</span>
                            </div>
                        </div>

                        <div className="w-full flex bg-white rounded-3xl">
                            <div className="pl-8 w-1/2 relative rounded-3xl">
                                <TextInput className={`text-center bg-gray-100 text-gray-400 p-4 uppercase placeholder:text-lf-blue`} placeholder={'IDADE'} ></TextInput>
                            </div>
                            <div className="pl-8 w-1/2 relative rounded-3xl">
                                <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-orange font-bold">
                                    <IoChevronDown />
                                </span>
                                <TextInput className={`text-left bg-gray-100 text-gray-400 p-4 uppercase placeholder:text-lf-blue`} placeholder={'100% (100.000,00 €)'} ></TextInput>
                            </div>
                        </div>
                    </div>

                    <div className="w-full pb-8 text-center">
                        <Button onClick={() => {
                            setIsResult(true)
                        }} className="bg-lf-orange hover:bg-lf-blue text-white p-4 text-2xl font-bold pl-12 pr-12 rounded-full">SIMULAR</Button>
                    </div>
                </div>
                {isResult && (
                    <div className="pt-32 pb-12 px-20 bg-gradient-to-br from-lf-blue to-lf-light-blue">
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
                                            <p className="text-2xl"><b>SIMPLES</b></p>
                                            <p><small className="cursor-pointer text-xs font-light">Saiba mais</small></p>
                                            <div className="absolute right-4 top-4 text-2xl font-bold text-lf-blue bg-white p-1 px-2 text-lg rounded-lg">
                                                <b>20,23 €</b>
                                            </div>
                                            <div className="absolute cursor-pointer flex right-4 top-12 text-2xl font-light text-white p-2 px-4 text-xs rounded-full">
                                                MENSAL <FaSortDown />
                                            </div>
                                        </div>
                                        <div className="bg-white p-8 text-lf-blue rounded-3xl">
                                            {singleOptions.map((item) => {
                                                return (
                                                    <div className="w-full relative border-b-2 p-2 border-lf-blue">
                                                        <div className="absolute right-2">
                                                            <span className="font-bold">{item.r}</span>
                                                        </div>
                                                        <span className="font-light">{item.l}</span>
                                                    </div>
                                                );
                                            })}
                                            <div className="w-full mt-4 text-center">
                                                <Button className="bg-lf-blue hover:bg-white hover:text-lf-blue text-white p-4 text-sm font-bold pl-12 pr-12 rounded-full">Opcionais</Button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div className="p-2">
                                    <div className="bg-lf-orange rounded-3xl">
                                        <div className="p-4 pl-8 relative">
                                            <p className="text-2xl"><b>COMPLETO</b></p>
                                            <p><small className="cursor-pointer text-xs font-light">Saiba mais</small></p>
                                            <div className="absolute right-4 top-4 text-2xl font-bold text-lf-blue bg-white p-1 px-2 text-lg rounded-lg">
                                                <b>20,23 €</b>
                                            </div>
                                            <div className="absolute cursor-pointer flex right-4 top-12 text-2xl font-light text-white p-2 px-4 text-xs rounded-full">
                                                MENSAL <FaSortDown />
                                            </div>
                                        </div>
                                        <div className="bg-white p-8 text-lf-blue rounded-3xl">
                                            {completeOptions.map((item) => {
                                                return (
                                                    <div className="w-full relative border-b-2 p-2 border-lf-blue">
                                                        <div className="absolute right-2">
                                                            <span className="font-bold">{item.r}</span>
                                                        </div>
                                                        <span className="font-light">{item.l}</span>
                                                    </div>
                                                );
                                            })}
                                            <div className="w-full mt-4 text-center">
                                                <Button className="bg-lf-blue hover:bg-white hover:text-lf-blue text-white p-4 text-sm font-bold pl-12 pr-12 rounded-full">Opcionais</Button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div className="p-2">
                                    <div className="bg-lf-orange rounded-3xl">
                                        <div className="p-4 pl-8 relative">
                                            <p className="text-2xl"><b>TOTAL</b></p>
                                            <p><small className="cursor-pointer text-xs font-light">Saiba mais</small></p>
                                            <div className="absolute right-4 top-4 text-2xl font-bold text-lf-blue bg-white p-1 px-2 text-lg rounded-lg">
                                                <b>20,23 €</b>
                                            </div>
                                            <div className="absolute cursor-pointer flex right-4 top-12 text-2xl font-light text-white p-2 px-4 text-xs rounded-full">
                                                MENSAL <FaSortDown />
                                            </div>
                                        </div>
                                        <div className="bg-white p-8 text-lf-blue rounded-3xl">
                                            {totalOptions.map((item) => {
                                                return (
                                                    <div className="w-full relative border-b-2 p-2 border-lf-blue">
                                                        <div className="absolute right-2">
                                                            <span className="font-bold">{item.r}</span>
                                                        </div>
                                                        <span className="font-light">{item.l}</span>
                                                    </div>
                                                );
                                            })}
                                            <div className="w-full mt-4 text-center">
                                                <Button className="bg-lf-blue hover:bg-white hover:text-lf-blue text-white p-4 text-sm font-bold pl-12 pr-12 rounded-full">Opcionais</Button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </section>

                        <section className="mt-8 w-full flex uppercase">
                            <div className="w-1/2 p-2 pl-0 ">
                                <div className="p-8 bg-white rounded-3xl text-lf-blue">
                                    <p><b>1º PESSOA</b></p>
                                    <p><small>data de nascimento da 1º pessoa segura</small></p>
                                    <br />
                                    <p><b>2º PESSOA</b></p>
                                    <p><small>data de nascimento da 2º pessoa segura</small></p>
                                </div>
                                <div className="p-8 mt-8 bg-white rounded-3xl text-lf-blue">
                                    <p><b>COBERTURAS</b></p>
                                    {['Morte', 'Morte por acidente', 'Filhos menos a cargo', 'Invalidez Absoluta Definitiva', 'Invalidez Total e Permantente 60%'].map((item) => {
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
                                    <p><b>DATA DO INÍCIO DO CONTRATO</b></p>
                                    <p><small>10/12/2025</small></p>
                                    <br />
                                    <p><b>FORMA DE PAGAMENTO</b></p>
                                    <p><small>{capitalAtualizado}</small></p>
                                </div>
                                <div className="mt-44 text-end">
                                    <Button className="bg-lf-orange hover:bg-white hover:text-lf-blue text-white p-4 text-1xl font-bold pl-12 pr-12 rounded-full">PRÊMIO POR MÊS</Button>
                                </div>
                            </div>
                        </section>
                        <section className="text-white p-4 mt-4 w-full uppercase">
                            <div className="grid mb-4 grid-cols-3 text-center gap-1 font-bold">
                                <div className="bg-lf-orange p-3">ANOS</div>
                                <div className="bg-lf-orange p-3">CAPITAL</div>
                                <div className="bg-lf-orange p-3">PRÊMIO TOTAL MENSAL</div>
                            </div>
                            {Array.from({ length: 10 }, (_, i) => (
                                <div key={i} className="grid mb-1 grid-cols-3 text-center gap-1 font-bold text-lf-blue">
                                    <div className="bg-white p-3">{i + 1}</div>
                                    <div className="bg-white p-3">200.000,00 €</div>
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
                                <div className="bg-lf-orange p-3">OPÇÕES DISPONÍVEIS</div>
                                <div className="bg-lf-orange p-3">PRÉMIO TOTAL FRACIONADO</div>
                                <div className="bg-lf-orange p-3">DESCONTO</div>
                            </div>
                            <div className="grid mb-1 grid-cols-3 text-center gap-1 font-bold text-lf-blue">
                                <div className="bg-white p-3">CASO SUBSCREVA 3 TIPOS DE PRODUTOS<span className="text-red-400">*</span></div>
                                <div className="bg-white p-3">15,37 €</div>
                                <div className="bg-white p-3">7,50 €</div>
                            </div>
                            <div className="grid mb-1 grid-cols-3 text-center gap-1 font-bold text-lf-blue">
                                <div className="bg-white p-3">CASO SUBSCREVA 4 TIPOS DE PRODUTOS<span className="text-red-400">*</span></div>
                                <div className="bg-white p-3">14,95 €</div>
                                <div className="bg-white p-3">11,50 €</div>
                            </div>
                        </section>
                        <div className="mt-4 text-center">
                            <Button className="bg-lf-orange hover:bg-white hover:text-lf-blue text-white p-4 text-1xl font-bold pl-12 pr-12 rounded-full">IMPRIMIR SIMULAÇÃO</Button>
                        </div>
                    </div>
                )}
            </GuestLayout>
        </>
    );
}
