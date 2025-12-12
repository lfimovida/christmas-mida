import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import { useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import TextInput from "@/Components/TextInput";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import BackButton from "@/Components/BackButton";
import { useState } from "react";
import SuccessPopup from "@/Components/Proposals/SuccessPopup";

export default function HealthHospitalizationInsuranceStep1Form({
    auth,
    payment_splittings,
    coverages_plans,
    stepData,
    previousRoute
}) {
    const { data, setData, post, processing, errors } = useForm({
        iban: stepData?.iban || "",
        payment_splitting: stepData?.payment_splitting || "",
        coverages_plan: stepData?.coverages_plan || "",
    });

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.health-hospitalization-insurance-step-1-post"));
    };

    const [showSuccessPopup, setShowSuccessPopup] = useState(false);

    return (
        <InsuranceProposalsLayout
            auth={auth}
            formTitle="Seguro de Saúde e Hospitalização"
        >
            <SuccessPopup
                isOpen={showSuccessPopup}
                onClose={() => setShowSuccessPopup(false)}
            />

            <form onSubmit={submit}>
                <div className="flex flex-col gap-5">
                    <TextInput
                        id="iban"
                        type="text"
                        name="iban"
                        title="Iban"
                        value={data.iban}
                        onChange={(e) => setData("iban", e.target.value)}
                        errorMessage={errors.iban && "Insira o IBAN"}
                    />

                    <SingleSelectionInput
                        options={payment_splittings}
                        title="Fracionamento"
                        errorMessage={
                            errors.payment_splitting &&
                            "Escolha um dos fracionamentos"
                        }
                        onChange={(data) => setData("payment_splitting", data)}
                        value={data.payment_splitting}
                        eloquent
                    />

                    <SingleSelectionInput
                        options={coverages_plans}
                        title="Plano de Coberturas"
                        onChange={(data) => setData("coverages_plan", data)}
                        errorMessage={
                            errors.coverages_plan && "Escolha um dos planos"
                        }
                        value={data.coverages_plan}
                        eloquent
                    />
                </div>

                <BackButton previousRoute={previousRoute} />

                <PrimaryButton disabled={processing} className="mt-5 ml-2">
                    Seguinte
                </PrimaryButton>
            </form>
        </InsuranceProposalsLayout>
    );
}
