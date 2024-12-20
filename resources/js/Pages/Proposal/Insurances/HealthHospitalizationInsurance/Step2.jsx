import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import { Link, useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import NotesInput from "@/Components/Proposals/NotesInput";
import MultipleSelectionInput from "@/Components/MultipleSelectionInput";
import { useState } from "react";
import SuccessPopup from "@/Components/Proposals/SuccessPopup";

export default function HealthHospitalizationInsuranceStep2Form({
    auth,
    coverage_plan,
    coverages,
}) {
    const { data, setData, post, processing, errors } = useForm({
        selected_coverages: [],
        notes: "",
    });

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.health-hospitalization-insurance-step-2-post"), {
            onSuccess: () => {
                console.log("Form submitted successfully!");
                setShowSuccessPopup(true);
                // Additional success handling (if needed)
            },
        });
    };

    const [showSuccessPopup, setShowSuccessPopup] = useState(false);

    return (
        <InsuranceProposalsLayout auth={auth} formTitle={coverage_plan}>
            <SuccessPopup isOpen={showSuccessPopup} />

            <form onSubmit={submit}>
                <div className="flex flex-col gap-5">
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

                <Link
                    href={route(
                        "proposal.health-hospitalization-insurance-step-1"
                    )}
                >
                    <SecondaryButton>Anterior</SecondaryButton>
                </Link>

                <PrimaryButton disabled={processing} className="mt-5 ml-2">
                    Seguinte
                </PrimaryButton>
            </form>
        </InsuranceProposalsLayout>
    );
}
