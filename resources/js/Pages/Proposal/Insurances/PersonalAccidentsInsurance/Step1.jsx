import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import { useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import TextInput from "@/Components/TextInput";
import NotesInput from "@/Components/Proposals/NotesInput";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import MultipleSelectionInput from "@/Components/MultipleSelectionInput";
import BackButton from "@/Components/BackButton";
import SuccessPopup from "@/Components/Proposals/SuccessPopup";
import { useState } from "react";


export default function PersonalAccidentsInsuranceStep1Form({
    auth,
    payment_splittings,
    risks,
    coverages,
    coverages_plans,
}) {
    const { data, setData, post, processing, errors } = useForm({
        risk: "",
        payment_splitting: "",
        selected_coverages: [],
        iban: "",
        coverages_plan: "",
        notes: "",
    });

    const [showSuccessPopup, setShowSuccessPopup] = useState(false);

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.personal-accidents-insurance-step-1-post"), {
            onSuccess: () => {
                console.log("Form submitted successfully!");
                setShowSuccessPopup(true);
                // Additional success handling (if needed)
            },
        });
    };

    return (
        <InsuranceProposalsLayout
            auth={auth}
            formTitle="SEGURO DE ACIDENTES PESSOAIS GLOBAL"
        >
            <SuccessPopup isOpen={showSuccessPopup} />

            <form onSubmit={submit}>
                <div className="flex flex-col gap-5">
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

                    <SingleSelectionInput
                        options={risks}
                        title="Risco a abranger pelas coberturas"
                        errorMessage={errors.risk && "Escolha um dos riscos"}
                        onChange={(data) => setData("risk", data)}
                        eloquent
                    />

                    <SingleSelectionInput
                        options={coverages_plans}
                        title="Plano de Coberturas"
                        onChange={(data) => setData("coverages_plan", data)}
                        errorMessage={
                            errors.coverages_plan && "Escolha um dos planos"
                        }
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

                <BackButton />

                <PrimaryButton disabled={processing} className="mt-5 ml-2">
                    Seguinte
                </PrimaryButton>
            </form>
        </InsuranceProposalsLayout>
    );
}
