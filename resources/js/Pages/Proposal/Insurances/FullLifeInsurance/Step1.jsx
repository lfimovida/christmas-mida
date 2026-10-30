import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import { useForm, router } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import { handleToast } from "@/Components/toast";
import { saveDraftFromSession, isLocalStorageAvailable } from "@/Utils/draftStorage";
import TextInput from "@/Components/TextInput";
import DateInput from "@/Components/DateInput";
import NotesInput from "@/Components/Proposals/NotesInput";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import MultipleSelectionInput from "@/Components/MultipleSelectionInput";
import BackButton from "@/Components/BackButton";
import { fillFormWithTestData } from "@/Utils/testDataFiller";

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
        start_date: stepData?.start_date || "",
        notes: stepData?.notes || "",
    });

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.full-life-insurance-step-1-post"));
    };

    const handleFillTestData = () => {
        fillFormWithTestData(setData, 'fullLifeInsuranceStep1', {
            payment_splittings: payment_splittings,
            coverages: coverages
        }, data);
    };

    return (
        <InsuranceProposalsLayout 
            auth={auth} 
            formTitle="SEGURO DE VIDA PLENO"
            onFillTestData={handleFillTestData}
        >
            <form onSubmit={submit}>
                <div className="flex flex-col gap-5">
                    <TextInput
                        id="insured_amount"
                        type="text"
                        name="insured_amount"
                        title="CAPITAL SEGURO"
                        value={data.insured_amount}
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
                        value={data.payment_splitting}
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
                        value={data.selected_coverages}
                        onChange={(data) => setData("selected_coverages", data)}
                        errorMessage={
                            errors.selected_coverages &&
                            "Escolha uma das coberturas"
                        }
                        eloquent
                    />

                    <NotesInput value={data.notes} onChange={(data) => setData("notes", data)} />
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
                                await saveDraftFromSession(data, 'proposal.full-life-insurance-step-1');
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
