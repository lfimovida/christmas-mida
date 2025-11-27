import { useState } from "react";
import ButtonStyle1 from "@/Components/Simulator/ButtonStyle1";
import TextInput from "@/Components/TextInput";
import NumberInput from "@/Components/NumberInput";
import DateInput from "@/Components/DateInput";
import { BiChevronDown } from "react-icons/bi";
import { Button } from "@headlessui/react";
import GuestLayout from "@/Layouts/GuestLayout";
import CoveragesSelector from "./CoveragesSelector";
import PaymentSplittingSelector from "./PaymentSplittingSelector";
import Loader from "../Loader";


export default function SimulatorVH({ paymentSplittings, coverages }) {
    const [numPessoas, setNumPessoas] = useState(1);
    const [capitalAtualizado, setCapitalAtualizado] = useState(true);
    const [isResult, setIsResult] = useState(false);
    const [resultData, setResultData] = useState(null);
    const [loading, setLoading] = useState(false);
    const [paymentSplitting, setPaymentSplitting] = useState("");
    const [formData, setFormData] = useState({
        policyHolderNIF: "",
        numPessoas: 1,
        capitalEmDivida: "",
        prazo: "",
        dataInicio: "",
        spread: "",
        euribor: "",
        capitalAtualizado: true,
        parcel: "",
        nome1: "",
        dataNascimento1: "",
        nome2: "",
        dataNascimento2: "",
        risks: [],
    });

    const handleInputChange = (e) => {
        const { name, value } = e.target;
        setFormData((prev) => ({
            ...prev,
            [name]: value,
        }));
    };

    return (
        <>
            <GuestLayout title="Simulador">
                <div className="pt-6 md:pt-12 px-4 md:px-8 lg:px-40">
                    <section className="flex justify-center">
                        <div className="w-full flex justify-between items-center">
                            <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-lf-blue">
                                SIMULADOR
                            </span>
                        </div>
                    </section>
                    <section className="mb-6 md:mb-10">
                        <span className="uppercase text-lg md:text-xl lg:text-1xl text-lf-orange">
                            SEGURO DE VIDA HABITAÇÃO
                        </span>
                    </section>
                    <section className="inline-flex mb-8">
                        <TextInput
                            title="NIF DO TOMADOR"
                            className={`bg-white text-lf-blue p-4`}
                            optional
                            onChange={(e) => console.log(e)}
                        ></TextInput>
                    </section>
                    <section className="mb-6 md:mb-8">
                        <span className="uppercase text-base md:text-xl lg:text-1xl font-bold text-lf-blue flex flex-col md:flex-row items-start md:items-center gap-2 md:gap-4">
                            <span>SELECIONE O NÚMERO DE PESSOAS SEGURAS</span>
                            <div className="flex gap-2">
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
                            </div>
                        </span>
                    </section>
                    <div className="w-full flex flex-col md:flex-row p-4 md:p-8 mb-6 md:mb-8 bg-white rounded-3xl">
                        <div className="w-full md:w-1/2 p-2 md:p-4">
                            <p className="text-center">
                                <span className="cursor-pointer font-bold bg-lf-blue text-white p-2 md:p-3 px-4 md:pl-8 md:pr-8 rounded-3xl inline-block">
                                    1 PESSOA SEGURA
                                </span>
                            </p>
                            <div className="flex flex-col space-y-4 bg-lf-blue p-4 mt-8 rounded-3xl">
                                <DateInput
                                    name="dataNascimento1"
                                    title="Data de nascimento da 1º Pessoa Segura"
                                    titleColor="text-white"
                                    className={`bg-white text-lf-blue p-4 uppercase`}
                                    value={formData.dataNascimento1}
                                    onChange={handleInputChange}
                                    optional
                                ></DateInput>
                                <TextInput
                                    name="nome1"
                                    title="Nome da 1º Pessoa Segura"
                                    titleColor="text-white"
                                    className={`bg-white text-lf-blue p-4 uppercase`}
                                    value={formData.nome1}
                                    onChange={handleInputChange}
                                    optional
                                ></TextInput>
                            </div>
                        </div>
                        <div className="w-full md:w-1/2 p-2 md:p-4">
                            <p className="text-center">
                                <span
                                    className={`cursor-pointer font-bold ${
                                        numPessoas == 2
                                            ? "bg-lf-blue text-white"
                                            : "bg-gray-100 text-gray-400"
                                    } p-2 md:p-3 px-4 md:pl-8 md:pr-8 rounded-3xl inline-block`}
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
                                <DateInput
                                    name="dataNascimento2"
                                    className={`bg-white text-lf-blue p-4 font-semibold uppercase placeholder:font-light ${
                                        numPessoas == 2
                                            ? "placeholder:text-lf-blue"
                                            : "placeholder:font-light placeholder:text-gray-300"
                                    }`}
                                    placeholder={
                                        "Data de nascimento da 2º Pessoa Segura"
                                    }
                                    value={formData.dataNascimento2}
                                    onChange={handleInputChange}
                                    disabled={numPessoas == 2 ? false : true}
                                ></DateInput>
                                <TextInput
                                    name="nome2"
                                    className={`bg-white text-lf-blue p-4 mt-4 font-semibold uppercase placeholder:font-light ${
                                        numPessoas == 2
                                            ? "placeholder:text-lf-blue"
                                            : "placeholder:font-light placeholder:text-gray-300"
                                    }`}
                                    placeholder={"Nome da 2º Pessoa Segura"}
                                    value={formData.nome2}
                                    onChange={handleInputChange}
                                    disabled={numPessoas == 2 ? false : true}
                                ></TextInput>
                            </div>
                        </div>
                    </div>
                    <div className="w-full flex flex-col md:flex-row p-4 md:p-8 bg-white rounded-3xl">
                        <div className="w-full md:w-1/2 p-2 md:p-4">
                            <div className="w-full pb-2 uppercase text-lf-blue flex flex-col md:flex-row justify-between gap-2 md:gap-0">
                                <div>Atualização de Capitais</div>
                                <div className="flex gap-2">
                                    {["SIM", "NÃO"].map((label, index) => {
                                        const isActive =
                                            label === "SIM" &&
                                            capitalAtualizado;
                                        return (
                                            <ButtonStyle1
                                                key={label}
                                                styleDefault={`bg-gray-200 ${
                                                    isActive
                                                        ? "text-white"
                                                        : "text-gray-400"
                                                }`}
                                                label={label}
                                                value={label === "SIM"}
                                                active={isActive}
                                                disabled={label === "NÃO"}
                                            />
                                        );
                                    })}
                                </div>
                            </div>
                            <div className="w-full mt-4 pb-2 uppercase text-lf-blue flex flex-col md:flex-row justify-between gap-2 md:gap-0">
                                <div className="pt-2 md:pt-4 pb-2 md:pb-4">SPREAD</div>
                                <div className="w-full md:w-3/4 relative">
                                    <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-bold font-bold">
                                        %
                                    </span>
                                    <NumberInput
                                        name="spread"
                                        className={`bg-gray-200 text-lf-blue font-semibold p-4 uppercase placeholder:text-lf-blue placeholder:font-light`}
                                        placeholder="0"
                                        value={formData.spread}
                                        onChange={handleInputChange}
                                    ></NumberInput>
                                </div>
                            </div>
                            <div className="w-full pb-2 uppercase text-lf-blue flex flex-col md:flex-row justify-between gap-2 md:gap-0">
                                <div className="pt-2 md:pt-4 pb-2 md:pb-4">EURIBOR</div>
                                <div className="w-full md:w-3/4 relative">
                                    <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-bold font-bold">
                                        %
                                    </span>
                                    <NumberInput
                                        name="euribor"
                                        className={`bg-gray-200 text-lf-blue p-4 uppercase font-semibold placeholder:font-light placeholder:text-lf-blue`}
                                        placeholder="0"
                                        value={formData.euribor}
                                        onChange={handleInputChange}
                                    ></NumberInput>
                                </div>
                            </div>
                            <div className="w-full pb-2 uppercase text-lf-blue flex flex-col md:flex-row justify-between gap-2 md:gap-0">
                                <div className="pt-2 md:pt-4 pb-2 md:pb-4">
                                    CAPITAL EM DÍVIDA
                                </div>
                                <div className="w-full md:w-2/4 relative">
                                    <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-bold font-bold">
                                        €
                                    </span>
                                    <NumberInput
                                        name="capitalEmDivida"
                                        className={`bg-gray-200 text-lf-blue p-4 uppercase font-semibold placeholder:font-light placeholder:text-lf-blue`}
                                        placeholder="0"
                                        value={formData.capitalEmDivida}
                                        onChange={handleInputChange}
                                    ></NumberInput>
                                </div>
                            </div>
                            <div className="w-full pb-2 uppercase text-lf-blue flex justify-between ">
                                <PaymentSplittingSelector
                                    paymentSplittings={paymentSplittings}
                                    onChange={(option) =>
                                        setPaymentSplitting(option)
                                    }
                                />
                            </div>
                        </div>
                        <div className="w-full md:w-1/2 p-2 md:p-4 pt-0">
                            <div className="w-full pb-2 uppercase text-lf-blue flex justify-between"></div>
                            <div className="w-full pb-2 uppercase text-lf-blue flex justify-between">
                                <div className="w-full relative">
                                    <DateInput
                                        name="dataInicio"
                                        className={`text-center bg-gray-200 text-lf-blue p-4 uppercase font-semibold placeholder:font-light placeholder:text-lf-blue`}
                                        placeholder="Data de ínicio do Contrato"
                                        value={formData.dataInicio}
                                        onChange={handleInputChange}
                                    ></DateInput>
                                </div>
                            </div>
                            <div className="w-full pb-2 uppercase text-lf-blue flex flex-col md:flex-row justify-between gap-2 md:gap-0">
                                <div className="pt-2 md:pt-4 pb-2 md:pb-4">
                                    PRAZO{" "}
                                    <span className="text-red-500">*</span>
                                </div>
                                <div className="w-full md:w-3/4 relative">
                                    <span className="absolute right-8 top-2/4 transform -translate-y-2/4 text-lf-blue font-semibold lowercase">
                                        anos
                                    </span>
                                    <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-orange font-bold">
                                        <BiChevronDown></BiChevronDown>
                                    </span>
                                    <NumberInput
                                        name="prazo"
                                        className={`bg-gray-200 text-lf-blue p-4 uppercase font-semibold placeholder:font-light placeholder:text-lf-blue`}
                                        value={formData.prazo}
                                        onChange={handleInputChange}
                                    ></NumberInput>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div className="w-full uppercase flex p-2 pt-8 font-bold text-lf-blue rounded-3xl">
                        <p>Coberturas</p>
                    </div>
                    <div className="w-full flex p-8 bg-white rounded-3xl">
                        <div>
                                <CoveragesSelector
                                coverages={coverages}
                                onChange={(data) => {
                                    setFormData((prev) => ({
                                        ...prev,
                                        risks: data || [],
                                    }));
                                }}
                            />
                            <div className="w-full mt-4 pb-2 uppercase text-lf-orange flex justify-between ">
                                <div>
                                    <span>
                                        para uma maior proteção dos seus
                                        clientes aconselhamos que subscreva a
                                        invalidez total e permanente.
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div className="p-4 md:p-10 flex justify-center">
                        {loading && <Loader></Loader>}
                        <Button
                            onClick={async () => {
                                setLoading(true);
                                const csrfToken = document
                                    .querySelector('meta[name="csrf-token"]')
                                    .getAttribute("content");

                                const submitData = {
                                    ...formData,
                                    numPessoas: numPessoas,
                                    capitalAtualizado: capitalAtualizado,
                                    parcel: paymentSplitting,
                                };

                                try {
                                    const response = await fetch(route("simulate-vh"), {
                                        method: "POST",
                                        headers: {
                                            "Content-Type": "application/json",
                                            "X-CSRF-TOKEN": csrfToken,
                                        },
                                        body: JSON.stringify(submitData),
                                    });

                                    const result = await response.json();

                                    if (!response.ok || !result.success) {
                                        setLoading(false);
                                        const errorMessage = result.error || `Error: ${response.statusText}`;
                                        alert("Erro na simulação: " + errorMessage);
                                        setIsResult(false);
                                        return;
                                    }

                                    setResultData(result.data);
                                    setIsResult(true);
                                    console.log("Form submitted successfully", result);
                                    
                                    // Scroll to results
                                    setTimeout(() => {
                                        window.scrollTo({ top: document.body.scrollHeight, behavior: 'smooth' });
                                    }, 100);
                                } catch (error) {
                                    setLoading(false);
                                    console.error("Simulation error:", error);
                                    alert("Erro ao enviar simulação: " + error.message);
                                }

                                setLoading(false);
                            }}
                            className="bg-lf-orange hover:bg-lf-blue text-white p-3 md:p-4 text-lg md:text-2xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                        >
                            SIMULAR
                        </Button>
                    </div>
                </div>
                {isResult && resultData && (
                    <div className="pt-8 md:pt-16 lg:pt-32 mt-4 md:mt-8 pb-8 md:pb-12 px-4 md:px-8 lg:px-40 bg-gradient-to-br from-lf-blue to-lf-light-blue">
                        <section className="flex mt-4 md:mt-8 pl-2 md:pl-4 justify-center">
                            <div className="w-full flex justify-between items-center">
                                <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-white">
                                    RESULTADOS DA SIMULAÇÃO
                                </span>
                            </div>
                        </section>

                        <section className="mb-8 md:mb-18 pl-2 md:pl-4">
                            <span className="uppercase text-lg md:text-xl lg:text-1xl text-white">
                                SEGURO DE VIDA HABITAÇÃO
                            </span>
                        </section>
                        <section className="mt-4 md:mt-8 w-full flex flex-col md:flex-row uppercase">
                            <div className="w-full md:w-1/2 p-2 md:pl-0">
                                <div className="p-4 md:p-8 bg-white rounded-3xl text-lf-blue">
                                    <p>
                                        <b>NOME DA 1º PESSOA</b>
                                    </p>
                                    <p>
                                        <small>
                                            {formData.nome1 || "Não fornecido"}
                                        </small>
                                    </p>
                                    <p>
                                        <small>
                                            {formData.dataNascimento1
                                                ? new Date(formData.dataNascimento1).toLocaleDateString("pt-PT")
                                                : "Data de nascimento não fornecida"}
                                        </small>
                                    </p>
                                    {formData.numPessoas === 2 && (
                                        <>
                                            <br />
                                            <p>
                                                <b>NOME DA 2º PESSOA</b>
                                            </p>
                                            <p>
                                                <small>
                                                    {formData.nome2 || "Não fornecido"}
                                                </small>
                                            </p>
                                            <p>
                                                <small>
                                                    {formData.dataNascimento2
                                                        ? new Date(formData.dataNascimento2).toLocaleDateString("pt-PT")
                                                        : "Data de nascimento não fornecida"}
                                                </small>
                                            </p>
                                        </>
                                    )}
                                </div>
                                <div className="p-4 md:p-8 mt-4 md:mt-8 bg-white rounded-3xl text-lf-blue">
                                    <p>
                                        <b>COBERTURAS</b>
                                    </p>
                                    {formData.risks && formData.risks.length > 0 ? (
                                        formData.risks.map((item, index) => (
                                            <p key={index}>
                                                <small>{item}</small>
                                            </p>
                                        ))
                                    ) : (
                                        <p>
                                            <small>Nenhuma cobertura selecionada</small>
                                        </p>
                                    )}
                                </div>
                            </div>
                            <div className="w-full md:w-1/2 p-2 md:pr-0">
                                <div className="p-4 md:p-8 bg-white rounded-3xl text-lf-blue">
                                    <p>
                                        <b>DATA DO INÍCIO DO CONTRATO</b>
                                    </p>
                                    <p>
                                        <small>
                                            {formData.dataInicio
                                                ? new Date(formData.dataInicio).toLocaleDateString("pt-PT")
                                                : "Não especificada"}
                                        </small>
                                    </p>
                                    <br />
                                    <p>
                                        <b>PRAZO DO CONTRATO</b>
                                    </p>
                                    <p>
                                        <small>
                                            {formData.prazo || "Não especificado"}{" "}
                                            {formData.prazo === "1" ? "ano" : "anos"}
                                        </small>
                                    </p>
                                </div>
                                <div className="mt-8 md:mt-44 text-center md:text-end">
                                    <Button className="bg-lf-orange hover:bg-white hover:text-lf-blue text-white p-3 md:p-4 text-base md:text-1xl font-bold px-6 md:pl-12 md:pr-12 rounded-full w-full md:w-auto">
                                        PRÊMIO POR MÊS: {resultData.premioTotalFracionado
                                            ? new Intl.NumberFormat("pt-PT", {
                                                  minimumFractionDigits: 2,
                                                  maximumFractionDigits: 2,
                                              }).format(resultData.premioTotalFracionado) + " €"
                                            : "N/A"}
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
                            {resultData.detalheSimulacaoProjectado && resultData.detalheSimulacaoProjectado.length > 0 ? (
                                resultData.detalheSimulacaoProjectado.slice(0, parseInt(formData.prazo) || 10).map((item, index) => (
                                    <div
                                        key={index}
                                        className="grid mb-1 grid-cols-1 md:grid-cols-3 text-center gap-1 font-bold text-lf-blue text-xs md:text-base"
                                    >
                                        <div className="bg-white p-3">{item.ano}</div>
                                        <div className="bg-white p-3">
                                            {new Intl.NumberFormat("pt-PT", {
                                                minimumFractionDigits: 2,
                                                maximumFractionDigits: 2,
                                            }).format(item.capital)} €
                                        </div>
                                        <div className="bg-white p-3">
                                            {new Intl.NumberFormat("pt-PT", {
                                                minimumFractionDigits: 2,
                                                maximumFractionDigits: 2,
                                            }).format(item.premioTotal)} €
                                        </div>
                                    </div>
                                ))
                            ) : (
                                <div className="grid mb-1 grid-cols-1 md:grid-cols-3 text-center gap-1 font-bold text-lf-blue text-xs md:text-base">
                                    <div className="bg-white p-2 md:p-3 col-span-1 md:col-span-3">Sem dados disponíveis</div>
                                </div>
                            )}
                        </section>
                        <section className="flex mt-4 md:mt-8 pl-2 md:pl-4 justify-center">
                            <div className="w-full flex justify-between items-center">
                                <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-white">
                                    DESCONTOS
                                </span>
                            </div>
                        </section>

                        <section className="mb-8 md:mb-18 pl-2 md:pl-4">
                            <span className="uppercase text-lg md:text-xl lg:text-1xl text-white">
                                REAL VIDA
                            </span>
                        </section>

                        <section className="text-white p-2 md:p-4 mt-4 w-full uppercase">
                            <div className="grid mb-4 grid-cols-1 md:grid-cols-3 text-center gap-1 font-bold text-xs md:text-base">
                                <div className="bg-lf-orange p-3">
                                    OPÇÕES DISPONÍVEIS
                                </div>
                                <div className="bg-lf-orange p-3">
                                    PRÉMIO TOTAL FRACIONADO
                                </div>
                                <div className="bg-lf-orange p-3">DESCONTO</div>
                            </div>
                            <div className="grid mb-1 grid-cols-1 md:grid-cols-3 text-center gap-1 font-bold text-lf-blue text-xs md:text-base">
                                <div className="bg-white p-2 md:p-3">
                                    CASO SUBSCREVA 3 TIPOS DE PRODUTOS
                                    <span className="text-red-400">*</span>
                                </div>
                                <div className="bg-white p-2 md:p-3">15,37 €</div>
                                <div className="bg-white p-2 md:p-3">7,50 €</div>
                            </div>
                            <div className="grid mb-1 grid-cols-1 md:grid-cols-3 text-center gap-1 font-bold text-lf-blue text-xs md:text-base">
                                <div className="bg-white p-2 md:p-3">
                                    CASO SUBSCREVA 4 TIPOS DE PRODUTOS
                                    <span className="text-red-400">*</span>
                                </div>
                                <div className="bg-white p-2 md:p-3">14,95 €</div>
                                <div className="bg-white p-2 md:p-3">11,50 €</div>
                            </div>
                        </section>
                        <div className="mt-4 pb-8 md:pb-12 text-center px-4">
                            <Button className="bg-lf-orange hover:bg-white hover:text-lf-blue text-white p-3 md:p-4 text-base md:text-1xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto">
                                IMPRIMIR SIMULAÇÃO
                            </Button>
                        </div>
                    </div>
                )}
            </GuestLayout>
        </>
    );
}
