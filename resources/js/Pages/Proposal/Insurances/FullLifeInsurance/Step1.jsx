import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import { useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import TextInput from "@/Components/TextInput";
import NotesInput from "@/Components/Proposals/NotesInput";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import MultipleSelectionInput from "@/Components/MultipleSelectionInput";
import BackButton from "@/Components/BackButton";
import { useState } from "react";
import SuccessPopup from "@/Components/Proposals/SuccessPopup";

export default function FullLifeInsuranceStep1Form({
    auth,
    payment_splittings,
    coverages,
    stepData,
    previousRoute
}) {
    const { data, setData, post, processing, errors } = useForm({
        insured_amount: stepData?.insured_amount || "",
        payment_splitting: stepData?.payment_splitting || "",
        iban: stepData?.iban || "",
        selected_coverages: stepData?.selected_coverages || [],
        notes: stepData?.notes || "",
    });

    const [showSuccessPopup, setShowSuccessPopup] = useState(false);

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.full-life-insurance-step-1-post"), {
            onSuccess: () => {
                console.log("Form submitted successfully!");
                setShowSuccessPopup(true);
            },
        });
    };

    return (
        <InsuranceProposalsLayout auth={auth} formTitle="SEGURO DE VIDA PLENO">
            <SuccessPopup
                isOpen={showSuccessPopup}
                onClose={() => setShowSuccessPopup(false)}
            />

            <form onSubmit={submit}>
                <div className="flex flex-col gap-5">
                    <TextInput
                        id="insured_amount"
                        type="text"
                        name="insured_amount"
                        title="CAPITAL SEGURO"
                        onChange={(e) =>
                            setData("insured_amount", e.target.value)
                        }
                        errorMessage={
                            errors.insured_amount && "Insira o capital seguro"
                        }
                    />

                    <TextInput
                        id="iban"
                        type="text"
                        name="iban"
                        title="IBAN"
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
                        eloquent
                    />

                    <MultipleSelectionInput
                        options={coverages}
                        title="Coberturas Contratadas"
                        onChange={(data) => setData("selected_coverages", data)}
                        errorMessage={
                            errors.selected_coverages &&
                            "Escolha uma das coberturas"
                        }
                        eloquent
                    />

                    <NotesInput onChange={(data) => setData("notes", data)} />
                </div>

                <BackButton previousRoute={previousRoute} />

                <PrimaryButton disabled={processing} className="mt-5 ml-2">
                    Seguinte
                </PrimaryButton>
            </form>
        </InsuranceProposalsLayout>
    );
}
