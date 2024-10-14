import useEffect from "react";

import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import InputError from "@/Components/InputError";
import { Link, useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TextInput from "@/Components/TextInput";

export default function PersonalAccidentsInsuranceStep1Form({
    auth,
    risks,
    coverages,
    complementary_guaranties,
}) {
    const { data, setData, post, processing, errors } = useForm({
        risk: "",
        complementary_guarantee: "",
        iban: "",
        coverage: "",
        notes: "",
    });

    const handleRiskChange = (e) => {
        const newData = e.target.value != data.risk ? e.target.value : "";
        setData("risk", newData);
    };

    const handleCoverageChange = (e) => {
        const newData = e.target.value != data.coverage ? e.target.value : "";
        setData("coverage", newData);
    };

    const handleComplementaryGuaranteeChange = (e) => {
        const newData =
            e.target.value != data.complementary_guarantee
                ? e.target.value
                : "";
        setData("complementary_guarantee", newData);
    };

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.personal-accidents-insurance-step-1-post"));
    };

    return (
        <InsuranceProposalsLayout
            auth={auth}
            formTitle="SEGURO DE ACIDENTES PESSOAIS GLOBAL"
        >
            <form onSubmit={submit}>
                <div className="flex flex-col gap-5">
                    <div className="flex flex-col">
                        <div className="inline-flex">
                            <span className="text-lf-blue uppercase font-bold">
                                RISCO A ABRANGER PELAS COBERTURAS
                            </span>
                            <span className="text-lf-orange uppercase font-bold">
                                *
                            </span>
                        </div>

                        <InputError
                            className="mt-1"
                            message={errors.risk && "Escolha um dos riscos"}
                        />

                        <div className="mt-2">
                            {risks.map((item, i) => (
                                <div key={i}>
                                    <div className="inline-flex items-center gap-2">
                                        <input
                                            className="rounded-sm border-none  bg-lf-light-gray size-6 opacity-60"
                                            type="checkbox"
                                            checked={data.risk == item}
                                            value={item}
                                            onChange={handleRiskChange}
                                        />
                                        <span className="text-normal text-black">
                                            {item}
                                        </span>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                    <div className="flex flex-col">
                        <div className="inline-flex">
                            <span className="text-lf-blue uppercase font-bold">
                                Cobertura
                            </span>
                            <span className="text-lf-orange uppercase font-bold">
                                *
                            </span>
                        </div>

                        <InputError
                            className="mt-1"
                            message={
                                errors.coverage && "Escolha uma das coberturas"
                            }
                        />

                        <div className="mt-2">
                            {coverages.map((item, i) => (
                                <div key={i}>
                                    <div className="inline-flex items-center gap-2">
                                        <input
                                            className="rounded-sm border-none  bg-lf-light-gray size-6 opacity-60"
                                            type="checkbox"
                                            checked={data.coverage == item}
                                            value={item}
                                            onChange={handleCoverageChange}
                                        />
                                        <span className="text-normal text-black">
                                            {item}
                                        </span>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>

                    <div className="flex flex-col">
                        <div className="inline-flex">
                            <span className="text-lf-blue uppercase font-bold">
                            GARANTIA COMPLEMENTAR
                            </span>
                            <span className="text-lf-orange uppercase font-bold">
                                *
                            </span>
                        </div>

                        <InputError
                            className="mt-1"
                            message={
                                errors.complementary_guarantee && "Escolha uma das guarantias complementares"
                            }
                        />

                        <div className="mt-2">
                            {complementary_guaranties.map((item, i) => (
                                <div key={i}>
                                    <div className="inline-flex items-center gap-2">
                                        <input
                                            className="rounded-sm border-none  bg-lf-light-gray size-6 opacity-60"
                                            type="checkbox"
                                            checked={data.complementary_guarantee == item}
                                            value={item}
                                            onChange={handleComplementaryGuaranteeChange}
                                        />
                                        <span className="text-normal text-black">
                                            {item}
                                        </span>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>

                    <TextInput
                        id="iban"
                        type="text"
                        name="iban"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="IBAN *"
                        onChange={(e) => setData("iban", e.target.value)}
                        errorMessage={errors.iban && "Insira o IBAN"}
                    />

                    <TextInput
                        id="notes"
                        type="text"
                        name="notes"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="NOTAS (EX: DESCONTO APLICADO; MELHOR HORA PARA ENTRAR EM CONTACTO COM O CLIENTE, USO E PORTE DE ARMA, ETC)"
                        onChange={(e) => setData("notes", e.target.value)}
                        errorMessage={
                            errors.notes && "Insira as notas em falta"
                        }
                    />
                </div>

                <Link href={route("proposal.insurance-type")}>
                    <SecondaryButton>Anterior</SecondaryButton>
                </Link>

                <PrimaryButton disabled={processing} className="mt-5 ml-2">
                    Seguinte
                </PrimaryButton>
            </form>
        </InsuranceProposalsLayout>
    );
}
