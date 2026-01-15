import { useState, useEffect } from "react";
import FundingProposalsLayout from "@/Layouts/FundingProposalsLayout";
import { useForm, router } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TextInput from "@/Components/TextInput";
import BackButton from "@/Components/BackButton";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import DateInput from "@/Components/DateInput";
import PhoneNumberInput from "@/Components/PhoneNumberInput";
import MonetaryInputWithEuro from "@/Components/MonetaryInputWithEuro";
import CheckboxInput from "@/Components/CheckboxInput";
import { handleToast } from "@/Components/toast";
import { saveDraftFromSession, isLocalStorageAvailable } from "@/utils/draftStorage";
import { fillFormWithTestData } from "@/utils/testDataFiller";

export default function FirstHolder({ auth, stepData, previousRoute }) {
    const { data, setData, post, processing, errors } = useForm({
        name: stepData?.name || "",
        birth_date: stepData?.birth_date || "",
        email: stepData?.email || "",
        phone_number: stepData?.phone_number || "",
        requested_capital: stepData?.requested_capital || "",
        add_next_holder: null,
    });

    const [useMaxCapital, setUseMaxCapital] = useState(
        stepData?.requested_capital === "9999999" || stepData?.requested_capital === 9999999
    );

    // Ensure requested_capital is set/cleared based on checkbox state
    useEffect(() => {
        if (useMaxCapital) {
            setData("requested_capital", "9999999");
        } else {
            // Clear the field when checkbox is unchecked
            setData("requested_capital", "");
        }
    }, [useMaxCapital, setData]);

    const handleNextHolderChoice = (data) => {
        if (data == "Sim") {
            setData("add_next_holder", true);
        } else if (data == "Não") {
            setData("add_next_holder", false);
        } else {
            setData("add_next_holder", null);
        }
    };

    const handleMaxCapitalChange = (e) => {
        const isChecked = e.target.checked;
        setUseMaxCapital(isChecked);

        if (isChecked) {
            setData("requested_capital", "9999999");
        } else {
            setData("requested_capital", "");
        }
    };

    const submit = (e) => {
        e.preventDefault();
        // Ensure max capital value is set before submission if checkbox is checked
        if (useMaxCapital) {
            setData("requested_capital", "9999999");
        }
        post(route("proposal.first-holder-post"));
    };

    const handleFillTestData = () => {
        fillFormWithTestData(setData, 'firstHolder', {}, data);
    };

    return (
        <FundingProposalsLayout
            auth={auth}
            formTitle="1º Titular"
            onFillTestData={handleFillTestData}
        >
            <form onSubmit={submit}>
                <div className="flex flex-col gap-5">
                    <TextInput
                        id="name"
                        type="text"
                        name="name"
                        value={data.name}
                        title="NOME DO CLIENTE"
                        onChange={(e) => setData("name", e.target.value)}
                        errorMessage={errors.name && "Insira o nome do cliente"}
                    />

                    <DateInput
                        id="birth_date"
                        name="birth_date"
                        title="Data de nascimento"
                        value={data.birth_date}
                        onChange={(e) =>
                            setData("birth_date", e.target.value)
                        }
                        errorMessage={
                            errors.birth_date &&
                            "Insira uma data de nascimento válida"
                        }
                    />

                    <TextInput
                        id="email"
                        type="text"
                        name="email"
                        value={data.email}
                        title="E-mail"
                        onChange={(e) => setData("email", e.target.value)}
                        errorMessage={errors.email && "Insira um e-mail válido"}
                    />

                    <PhoneNumberInput
                        id="phone_number"
                        name="phone_number"
                        title="Contato Telefónico"
                        value={data.phone_number}
                        onChange={(e) => setData("phone_number", e.target.value)}
                        errorMessage={
                            errors.phone_number &&
                            "Insira um número de telemóvel válido"
                        }
                    />

                    <div>
                        {!useMaxCapital && (
                            <MonetaryInputWithEuro
                                id="requested_capital"
                                name="requested_capital"
                                title="CAPITAL REQUISITADO"
                                value={data.requested_capital}
                                onChange={(e) =>
                                    setData("requested_capital", e.target.value)
                                }
                                errorMessage={
                                    errors.requested_capital &&
                                    "Insira o capital requisitado"
                                }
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

                    <div className="mt-2">
                        <SingleSelectionInput
                            options={["Sim", "Não"]}
                            title="Tem segundo titular?"
                            onChange={handleNextHolderChoice}
                            errorMessage={
                                errors.add_next_holder &&
                                "Escolha uma das opções"
                            }
                        />
                    </div>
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
                                await saveDraftFromSession(data, 'proposal.first-holder');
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
        </FundingProposalsLayout>
    );
}
