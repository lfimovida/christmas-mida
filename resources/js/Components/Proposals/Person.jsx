import { useForm, router } from "@inertiajs/react";
import { useEffect, useRef, forwardRef, useImperativeHandle } from "react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TextInput from "@/Components/TextInput";
import TextAreaInput from "@/Components/TextAreaInput";
import DateInput from "@/Components/DateInput";
import PhoneNumberInput from "@/Components/PhoneNumberInput";
import NumberInput from "@/Components/NumberInput";
import NifInput from "@/Components/NifInput";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import SelectInput from "@/Components/SelectInput";
import BackButton from "@/Components/BackButton";
import { handleToast } from "@/Components/toast";
import { saveDraft, isLocalStorageAvailable } from "@/Utils/draftStorage";
import TestFillButton from "@/Components/TestFillButton";
import { fillFormWithTestData } from "@/Utils/testDataFiller";
import { COUNTRIES } from "@/data/countries";

const Person = forwardRef(function Person({
    genders,
    allowMoreInsuredPersons,
    stepData,
    previousRoute,
    currentInsuredPerson,
    isPolicyHolder,
    policyHolderIsAnInsuredPerson = false,
    familyRelationships = [],
    insuranceTypeId = null,
}, ref) {
    // Initialize useForm for the current insured person
    const { data, setData, post, processing, errors, reset } = useForm({
        name: stepData?.name || "",
        taxpayer_number: stepData?.taxpayer_number || "",
        taxpayer_number_is_foreign: stepData?.taxpayer_number_is_foreign || false,
        identity_document_type: stepData?.identity_document_type || "cc",
        citizen_card: stepData?.citizen_card || "",
        citizen_card_expiration: stepData?.citizen_card_expiration || "",
        birth_date: stepData?.birth_date || "",
        place_of_birth: stepData?.place_of_birth || "",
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
        family_relationship_id: stepData?.family_relationship_id || "",
        resides_in_portugal:
            stepData?.resides_in_portugal === undefined || stepData?.resides_in_portugal === null
                ? ""
                : stepData.resides_in_portugal,
        residence_country: stepData?.residence_country || "",
        add_new_insured_person: null,
    });

    const showFamilyRelationship =
        insuranceTypeId === 1 &&
        !isPolicyHolder &&
        !(currentInsuredPerson === 1 && policyHolderIsAnInsuredPerson);

    const hideHealthFields = isPolicyHolder && insuranceTypeId === 1;

    useEffect(() => {
        if (hideHealthFields) {
            setData((prev) => ({
                ...prev,
                weight: "",
                height: "",
                health_issues: "",
            }));
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [hideHealthFields]);

    // Document type options
    const documentTypes = [
        { value: 'cc', label: 'Cartão de Cidadão' },
        { value: 'passport', label: 'Passaporte' },
        { value: 'titulo_residencia', label: 'Título de Residência' },
        { value: 'other', label: 'Outro' },
    ];

    // Get document number label based on type
    const getDocumentNumberLabel = () => {
        const docType = documentTypes.find(dt => dt.value === data.identity_document_type);
        if (docType) {
            switch (docType.value) {
                case 'cc':
                    return 'Número do C.C';
                case 'passport':
                    return 'Número do Passaporte';
                case 'titulo_residencia':
                    return 'Número do Título de Residência';
                case 'other':
                    return 'Número do Documento';
                default:
                    return 'Número do Documento';
            }
        }
        return 'Número do Documento';
    };

    // Get document number placeholder based on type
    const getDocumentNumberPlaceholder = () => {
        switch (data.identity_document_type) {
            case 'cc':
                return 'Ex: 12345678';
            case 'passport':
                return 'Ex: AB123456';
            case 'titulo_residencia':
                return 'Ex: 123456';
            case 'other':
                return 'Ex: Número do documento';
            default:
                return 'Ex: Número do documento';
        }
    };

    // Check if document type is CC (requires expiration date)
    const isCC = data.identity_document_type === 'cc';

    // Track previous document type to detect changes
    const prevDocumentTypeRef = useRef(data.identity_document_type || "cc");

    // Handle document type change - just update the type
    const handleDocumentTypeChange = (e) => {
        const newType = e.target.value;
        setData("identity_document_type", newType);
    };

    // Clear fields when document type changes
    useEffect(() => {
        const currentType = data.identity_document_type || "cc";
        if (prevDocumentTypeRef.current !== currentType) {
            // Clear document number when changing type
            setData("citizen_card", "");
            // Clear expiration if switching away from CC
            if (currentType !== 'cc') {
                setData("citizen_card_expiration", "");
            }
            prevDocumentTypeRef.current = currentType;
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data.identity_document_type]);

    // Map stored boolean/null to the string options used by the UI
    const addNewInsuredPersonDisplayValue = () => {
        if (data.add_new_insured_person === true) return "Sim";
        if (data.add_new_insured_person === false) return "Não";
        return "";
    };

    const residenceDisplayValue = () => {
        if (data.resides_in_portugal === true) return "Sim";
        if (data.resides_in_portugal === false) return "Não";
        return "";
    };

    const handleResidenceChoice = (choice) => {
        if (choice === "Sim") {
            setData((prev) => ({
                ...prev,
                resides_in_portugal: true,
                residence_country: "",
            }));
        } else if (choice === "Não") {
            setData("resides_in_portugal", false);
        } else {
            setData((prev) => ({
                ...prev,
                resides_in_portugal: "",
                residence_country: "",
            }));
        }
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

    const handleFillTestData = () => {
        fillFormWithTestData(setData, 'person', {
            genders: genders,
            allowMoreInsuredPersons: allowMoreInsuredPersons
        }, data);
    };

    // Expose fillTestData method to parent via ref
    useImperativeHandle(ref, () => ({
        fillTestData: handleFillTestData
    }));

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

                <NifInput
                    id="taxpayer_number"
                    name="taxpayer_number"
                    title="NIF"
                    value={data.taxpayer_number}
                    className="mt-1 block w-full"
                    onChange={(e) => setData("taxpayer_number", e.target.value)}
                    isForeign={data.taxpayer_number_is_foreign}
                    onForeignChange={(v) => setData("taxpayer_number_is_foreign", v)}
                    errorMessage={errors.taxpayer_number && "Insira o NIF"}
                />

                <SelectInput
                    id="identity_document_type"
                    name="identity_document_type"
                    title="Tipo de Documento de Identificação"
                    value={data.identity_document_type || "cc"}
                    onChange={handleDocumentTypeChange}
                    errorMessage={errors.identity_document_type}
                >
                    {documentTypes.map((type) => (
                        <option key={type.value} value={type.value}>
                            {type.label}
                        </option>
                    ))}
                </SelectInput>

                <TextInput
                    id="citizen_card"
                    type="text"
                    name="citizen_card"
                    title={getDocumentNumberLabel()}
                    value={data.citizen_card}
                    placeholder={getDocumentNumberPlaceholder()}
                    onChange={(e) => setData("citizen_card", e.target.value)}
                    errorMessage={
                        errors.citizen_card &&
                        `Insira o número do ${documentTypes.find(dt => dt.value === data.identity_document_type)?.label.toLowerCase() || 'documento'}`
                    }
                />

                {isCC && (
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
                )}

                <DateInput
                    title="Data de Nascimento"
                    name="birth_date"
                    value={data.birth_date}
                    onChange={(e) => setData("birth_date", e.target.value)}
                    errorMessage={
                        errors.birth_date && "Insira a data de nascimento"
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
                    id="place_of_birth"
                    type="text"
                    name="place_of_birth"
                    value={data.place_of_birth}
                    title="Naturalidade"
                    placeholder="Ex: Lisboa"
                    onChange={(e) => setData("place_of_birth", e.target.value)}
                    errorMessage={
                        errors.place_of_birth && "Insira a naturalidade"
                    }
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

                <SingleSelectionInput
                    options={["Sim", "Não"]}
                    title="Reside em Portugal?"
                    value={residenceDisplayValue()}
                    onChange={handleResidenceChoice}
                    errorMessage={
                        errors.resides_in_portugal && "Indique se reside em Portugal"
                    }
                />

                {data.resides_in_portugal === false && (
                    <SelectInput
                        id="residence_country"
                        name="residence_country"
                        title="País de residência"
                        value={data.residence_country || ""}
                        onChange={(e) =>
                            setData("residence_country", e.target.value)
                        }
                        errorMessage={
                            errors.residence_country && "Indique o país de residência"
                        }
                    >
                        <option value="">Selecione o país</option>
                        {COUNTRIES.map((country) => (
                            <option key={country} value={country}>
                                {country}
                            </option>
                        ))}
                    </SelectInput>
                )}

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
                {!hideHealthFields && (
                    <>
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
                    </>
                )}

                {showFamilyRelationship && (
                    <SelectInput
                        id="family_relationship_id"
                        name="family_relationship_id"
                        title="Grau de parentesco com o tomador"
                        value={data.family_relationship_id || ""}
                        onChange={(e) =>
                            setData(
                                "family_relationship_id",
                                e.target.value
                                    ? Number(e.target.value)
                                    : ""
                            )
                        }
                        errorMessage={errors.family_relationship_id}
                    >
                        <option value="">Selecione uma opção</option>
                        {familyRelationships.map((rel) => (
                            <option key={rel.id} value={rel.id}>
                                {rel.name}
                            </option>
                        ))}
                    </SelectInput>
                )}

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
});

export default Person;
