import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import { Link, useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import NotesInput from "@/Components/Proposals/NotesInput";
import MultipleSelectionInput from "@/Components/MultipleSelectionInput";
import { useState } from "react";

const Popup = ({ isOpen }) => {
    if (!isOpen) return null;

    return (
        <div className="fixed inset-0 bg-black bg-opacity-50 flex justify-center items-center z-50">
            <div className="bg-white w-1/2 rounded-lg shadow-lg overflow-hidden">
                <div className="flex flex-col md:flex-row">
                    <div className="flex-[1.5] py-12 pl-12 flex flex-col justify-center">
                        <p className="uppercase font-black text-5xl text-lf-blue">
                            Proposta emitida
                        </p>
                        <p className="text-black text-xl font-medium mt-2">
                            Estás um craque na emissão de propostas<br></br>
                            Continua com o bom trabalho!
                        </p>
                        <p className="text-black mt-2">
                            Estás um craque na emissão de propostas<br></br>
                            Continua com o bom trabalho!
                        </p>
                        <div>
                            <Link href={route("dashboard")}>
                                <PrimaryButton className="mt-2">
                                    Dashboard
                                </PrimaryButton>
                            </Link>
                        </div>
                    </div>

                    {/* Right Column */}
                    <div className="flex-[1.5]">
                        <img
                            src="/img/Festejar.png"
                            alt="Example"
                            className="w-full h-full object-cover"
                        />
                    </div>
                </div>
            </div>
        </div>
    );
};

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
            <Popup isOpen={showSuccessPopup} message="aaa" />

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
