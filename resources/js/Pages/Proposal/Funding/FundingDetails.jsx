import { useState, useEffect } from "react";
import FundingProposalsLayout from "@/Layouts/FundingProposalsLayout";
import { useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import BackButton from "@/Components/BackButton";
import MonetaryInput from "@/Components/MonetaryInput";
import CheckboxInput from "@/Components/CheckboxInput";
import { handleToast } from "@/Components/toast";
import { saveDraftFromSession, isLocalStorageAvailable } from "@/Utils/draftStorage";

export default function FundingDetails({ auth, stepData, previousRoute }) {
    const { data, setData, post, processing, errors } = useForm({
        requested_capital: stepData?.requested_capital || "",
        financing_type: stepData?.financing_type || "",
        down_payment: stepData?.down_payment || "",
        acquisition_value: stepData?.acquisition_value || "",
        notes: stepData?.notes || "",
    });

    const [useMaxCapital, setUseMaxCapital] = useState(
        stepData?.requested_capital === "9999999" || stepData?.requested_capital === 9999999
    );

    useEffect(() => {
        if (useMaxCapital) {
            setData("requested_capital", "9999999");
        }
    }, [useMaxCapital]);

    const handleMaxCapitalChange = (e) => {
        const isChecked = e.target.checked;
        setUseMaxCapital(isChecked);
        setData("requested_capital", isChecked ? "9999999" : "");
    };

    const submit = (e) => {
        e.preventDefault();
        if (useMaxCapital) {
            setData("requested_capital", "9999999");
        }
        post(route("proposal.funding-details-post"));
    };

    return (
        <FundingProposalsLayout auth={auth} formTitle="Dados do Financiamento">
            <form onSubmit={submit}>
                <div className="flex flex-col gap-5">
                    <div>
                        {!useMaxCapital && (
                            <MonetaryInput
                                id="requested_capital"
                                name="requested_capital"
                                title="Capital requisitado"
                                value={data.requested_capital}
                                onChange={(e) => setData("requested_capital", e.target.value)}
                                errorMessage={errors.requested_capital && "Insira o capital requisitado"}
                            />
                        )}
                        <div className={!useMaxCapital ? "mt-2" : ""}>
                            <CheckboxInput
                                name="use_max_capital"
                                labelName="Máximo capital possível"
                                checked={useMaxCapital}
                                onChange={handleMaxCapitalChange}
                            />
                        </div>
                    </div>

                    <div>
                        <label htmlFor="financing_type" className="block text-sm font-medium text-gray-700 mb-1">
                            Tipo de Financiamento
                        </label>
                        <select
                            id="financing_type"
                            name="financing_type"
                            value={data.financing_type}
                            onChange={(e) => setData("financing_type", e.target.value)}
                            className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-primary focus:ring-primary sm:text-sm"
                        >
                            <option value="">— Selecionar —</option>
                            <option value="Financiamento a 100%">Financiamento a 100%</option>
                            <option value="Nova Aquisição">Nova Aquisição</option>
                            <option value="Transferência">Transferência</option>
                            <option value="Crédito Pessoal">Crédito Pessoal</option>
                            <option value="Crédito ao Consumo">Crédito ao Consumo (Novo Banco)</option>
                        </select>
                        {errors.financing_type && (
                            <p className="mt-1 text-sm text-red-600">{errors.financing_type}</p>
                        )}
                    </div>

                    <MonetaryInput
                        id="down_payment"
                        name="down_payment"
                        title="Valor de Entrada"
                        value={data.down_payment}
                        onChange={(e) => setData("down_payment", e.target.value)}
                        errorMessage={errors.down_payment && "Valor de entrada inválido"}
                    />

                    <MonetaryInput
                        id="acquisition_value"
                        name="acquisition_value"
                        title="Valor de Aquisição"
                        value={data.acquisition_value}
                        onChange={(e) => setData("acquisition_value", e.target.value)}
                        errorMessage={errors.acquisition_value && "Valor de aquisição inválido"}
                    />

                    <div>
                        <label htmlFor="notes" className="block text-sm font-medium text-gray-700 mb-1">
                            Notas sobre o processo
                        </label>
                        <textarea
                            id="notes"
                            name="notes"
                            value={data.notes}
                            onChange={(e) => setData("notes", e.target.value)}
                            rows={4}
                            className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-primary focus:ring-primary sm:text-sm resize-none"
                            placeholder="Opcional"
                        />
                        {errors.notes && (
                            <p className="mt-1 text-sm text-red-600">{errors.notes}</p>
                        )}
                    </div>
                </div>

                <div className="flex flex-wrap gap-2 mt-5">
                    <BackButton previousRoute={previousRoute} />
                    <SecondaryButton
                        type="button"
                        onClick={async (e) => {
                            e.preventDefault();
                            if (!isLocalStorageAvailable()) {
                                handleToast({
                                    message: "O armazenamento local não está disponível. Não é possível guardar rascunhos.",
                                    type: "error",
                                });
                                return;
                            }
                            try {
                                await saveDraftFromSession(data, "proposal.funding-details");
                                handleToast({
                                    message: "Rascunho guardado localmente com sucesso!",
                                    type: "success",
                                });
                            } catch (error) {
                                handleToast({
                                    message: "Erro ao guardar rascunho: " + error.message,
                                    type: "error",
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
        </FundingProposalsLayout>
    );
}
