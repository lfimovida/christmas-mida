import { useRef, useState, useEffect } from "react";
import ButtonStyle1 from "@/Components/Simulator/ButtonStyle1";
import { BiChevronDown } from "react-icons/bi";
import Checkbox from "@/Components/Checkbox";
import { Button } from "@headlessui/react";
import GuestLayout from "@/Layouts/GuestLayout";
import DateInput from "../DateInput";
import PaymentSplittingSelector from "./PaymentSplittingSelector";
import InsuredPeople from "./InsuredPeople";
import NumberInput from "../NumberInput";
import CheckboxInput from "../CheckboxInput";
import { useReactToPrint } from "react-to-print";
import Loader from "../Loader";
import PrintableVPResult from "./PrintableVPResult";

export default function SimulatorVP({
    paymentSplittings,
    coverages,
    paymentOptions,
}) {
    const [isResult, setIsResult] = useState(false);
    const [resultData, setResultData] = useState(null);
    const [formData, setFormData] = useState({
        policyHolderNIF: "",
        numberOfInsurances: 1,
        name1: "",
        birthDay1Insurance: "",
        birthDay2Insurance: "",
        name2: "",
        capital: "",
        deadLine: "",
        parcel: "",
        date: "",
        paymentType: 68,
        risks: [],
        risk18value: 10,
    });
    const [loading, setLoading] = useState(false);

    const printRef = useRef(null);

    const handlePrint = useReactToPrint({
        contentRef: printRef,
    });

    const handleChange = (name, value) => {
        setFormData((prevData) => ({
            ...prevData,
            [name]: value,
        }));
    };

    const handleInputChange = (e) => {
        const { name, value } = e.target;

        setFormData((prevData) => ({
            ...prevData,
            [name]: value,
        }));
    };

    const handleInsuredPeopleChange = (updatedData) => {
        setFormData(updatedData);
    };

    const handleSubmit = async (e) => {
        e.preventDefault();
        setLoading(true);

        const csrfToken = document
            .querySelector('meta[name="csrf-token"]')
            .getAttribute("content");

        const updatedFormData = { ...formData };

        // Convert the date field to ISO 8601 format
        if (updatedFormData.birthDay1Insurance) {
            updatedFormData.birthDay1Insurance = new Date(
                updatedFormData.birthDay1Insurance
            ).toISOString();
        }

        if (updatedFormData.birthDay2Insurance) {
            updatedFormData.birthDay2Insurance = new Date(
                updatedFormData.birthDay2Insurance
            ).toISOString();
        }

        if (updatedFormData.date) {
            updatedFormData.date = new Date(updatedFormData.date).toISOString();
        }

        try {
            const response = await fetch(route("simulate-vp"), {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-TOKEN": csrfToken,
                },
                body: JSON.stringify(updatedFormData)
            });

            const result = await response.json();

            if (!response.ok || !result.success) {
                setLoading(false);
                const errorMessage = result.error || `Error: ${response.statusText}`;
                alert("Erro na simulação: " + errorMessage);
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
    };

    const isMandatoryConverage = (searchName) => {
        const foundItem = coverages.find((item) => item.name === searchName);
        return foundItem && foundItem.mandatory === true;
    };

    useEffect(() => {
        const mandatoryCoverages = coverages
            .filter((item) => item.mandatory)
            .map((item) => `${item.rv_code}`);

        // Store mandatory coverages as an array in formData
        setFormData((prevFormData) => ({
            ...prevFormData,
            risks: mandatoryCoverages, // Assign the array directly
        }));
    }, []);

    const handleCoveragesChange = (value) => {
        setFormData((prevFormData) => {
            let updatedRisks = [...prevFormData.risks];
            if (!isCoverageChecked(value)) {
                updatedRisks.push(value);

                const disability60 = getValueFromCoverage(
                    "Invalidez Total e Permanente 60%"
                );
                const disability65 = getValueFromCoverage(
                    "Invalidez Total e Permanente 65%"
                );

                if (value == disability60) {
                    if (isCoverageChecked(disability65)) {
                        updatedRisks = updatedRisks.filter(
                            (item) => item !== disability65
                        );
                    }
                } else if (value == disability65) {
                    if (isCoverageChecked(disability60)) {
                        updatedRisks = updatedRisks.filter(
                            (item) => item !== disability60
                        );
                    }
                }
            } else {
                updatedRisks = updatedRisks.filter((item) => item !== value);
            }
            return {
                ...prevFormData,
                risks: updatedRisks,
            };
        });
    };

    const isCoverageChecked = (coverage) => {
        return formData.risks.includes(coverage);
    };

    const getValueFromCoverage = (coverage) => {
        const foundItem = coverages.find((item) => item.name === coverage);
        return foundItem.rv_code;
    };

    const CheckBoxItem = ({ item }) => {
        return (
            <div className="w-full mt-2 pb-2 uppercase text-lf-blue flex justify-between">
                <CheckboxInput
                    name={item}
                    labelTextColor="text-lf-blue"
                    onChange={() =>
                        handleCoveragesChange(getValueFromCoverage(item))
                    }
                    disabled={isMandatoryConverage(item)}
                    checked={
                        isMandatoryConverage(item) ||
                        isCoverageChecked(getValueFromCoverage(item))
                    }
                />
            </div>
        );
    };

    return (
        <>
            {loading && <Loader></Loader>}
            <GuestLayout title="Simulador">
                <div className="pt-6 md:pt-12 px-4 md:px-8 lg:px-40">
                    <section className="flex justify-center">
                        <div className="w-full flex justify-between items-center">
                            <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-lf-blue">
                                SIMULADOR
                            </span>
                        </div>
                    </section>
                    <section className="mb-8">
                        <span className="uppercase text-lg md:text-xl lg:text-1xl text-lf-orange">
                            SEGURO DE VIDA PLENO
                        </span>
                    </section>

                    <form onSubmit={handleSubmit}>
                        <section className="inline-flex mb-8">
                            <NumberInput
                                name="policyHolderNIF"
                                title="NIF DO TOMADOR"
                                className={`bg-white text-lf-blue p-4`}
                                value={formData.policyHolderNIF}
                                onChange={handleInputChange}
                                optional
                            ></NumberInput>
                        </section>
                        <section className="mb-8">
                            <InsuredPeople
                                formData={formData}
                                onChange={handleInsuredPeopleChange}
                            />
                        </section>
                        <div className="w-full flex flex-col md:flex-row p-4 md:p-8 bg-white rounded-3xl">
                            <div className="w-full md:w-1/2 p-2 md:p-4">
                                <div className="w-full pb-2 uppercase text-lf-blue flex flex-col md:flex-row justify-between gap-2 md:gap-0">
                                    <div className="pt-2 md:pt-4 pb-2 md:pb-4">
                                        CAPITAL SEGURO
                                    </div>
                                    <div className="w-full md:w-2/4 relative">
                                        <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-bold font-bold">
                                            €
                                        </span>
                                        <NumberInput
                                            name="capital"
                                            className={`bg-gray-200 text-lf-blue p-4 uppercase font-semibold placeholder:font-light placeholder:text-lf-blue`}
                                            placeholder="0"
                                            onChange={handleInputChange}
                                            value={formData.capital}
                                        ></NumberInput>
                                    </div>
                                </div>
                                <div className="w-full pb-2 uppercase text-lf-blue flex justify-between ">
                                    <PaymentSplittingSelector
                                        name={formData.parcel}
                                        paymentSplittings={paymentSplittings}
                                        onChange={(option) =>
                                            handleChange("parcel", option)
                                        }
                                    />
                                </div>
                                <div className="w-full pb-2 uppercase text-lf-blue flex flex-col md:flex-row justify-between gap-2 md:gap-0">
                                    <div className="pt-2 md:pt-4 pb-2 md:pb-4">
                                        PRAZO DO SEGURO
                                    </div>
                                    <div className="w-full md:w-2/4 relative">
                                        <span className="absolute right-8 top-2/4 transform -translate-y-2/4 text-lf-blue font-bold lowercase">
                                            anos
                                        </span>
                                        <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-orange font-bold">
                                            <BiChevronDown></BiChevronDown>
                                        </span>
                                        <NumberInput
                                            name="deadLine"
                                            className={`bg-gray-200 text-lf-blue p-4 uppercase font-semibold`}
                                            value={formData.deadLine}
                                            onChange={handleInputChange}
                                        ></NumberInput>
                                    </div>
                                </div>
                            </div>
                            <div className="w-full md:w-1/2 p-2 md:p-4">
                                <div className="w-full pb-2 uppercase text-lf-blue flex flex-col md:flex-row justify-between gap-2 md:gap-0">
                                    <div className="pt-2 md:pt-4 pb-2 md:pb-4">
                                        Data de ínicio do Contrato
                                    </div>
                                    <div className="w-full md:w-2/4 relative">
                                        <DateInput
                                            name="date"
                                            className={`bg-gray-200 text-lf-blue p-4 uppercase ${
                                                formData.date !== "" &&
                                                "font-semibold"
                                            }`}
                                            value={formData.date}
                                            onChange={handleInputChange}
                                        ></DateInput>
                                    </div>
                                </div>
                                <div className="w-full mt-4 pb-2 uppercase text-lf-blue flex flex-col md:flex-row justify-between items-start md:items-center gap-2 md:gap-0">
                                    <div>PAGAMENTO</div>
                                    <div className="flex flex-wrap gap-2">
                                        {paymentOptions.map((option, index) => {
                                            const isActive =
                                                formData.paymentType ===
                                                option.rv_code;
                                            return (
                                                <ButtonStyle1
                                                    key={index}
                                                    styleDefault={`bg-gray-200 ${
                                                        isActive
                                                            ? "bg-blue-500 text-white"
                                                            : "text-gray-700 text-lf-blue"
                                                    }`}
                                                    click={() =>
                                                        handleChange(
                                                            "paymentType",
                                                            option.rv_code
                                                        )
                                                    }
                                                    label={option.name}
                                                    value={option.rv_code}
                                                    active={isActive}
                                                />
                                            );
                                        })}
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div className="w-full uppercase flex p-2 pt-8 font-bold text-lf-blue rounded-3xl">
                            <p>Coberturas</p>
                        </div>
                        <div className="w-full mb-12 flex flex-col md:flex-row bg-white rounded-3xl">
                            <div className="p-4 md:p-6 w-full md:w-1/2">
                                <div>
                                    {[
                                        "Morte",
                                        "Invalidez Absoluta e Definitiva",
                                    ].map((item) => {
                                        return (
                                            <CheckBoxItem
                                                key={item}
                                                item={item}
                                            />
                                        );
                                    })}
                                </div>
                                <div className="w-full mt-2 pb-2 uppercase text-lf-blue flex justify-between ">
                                    <div>
                                        <>
                                            <Checkbox
                                                className="bg-gray-100 p-3 checked:bg-lf-blue"
                                                onChange={() =>
                                                    handleCoveragesChange(
                                                        getValueFromCoverage(
                                                            "Invalidez Total e Permanente 60%"
                                                        )
                                                    )
                                                }
                                                checked={isCoverageChecked(
                                                    getValueFromCoverage(
                                                        "Invalidez Total e Permanente 60%"
                                                    )
                                                )}
                                            />
                                            <span className="p-4">60%</span>
                                        </>
                                        <>
                                            <Checkbox
                                                className="bg-gray-100 p-3 checked:bg-lf-blue"
                                                onChange={() =>
                                                    handleCoveragesChange(
                                                        getValueFromCoverage(
                                                            "Invalidez Total e Permanente 65%"
                                                        )
                                                    )
                                                }
                                                checked={isCoverageChecked(
                                                    getValueFromCoverage(
                                                        "Invalidez Total e Permanente 65%"
                                                    )
                                                )}
                                            />
                                            <span className="p-4">
                                                65% Invalidez total e permanente
                                            </span>
                                        </>
                                    </div>
                                </div>

                                <div>
                                    {[
                                        "Morte por Acidente",
                                        "Morte por Acidente de Circulação",
                                    ].map((item) => {
                                        return (
                                            <CheckBoxItem
                                                key={item}
                                                item={item}
                                            />
                                        );
                                    })}
                                </div>

                                <div className="text-lf-blue pb-2 uppercase flex flex-col md:flex-row justify-between items-start md:items-center gap-2 md:gap-0">
                                    <CheckBoxItem item="Subsídio Diário por Hospitalização por Acidente" />
                                    <div className="relative w-full md:w-1/5 flex items-center">
                                        <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-bold font-bold">
                                            €
                                        </span>
                                        <NumberInput
                                            name={"risk18value"}
                                            className={`bg-gray-200 text-lf-blue p-4 uppercase font-semibold placeholder:font-light placeholder:text-lf-blue`}
                                            placeholder="0"
                                            onChange={handleInputChange}
                                            value={formData.risk18value}
                                        ></NumberInput>
                                    </div>
                                </div>
                            </div>
                            <div className="w-full md:w-1/2 p-4 md:p-6">
                                {[
                                    "Filhos Menores a Cargo",
                                    "Lista de Espera",
                                    "Subsídio de Funeral",
                                    "Médico Online",
                                    "Médico ao Domicílio",
                                    "Aconselhamento Médico Telefónico",
                                ].map((item) => {
                                    return (
                                        <CheckBoxItem key={item} item={item} />
                                    );
                                })}
                            </div>
                        </div>
                        <div className="w-full pb-8 md:pb-12 flex justify-center">
                            <Button
                                type="submit"
                                className="bg-lf-orange hover:bg-lf-blue text-white p-3 md:p-4 text-lg md:text-2xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                            >
                                SIMULAR
                            </Button>
                        </div>
                    </form>
                </div>
                {isResult && resultData && (
                    <div className="mt-8 pb-12">
                        <PrintableVPResult 
                            formData={formData} 
                            resultData={resultData}
                            paymentOptions={paymentOptions}
                            onPrint={handlePrint}
                            ref={printRef} 
                        />
                    </div>
                )}
            </GuestLayout>
        </>
    );
}
