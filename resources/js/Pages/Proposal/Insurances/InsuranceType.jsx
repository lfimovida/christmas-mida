import InputError from "@/Components/InputError";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link, useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import TitleSection from "@/Components/TitleSection";
import CheckboxInput from "@/Components/CheckboxInput";
import BackButton from "@/Components/BackButton";
import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";

export default function InsuranceType({
    auth,
    insurances,
    stepData,
    previousRoute,
}) {
    const { data, setData, post, processing, errors } = useForm({
        insurance: stepData?.insurance || "",
    });

    const handleChange = (e) => {
        const newData = e.target.value != data.insurance ? e.target.value : "";
        setData("insurance", newData);
    };

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.insurance-type-post"));
    };

    return (
        <InsuranceProposalsLayout
            auth={auth}
            formTitle="QUAL É A PROPOSTA DE SEGURO?"
            formSubtitle="Relembramos ser possível vendermos mais produtos
    fazendo venda cruzada, assim protegemos ainda mais o
    nosso cliente."
        >
            <div className="inline-flex">
                <span className="text-lf-blue uppercase font-bold">
                    Tipo de Seguro
                </span>
                <span className="text-lf-orange uppercase font-bold">*</span>
            </div>

            <form onSubmit={submit}>
                <InputError
                    className="mt-1"
                    message={errors.insurance && "Escolha um tipo de seguro"}
                />

                <div className="mt-2">
                    {insurances.map((item, i) => (
                        <div key={i}>
                            <CheckboxInput
                                checked={data.insurance == item.id}
                                value={item.id}
                                onChange={handleChange}
                                name={item.name}
                            />
                        </div>
                    ))}
                </div>

                <BackButton previousRoute={previousRoute} />

                <PrimaryButton disabled={processing} className="mt-5 ml-2">
                    Seguinte
                </PrimaryButton>
            </form>
        </InsuranceProposalsLayout>
    );
}
