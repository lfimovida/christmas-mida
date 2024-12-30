import { useForm } from "@inertiajs/react";
import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import BackButton from "@/Components/BackButton";

export default function PolicyholderQuestion({ auth, stepData, previousRoute }) {
    const { setData, post, processing, errors } = useForm({
        is_first_insured: stepData?.is_first_insured || "",
    });

    const handleChange = (data) => {
        if (data == "Sim") {
            setData("is_first_insured", true);
        } else if (data == "Não") {
            setData("is_first_insured", false);
        } else {
            setData("is_first_insured", "");
        }
    };

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.policyholder-question-post"));
    };

    return (
        <InsuranceProposalsLayout
            auth={auth}
            formTitle="A TUA CARTEIRA ESTÁ A AUMENTAR, PARABÉNS!"
        >
            <form onSubmit={submit}>
                <SingleSelectionInput
                    options={["Sim", "Não"]}
                    title="O tomador é a primeira pessoa segura?"
                    onChange={handleChange}
                    errorMessage={
                        errors.is_first_insured && "Escolha uma das opções"
                    }
                />

                <BackButton previousRoute={previousRoute} />

                <PrimaryButton disabled={processing} className="mt-5 ml-2">
                    Seguinte
                </PrimaryButton>
            </form>
        </InsuranceProposalsLayout>
    );
}
