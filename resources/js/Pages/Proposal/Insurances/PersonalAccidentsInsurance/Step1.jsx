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

export default function PersonalAccidentsInsuranceStep1Form({
    auth,
    payment_splittings,
    risks,
    coverages,
    coverages_plans,
    stepData,
    previousRoute
}) {
    const { data, setData, post, processing, errors } = useForm({
        risk: stepData?.risk || "",
        payment_splitting: stepData?.payment_splitting || "",
        selected_coverages: stepData?.selected_coverages || [],
        iban: stepData?.iban || "",
        start_date: stepData?.start_date || "",
        coverages_plan: stepData?.coverages_plan || "",
        notes: stepData?.notes || "",
    });

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.personal-accidents-insurance-step-1-post"));
    };

    const handleFillTestData = () => {
        fillFormWithTestData(setData, 'personalAccidentsInsuranceStep1', {
            payment_splittings: payment_splittings,
            risks: risks,
            coverages: coverages,
            coverages_plans: coverages_plans
        }, data);
    };

    return (
        <InsuranceProposalsLayout
            auth={auth}
            formTitle="SEGURO DE ACIDENTES PESSOAIS GLOBAL"
            onFillTestData={handleFillTestData}
        >
            <form onSubmit={submit}>
                <div className="flex flex-col gap-5">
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

                    <SingleSelectionInput
                        options={risks}
                        title="Risco a abranger pelas coberturas"
                        value={data.risk}
                        errorMessage={errors.risk && "Escolha um dos riscos"}
                        onChange={(data) => setData("risk", data)}
                        eloquent
                    />

                    <SingleSelectionInput
                        options={coverages_plans}
                        title="Plano de Coberturas"
                        value={data.coverages_plan}
                        onChange={(data) => setData("coverages_plan", data)}
                        errorMessage={
                            errors.coverages_plan && "Escolha um dos planos"
                        }
                        eloquent
                        tooltipContent={
                            <div className="text-left space-y-3">
                                <div>
                                    <h4 className="font-bold mb-2">Coberturas Base:</h4>
                                    <ul className="text-xs space-y-1 ml-2">
                                        <li><strong>Morte ou Invalidez Permanente:</strong> S: 25.000€, M: 50.000€, L: 100.000€, XL: 250.000€</li>
                                        <li><strong>Despesas de Tratamento:</strong> S: 1.750€, M: 2.500€, L: 5.000€, XL: 10.000€ (Franquia: 50€/sinistro)</li>
                                        <li><strong>Incapacidade Temporária - Internamento:</strong> M: 50€, L: 75€, XL: 100€ (Franquia: 3 noites)</li>
                                        <li><strong>Incapacidade Temporária - Convalescença:</strong> M: 25€, L: 37,5€, XL: 50€</li>
                                        <li><strong>Internamento UCI:</strong> M: 100€, L: 150€, XL: 200€ (Franquia: 3 noites)</li>
                                        <li><strong>Fractura de Ossos:</strong> 500€ (todos os planos)</li>
                                        <li><strong>Despesas de Funeral:</strong> S: 1.750€, M: 2.500€, L: 5.000€, XL: 10.000€</li>
                                        <li><strong>Médico online:</strong> Incluído (todos os planos)</li>
                                    </ul>
                                </div>
                                <div>
                                    <h4 className="font-bold mb-2">Garantia Complementar Internacional (Opcional):</h4>
                                    <ul className="text-xs space-y-1 ml-2">
                                        <li><strong>Despesas de Repatriamento:</strong> S: 1.750€, M: 2.500€, L: 5.000€, XL: 10.000€</li>
                                        <li><strong>Assistência no Estrangeiro:</strong> Incluído</li>
                                        <li><strong>Doença Súbita no Estrangeiro:</strong> Incluído</li>
                                    </ul>
                                </div>
                                <div>
                                    <h4 className="font-bold mb-2">Garantia Complementar Integral (Opcional):</h4>
                                    <ul className="text-xs space-y-1 ml-2">
                                        <li><strong>Desportos Radicais:</strong> Incluído (Franquia: 100€/sinistro)</li>
                                        <li><strong>Veículos Motorizados de Duas Rodas:</strong> Incluído (Franquia: 100€/sinistro)</li>
                                    </ul>
                                </div>
                            </div>
                        }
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
                                await saveDraftFromSession(data, 'proposal.personal-accidents-insurance-step-1');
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
