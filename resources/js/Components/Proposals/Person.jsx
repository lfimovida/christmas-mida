import { useForm, router } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TextInput from "@/Components/TextInput";
import TextAreaInput from "@/Components/TextAreaInput";
import DateInput from "@/Components/DateInput";
import PhoneNumberInput from "@/Components/PhoneNumberInput";
import NumberInput from "@/Components/NumberInput";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import BackButton from "@/Components/BackButton";
import { handleToast } from "@/Components/toast";
import { saveDraft, isLocalStorageAvailable } from "@/utils/draftStorage";

export default function Person({
    genders,
    allowMoreInsuredPersons,
    stepData,
    previousRoute,
    currentInsuredPerson,
    isPolicyHolder,
}) {
    // Initialize useForm for the current insured person
    const { data, setData, post, processing, errors, reset } = useForm({
        name: stepData?.name || "",
        taxpayer_number: stepData?.taxpayer_number || "",
        citizen_card: stepData?.citizen_card || "",
        citizen_card_expiration: stepData?.citizen_card_expiration || "",
        birth_date: stepData?.birth_date || "",
        citizenship: stepData?.citizenship || "",
        gender: stepData?.gender || "",
        email: stepData?.email || "",
        phone_number: stepData?.phone_number || "",
        address: stepData?.address || "",
        zip_code: stepData?.zip_code || "",
        marital_status: stepData?.marital_status || "",
        profession: stepData?.profession || "",
        weight: stepData?.weight || "",
        height: stepData?.height || "",
        health_issues: stepData?.health_issues || "",
        add_new_insured_person: null,
    });

    // Map stored boolean/null to the string options used by the UI
    const addNewInsuredPersonDisplayValue = () => {
        if (data.add_new_insured_person === true) return "Sim";
        if (data.add_new_insured_person === false) return "Não";
        return "";
    };

    const handleNewInsuredPersonChoice = (data) => {
        if (data == "Sim") {
            setData("add_new_insured_person", true);
        } else if (data == "Não") {
            setData("add_new_insured_person", false);
        } else {
            setData("add_new_insured_person", "");
        }
    };

    const getPostRoute = () => {
        if (isPolicyHolder) return route("proposal.policyholder-post");
        else if (currentInsuredPerson === 1)
            return route("proposal.first-insured-person-post");
        else if (currentInsuredPerson === 2)
            return route("proposal.second-insured-person-post");
        else if (currentInsuredPerson === 3)
            return route("proposal.third-insured-person-post");
        else if (currentInsuredPerson === 4)
            return route("proposal.fourth-insured-person-post");
    };

    const submit = (e) => {
        e.preventDefault();
        post(getPostRoute(), {
            onSuccess: () => {
                reset();
            },
        });
    };

    return (
        <form onSubmit={submit}>
            <div className="flex flex-col gap-5">
                <TextInput
                    id="name"
                    type="text"
                    name="name"
                    value={data.name}
                    title="Nome completo"
                    placeholder="Ex: João Silva"
                    onChange={(e) => setData("name", e.target.value)}
                    errorMessage={errors.name && "Insira o nome completo"}
                />

                <NumberInput
                    id="taxpayer_number"
                    name="taxpayer_number"
                    title="NIF"
                    value={data.taxpayer_number}
                    placeholder="9 dígitos"
                    className="mt-1 block w-full"
                    onChange={(e) => setData("taxpayer_number", e.target.value)}
                    errorMessage={errors.taxpayer_number && "Insira o NIF"}
                />

                <TextInput
                    id="citizen_card"
                    type="text"
                    name="citizen_card"
                    title="Número do C.C"
                    value={data.citizen_card}
                    placeholder="Ex: 12345678"
                    onChange={(e) => setData("citizen_card", e.target.value)}
                    errorMessage={
                        errors.citizen_card &&
                        "Insira o número do cartão de cidadão"
                    }
                />

                <DateInput
                    title="Validade do C.C"
                    name="citizen_card_expiration"
                    value={data.citizen_card_expiration}
                    onChange={(e) =>
                        setData("citizen_card_expiration", e.target.value)
                    }
                    errorMessage={
                        errors.citizen_card_expiration &&
                        "Insira a validade do cartão de cidadão"
                    }
                />

                <DateInput
                    title="Data de Nascimento"
                    name="birth_date"
                    value={data.birth_date}
                    onChange={(e) => setData("birth_date", e.target.value)}
                    errorMessage={
                        errors.citizenship && "Insira a data de nascimento"
                    }
                />

                <TextInput
                    id="citizenship"
                    type="text"
                    name="citizenship"
                    value={data.citizenship}
                    title="Nacionalidade"
                    placeholder="Ex: Portuguesa"
                    onChange={(e) => setData("citizenship", e.target.value)}
                    errorMessage={
                        errors.citizenship && "Insira a nacionalidade"
                    }
                />

                <SingleSelectionInput
                    options={genders}
                    title="Género"
                    value={data.gender}
                    onChange={(data) => setData("gender", data)}
                    errorMessage={errors.gender && "Escolha um género"}
                    eloquent
                />

                <TextInput
                    id="email"
                    type="email"
                    name="email"
                    value={data.email}
                    title="EMAIL"
                    placeholder="O email tem de ser o sempre diferente do tomador e da 2ª pessoa seguro"
                    onChange={(e) => setData("email", e.target.value)}
                    errorMessage={errors.email && "Insira o seu email"}
                />
                <PhoneNumberInput
                    id="phone_number"
                    name="phone_number"
                    title="Contato Telefónico"
                    value={data.phone_number}
                    placeholder="O número de telemóvel tem ser diferente do tomador e da 2ª pessoa segura"
                    onChange={(e) => setData("phone_number", e.target.value)}
                    errorMessage={
                        errors.phone_number &&
                        "Insira o seu número de telemóvel"
                    }
                />

                <TextInput
                    id="address"
                    type="text"
                    name="address"
                    title="MORADA COMPLETA"
                    value={data.address}
                    placeholder="Se a morada for a mesma: Mesma do tomador"
                    onChange={(e) => setData("address", e.target.value)}
                    errorMessage={errors.address && "Insira a sua morada"}
                />

                <TextInput
                    id="zip_code"
                    type="text"
                    name="zip_code"
                    title="CÓDIGO POSTAL"
                    value={data.zip_code}
                    placeholder="Se o código postal for o mesmo escreve: Mesmo do tomador"
                    onChange={(e) => setData("zip_code", e.target.value)}
                    errorMessage={
                        errors.zip_code && "Insira o seu código postal"
                    }
                />

                <TextInput
                    id="marital_status"
                    type="text"
                    name="marital_status"
                    value={data.marital_status}
                    title="ESTADO CIVIL"
                    placeholder="Ex: Solteiro, Casado, etc."
                    onChange={(e) => setData("marital_status", e.target.value)}
                    errorMessage={
                        errors.marital_status && "Insira o seu estado civil"
                    }
                />

                <TextInput
                    id="profession"
                    type="text"
                    name="profession"
                    title="PROFISSÃO"
                    value={data.profession}
                    placeholder="Ex: Engenheiro, Médico, etc."
                    onChange={(e) => setData("profession", e.target.value)}
                    errorMessage={errors.profession && "Insira a sua profissão"}
                />
                <TextInput
                    id="weight"
                    type="text"
                    name="weight"
                    title="Peso"
                    value={data.weight}
                    placeholder="kg"
                    onChange={(e) => setData("weight", e.target.value)}
                    errorMessage={errors.weight && "Insira o seu peso"}
                />

                <TextInput
                    id="height"
                    type="text"
                    name="height"
                    title="Altura"
                    value={data.height}
                    placeholder="cm"
                    onChange={(e) => setData("height", e.target.value)}
                    errorMessage={errors.height && "Insira a sua altura"}
                />

                <TextAreaInput
                    id="health_issues"
                    type="text"
                    name="health_issues"
                    title="PROBLEMA DE SAÚDE"
                    value={data.health_issues}
                    placeholder="Toda a verdade sobre as patologias devem ser descritas aqui"
                    onChange={(e) => setData("health_issues", e.target.value)}
                    errorMessage={
                        errors.health_issues &&
                        "Insira os seus problemas de saúde"
                    }
                />

                {allowMoreInsuredPersons && (
                    <div className="mt-2">
                        <SingleSelectionInput
                            key={`more-insured-${currentInsuredPerson}`}
                            options={["Sim", "Não"]}
                            errorMessage={
                                errors.add_new_insured_person &&
                                "Escolha uma das opções"
                            }
                            title={`Adicionar ${
                                currentInsuredPerson + 1
                            }ª pessoa segura`}
                            onChange={handleNewInsuredPersonChoice}
                            value={addNewInsuredPersonDisplayValue()}
                        />
                    </div>
                )}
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
                            // Get current session data from server
                            const response = await fetch(route('proposal.session-data'));
                            const sessionData = await response.json();
                            
                            // Merge current form data with session data
                            const stepKey = isPolicyHolder 
                                ? 'proposal.policyholder' 
                                : `proposal.${currentInsuredPerson === 1 ? 'first' : 'second'}-insured-person`;
                            
                            const proposalData = {
                                steps: {
                                    ...(sessionData.steps || {}),
                                    [stepKey]: data
                                },
                                creator_id: sessionData.creator_id || null
                            };
                            
                            saveDraft(proposalData);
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
    );
}
