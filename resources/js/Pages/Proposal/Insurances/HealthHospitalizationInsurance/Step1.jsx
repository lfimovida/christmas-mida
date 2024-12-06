import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import { Link, useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TextInput from "@/Components/TextInput";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import BackButton from "@/Components/BackButton";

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
                        eloquent
                    />

                    <SingleSelectionInput
                        options={coverages_plans}
                        title="Plano de Coberturas"
                        onChange={(data) => setData("coverages_plan", data)}
                        hasError={
                            errors.coverage_plan && "Escolha um dos planos"
                        }
                        eloquent
                    />
                </div>

                <BackButton />

                <PrimaryButton disabled={processing} className="mt-5 ml-2">
                    Seguinte
                </PrimaryButton>
            </form>
        </InsuranceProposalsLayout>
    );
}
