import InputError from "@/Components/InputError";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link, useForm, router } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TitleSection from "@/Components/TitleSection";
import CheckboxInput from "@/Components/CheckboxInput";
import BackButton from "@/Components/BackButton";
import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import { handleToast } from "@/Components/toast";
import { saveDraftFromSession, isLocalStorageAvailable } from "@/Utils/draftStorage";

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
                <span className="text-primary uppercase font-bold">
                    Tipo de Seguro
                </span>
                <span className="text-accent-ink uppercase font-bold">*</span>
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

                <div className="flex flex-wrap gap-2 mt-5">
                    <BackButton previousRoute={previousRoute} />
                    <SecondaryButton 
                        type="button" 
                        onClick={async (e) => {
                            e.preventDefault();
                            if (!isLocalStorageAvailable()) {
                                handleToast({
                                    message: 'O armazenamento local não está disponível. Não é possível guardar rascunhos.',
                                    type: 'error',
                                });
                                return;
                            }
                            
                            try {
                                await saveDraftFromSession(data, 'proposal.insurance-type');
                                handleToast({
                                    message: 'Rascunho guardado localmente com sucesso!',
                                    type: 'success',
                                });
                            } catch (error) {
                                handleToast({
                                    message: 'Erro ao guardar rascunho: ' + error.message,
                                    type: 'error',
                                });
                            }
                        }}
                        disabled={processing}
                    >
                        Guardar Rascunho
                    </SecondaryButton>
                    <PrimaryButton disabled={processing} className="ml-2">
                        Seguinte
                    </PrimaryButton>
                </div>
            </form>
        </InsuranceProposalsLayout>
    );
}
