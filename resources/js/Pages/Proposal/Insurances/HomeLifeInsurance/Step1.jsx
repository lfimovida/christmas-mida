import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import { useForm, router } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import { handleToast } from "@/Components/toast";
import { saveDraftFromSession, isLocalStorageAvailable } from "@/utils/draftStorage";
import TextInput from "@/Components/TextInput";
import DateInput from "@/Components/DateInput";
import NotesInput from "@/Components/Proposals/NotesInput";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import MultipleSelectionInput from "@/Components/MultipleSelectionInput";
import TextAreaInput from "@/Components/TextAreaInput";
import BackButton from "@/Components/BackButton";
import MonetaryInputWithEuro from "@/Components/MonetaryInputWithEuro";
import { fillFormWithTestData } from "@/utils/testDataFiller";

export default function HomeLifeInsuranceStep1Form({
    auth,
    payment_splittings,
    coverages,
    insurance_types,
    stepData,
    previousRoute,
}) {
    const { data, setData, post, processing, errors } = useForm({
        type: stepData?.type || stepData?.type || "",
        loan_deadline: stepData?.loan_deadline || "",
        payment_splitting: stepData?.payment_splitting || "",
        credit_amount: stepData?.credit_amount || "",
        creditor_bank: stepData?.creditor_bank || "",
        credits_number: stepData?.credits_number || "",
        policies_number: stepData?.policies_number || "",
        iban: stepData?.iban || "",
        start_date: stepData?.start_date || "",
        selected_coverages: stepData?.selected_coverages || [],
        notes: stepData?.notes || "",
    });

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.home-life-insurance-step-1-post"));
    };

    const handleFillTestData = () => {
        fillFormWithTestData(setData, 'homeLifeInsuranceStep1', {
            insurance_types: insurance_types,
            payment_splittings: payment_splittings,
            coverages: coverages
        }, data);
    };

    return (
        <InsuranceProposalsLayout
            auth={auth}
            formTitle="Seguro de Vida Habitação"
            onFillTestData={handleFillTestData}
        >
            <form onSubmit={submit}>
                <div className="flex flex-col gap-5">
                    <SingleSelectionInput
                        title="É transferência ou seguro novo"
                        options={insurance_types}
                        value={data.type}
                        onChange={(data) => setData("type", data)}
                        errorMessage={errors.type && "Seleciona uma das opções"}
                        eloquent
                    />

                    <TextInput
                        id="loan_deadline"
                        type="text"
                        name="loan_deadline"
                        title="Prazo para o final do empréstimo"
                        value={data.loan_deadline}
                        onChange={(e) =>
                            setData("loan_deadline", e.target.value)
                        }
                        errorMessage={
                            errors.loan_deadline &&
                            "Insira o prazo para o final do empréstimo"
                        }
                    />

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

                    <MonetaryInputWithEuro
                        id="credit_amount"
                        name="credit_amount"
                        title="Valor do crédito em dívida"
                        value={data.credit_amount}
                        onChange={(e) =>
                            setData("credit_amount", e.target.value)
                        }
                        errorMessage={
                            errors.credit_amount &&
                            "Insira o valor do crédito em dívida"
                        }
                    />

                    <TextInput
                        id="creditor_bank"
                        type="text"
                        name="creditor_bank"
                        title="Banco Credor"
                        value={data.creditor_bank}
                        onChange={(e) =>
                            setData("creditor_bank", e.target.value)
                        }
                        errorMessage={
                            errors.creditor_bank && "Insira o banco credor"
                        }
                    />

                    <TextAreaInput
                        id="credits_number"
                        type="text"
                        name="credits_number"
                        title="NÚMERO DO(S) CRÉDITOS"
                        value={data.credits_number}
                        optional
                        onChange={(e) =>
                            setData("credits_number", e.target.value)
                        }
                    />

                    <TextAreaInput
                        id="policies_number"
                        type="text"
                        name="policies_number"
                        title="NÚMERO DA(S) APÓLICES"
                        value={data.policies_number}
                        optional
                        onChange={(e) =>
                            setData("policies_number", e.target.value)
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
                            className={`bg-gray-200 text-primary p-4 ${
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

                <div className="flex gap-2 mt-5">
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
                                await saveDraftFromSession(data, 'proposal.home-life-insurance-step-1');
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
