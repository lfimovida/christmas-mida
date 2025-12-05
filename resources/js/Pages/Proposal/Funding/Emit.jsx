import FundingProposalsLayout from "@/Layouts/FundingProposalsLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import BackButton from "@/Components/BackButton";
import SuccessPopup from "@/Components/Proposals/SuccessPopup";
import { useState } from "react";
import { useForm } from "@inertiajs/react";

export default function Emit({ auth, month, previousRoute }) {
    const [showSuccessPopup, setShowSuccessPopup] = useState(false);

    const { post, processing } = useForm({});
    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.funding-emit-post"), {
            onSuccess: () => {
                console.log("Form submitted successfully!");
                setShowSuccessPopup(true);
            },
        });
    };

    return (
        <FundingProposalsLayout auth={auth}>
            <SuccessPopup
                isOpen={showSuccessPopup}
                onClose={() => setShowSuccessPopup(false)}
            />

            <div className="flex flex-col gap-5">
                <span className="text-primary uppercase font-bold">
                    Propostas de {month}
                </span>
                <span className="text-normal text-black">
                    Clique em enviar para terminar
                </span>
            </div>
            <div className="inline-flex mt-5">
                <BackButton previousRoute={previousRoute} />
                <form onSubmit={submit}>
                    <PrimaryButton disabled={processing} className="ml-2">
                        Enviar
                    </PrimaryButton>
                </form>
            </div>
        </FundingProposalsLayout>
    );
}
