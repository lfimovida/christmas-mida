import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import { useForm, router } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TextInput from "@/Components/TextInput";
import DateInput from "@/Components/DateInput";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import BackButton from "@/Components/BackButton";
import { handleToast } from "@/Components/toast";
import { saveDraftFromSession, isLocalStorageAvailable } from "@/Utils/draftStorage";
import { fillFormWithTestData } from "@/Utils/testDataFiller";

export default function HealthHospitalizationInsuranceStep1Form({
    auth,
    payment_splittings,
    coverages_plans,
    stepData,
    previousRoute
}) {
    const { data, setData, post, processing, errors } = useForm({
        iban: stepData?.iban || "",
        start_date: stepData?.start_date || "",
        payment_splitting: stepData?.payment_splitting || "",
        coverages_plan: stepData?.coverages_plan || "",
    });

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.health-hospitalization-insurance-step-1-post"));
    };

    const handleFillTestData = () => {
        fillFormWithTestData(setData, 'healthHospitalizationStep1', {
            payment_splittings: payment_splittings,
            coverages_plans: coverages_plans
        }, data);
    };

    return (
        <InsuranceProposalsLayout
            auth={auth}
            formTitle="Seguro de Saúde e Hospitalização"
            onFillTestData={handleFillTestData}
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

                    <div className="w-full pb-2">
                        <label className="block text-sm font-semibold mb-2 uppercase">
                            Data de Início do Contrato
                        </label>
                        <DateInput
                            name="start_date"
                            className={`bg-neutral-100 text-primary p-4 ${
                                data.start_date !== "" && "font-semibold"
                            }`}
                            value={data.start_date}
                            onChange={(e) => setData("start_date", e.target.value)}
                            min={(() => {
                                const tomorrow = new Date();
                                tomorrow.setDate(tomorrow.getDate() + 1);
                                return tomorrow.toISOString().split('T')[0];
                            })()}
                        />
                        {errors.start_date && (
                            <p className="mt-1 text-sm text-red-600">
                                Insira a data de início do contrato
                            </p>
                        )}
                    </div>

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
                                await saveDraftFromSession(data, 'proposal.health-hospitalization-insurance-step-1');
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
