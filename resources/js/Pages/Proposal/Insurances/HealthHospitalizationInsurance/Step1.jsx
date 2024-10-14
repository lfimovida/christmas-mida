import useEffect from "react";

import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import InputError from "@/Components/InputError";
import { Link, useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TextInput from "@/Components/TextInput";

export default function HealthHospitalizationInsuranceStep1Form({
    auth,
    payment_splittings,
    coverages_plans,
}) {
    const { data, setData, post, processing, errors } = useForm({
        starting_date: "",
        iban: "",
        payment_splitting: "",
        coverages_plan: "",
    });

    const handlePaymentSplittingChange = (e) => {
        const newData =
            e.target.value != data.payment_splitting ? e.target.value : "";
        setData("payment_splitting", newData);
    };

    const handlesCoveragesPlanChange = (e) => {
        const newData =
            e.target.value != data.coverages_plan ? e.target.value : "";
        setData("coverages_plan", newData);
    };

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.health-hospitalization-insurance-step-1-post"));
    };

    return (
        <InsuranceProposalsLayout
            auth={auth}
            formTitle="Seguro de Vida Habitação"
        >
            <form onSubmit={submit}>
                <div className="flex flex-col gap-5">
                    <TextInput
                        id="starting_date"
                        type="text"
                        name="starting_date"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="DATA DE INÍCIO *"
                        onChange={(e) =>
                            setData("starting_date", e.target.value)
                        }
                        errorMessage={
                            errors.starting_date && "Insira a data de início"
                        }
                    />

                    <div className="flex flex-col">
                        <div className="inline-flex">
                            <span className="text-lf-blue uppercase font-bold">
                                Fracionamento
                            </span>
                            <span className="text-lf-orange uppercase font-bold">
                                *
                            </span>
                        </div>

                        <InputError
                            className="mt-1"
                            message={
                                errors.payment_splitting &&
                                "Escolha o fracionamento pretendido"
                            }
                        />

                        <div className="mt-2">
                            {payment_splittings.map((item, i) => (
                                <div key={i}>
                                    <div className="inline-flex items-center gap-2">
                                        <input
                                            className="rounded-sm border-none  bg-lf-light-gray size-6 opacity-60"
                                            type="checkbox"
                                            checked={
                                                data.payment_splitting ==
                                                item.name
                                            }
                                            value={item.name}
                                            onChange={
                                                handlePaymentSplittingChange
                                            }
                                        />
                                        <span className="text-normal text-black uppercase">
                                            {item.name}
                                        </span>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>

                    <div className="flex flex-col">
                        <div className="inline-flex">
                            <span className="text-lf-blue uppercase font-bold">
                                Plano de Coberturas
                            </span>
                            <span className="text-lf-orange uppercase font-bold">
                                *
                            </span>
                        </div>

                        <InputError
                            className="mt-1"
                            message={
                                errors.coverages_plan &&
                                "Escolha um plano de coberturas"
                            }
                        />

                        <div className="mt-2">
                            {coverages_plans.map((item, i) => (
                                <div key={i}>
                                    <div className="inline-flex items-center gap-2">
                                        <input
                                            className="rounded-sm border-none  bg-lf-light-gray size-6 opacity-60"
                                            type="checkbox"
                                            checked={
                                                data.coverages_plan == item.name
                                            }
                                            value={item.name}
                                            onChange={
                                                handlesCoveragesPlanChange
                                            }
                                        />
                                        <span className="text-normal text-black">
                                            {item.name}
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
