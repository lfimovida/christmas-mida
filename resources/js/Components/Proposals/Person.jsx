import { useForm, router } from "@inertiajs/react";
import ContactConsentQuestions from "@/Components/ContactConsent/ContactConsentQuestions";
import { scrollToErrorIfFirstIn } from "@/lib/scrollToFirstError";
import { useEffect, useRef, useState, forwardRef, useImperativeHandle } from "react";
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
import { saveDraftFromSession } from "@/Utils/draftStorage";
import TestFillButton from "@/Components/TestFillButton";
import { fillFormWithTestData } from "@/Utils/testDataFiller";
import { COUNTRIES } from "@/data/countries";
import { detectEntityTypeFromNIF } from "@/Utils/entityType";
import CitizenCardFirstStep, { CcReadMark, CitizenCardReviewCheckbox, useCitizenCardFirst } from "@/Components/Proposals/CitizenCardFirstStep";

// The wizard's step for each insured person (proposal.<ordinal>-insured-person).
const INSURED_STEP_ORDINALS = { 1: "first", 2: "second", 3: "third", 4: "fourth" };

// LF-1556 — os campos que a leitura do CC pode preencher neste formulário.
const CC_FIRST_FIELDS = ["name", "taxpayer_number", "citizen_card", "citizen_card_expiration", "birth_date", "citizenship", "gender", "place_of_birth"];

const FIELDS_HIDDEN_FOR_COMPANY = [
    "identity_document_type",
    "citizen_card",
    "citizen_card_expiration",
    "birth_date",
    "place_of_birth",
    "citizenship",
    "gender",
    "marital_status",
    "profession",
    "weight",
    "height",
    "health_issues",
];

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
    policyHolderIsCompany = false,
    ccFirst = null,
    // LF-1694 — a proposta 2.0 grava o tomador pela sua própria rota, com a
    // resposta «o tomador é a pessoa segura?» junta (extraFields).
    postRoute = null,
    extraFields = null,
    // LF-1773 — set by the server on the policyholder's own step, only with
    // INSURANCE_CONTACT_CONSENT_ENABLED.
    asksContactConsent = false,
}, ref) {
    // Initialize useForm for the current insured person
    const { data, setData, post, processing, errors, reset, transform, clearErrors } = useForm({
        entity_type: isPolicyHolder ? (stepData?.entity_type || "") : "singular",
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
        // LF-100561 — the stored answer, so returning to the step shows it;
        // only while the question is shown (a hidden «Sim» would still be sent).
        add_new_insured_person: allowMoreInsuredPersons && typeof stepData?.add_new_insured_person === "boolean"
            ? stepData.add_new_insured_person
            : null,
        // LF-1556 — «verifiquei os dados lidos do CC» (o servidor exige-o depois de uma leitura).
        cc_read_reviewed: false,
        // LF-1773 — the client's answer on WhatsApp messages (policyholder's
        // step only). Nothing pre-selected: null until the consultant answers.
        ...(asksContactConsent
            ? { contact_consent_whatsapp: typeof stepData?.contact_consent_whatsapp === "boolean" ? stepData.contact_consent_whatsapp : null }
            : {}),
    });

    const cc = useCitizenCardFirst({ ccFirst, data, setData, fields: CC_FIRST_FIELDS, startWithForm: !!ccFirst?.stored });

    // Whether the user has manually picked the entity type. Once true, the NIF
    // auto-detection stops overriding the toggle — user choice wins.
    const [entityTypeManuallySet, setEntityTypeManuallySet] = useState(
        Boolean(stepData?.entity_type),
    );

    const isCompany = isPolicyHolder && data.entity_type === "company";
    const isHidden = (field) =>
        isCompany && FIELDS_HIDDEN_FOR_COMPANY.includes(field);

    const showFamilyRelationship =
        insuranceTypeId === 1 &&
        !isPolicyHolder &&
        !(currentInsuredPerson === 1 && policyHolderIsAnInsuredPerson) &&
        !policyHolderIsCompany;

    // Saúde, peso e altura aplicam-se às pessoas seguras, não a quem contrata
    // o seguro. Esconder estes campos para qualquer tomador (singular ou
    // empresa) e para qualquer ramo, não só Saúde.
    const hideHealthFields = isPolicyHolder;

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

    // Clear singular-only fields when switching to company so we never persist
    // stale data the user can no longer see/edit.
    useEffect(() => {
        if (!isCompany) return;
        setData((prev) => ({
            ...prev,
            identity_document_type: "cc",
            citizen_card: "",
            citizen_card_expiration: "",
            birth_date: "",
            place_of_birth: "",
            citizenship: "",
            gender: "",
            marital_status: "",
            profession: "",
            weight: "",
            height: "",
            health_issues: "",
        }));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [isCompany]);

    // Auto-detect entity type from NIF prefix while the user has not manually
    // chosen one. Foreign NIFs and ambiguous prefixes (e.g. 8) leave the
    // current value untouched.
    useEffect(() => {
        if (!isPolicyHolder || entityTypeManuallySet) return;
        const detected = detectEntityTypeFromNIF(
            data.taxpayer_number,
            data.taxpayer_number_is_foreign,
        );
        if (detected && detected !== data.entity_type) {
            setData("entity_type", detected);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data.taxpayer_number, data.taxpayer_number_is_foreign, entityTypeManuallySet]);

    const handleEntityTypeChoice = (choice) => {
        const next = choice === "Empresa" ? "company" : "singular";
        setEntityTypeManuallySet(true);
        setData("entity_type", next);
    };

    const entityTypeDisplayValue = () => {
        if (data.entity_type === "company") return "Empresa";
        if (data.entity_type === "singular") return "Pessoa Singular";
        return "";
    };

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
    const formRef = useRef(null);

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
        if (postRoute) return postRoute;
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
        if (extraFields) transform((d) => ({ ...d, ...extraFields }));
        post(getPostRoute(), {
            onSuccess: () => {
                reset();
            },
            // LF-1773 — the WhatsApp question sits at the bottom of a long step:
            // when it is the first error, bring it into view and focus its
            // radio group (errors above it keep today's behaviour).
            onError: (formErrors) => {
                // Only fields rendered BELOW the question may also be in error
                // (some fields above mark no aria-invalid the DOM check could see).
                const below = ["contact_consent_whatsapp", "cc_read_reviewed"];
                if (formErrors.contact_consent_whatsapp && Object.keys(formErrors).every((key) => below.includes(key))) {
                    scrollToErrorIfFirstIn(formRef.current, formRef.current?.querySelector('[data-testid="wizard-contact-consent"]'));
                }
            },
        });
    };

    const handleFillTestData = () => {
        fillFormWithTestData(setData, 'person', {
            genders: genders,
            allowMoreInsuredPersons: allowMoreInsuredPersons,
            entityType: data.entity_type,
        }, data);
    };

    // Expose fillTestData method to parent via ref
    useImperativeHandle(ref, () => ({
        fillTestData: handleFillTestData
    }));

    // Placeholders adaptam-se ao papel da pessoa: tomador, 1ª pessoa segura
    // (só "diferente do tomador") ou pessoa segura subsequente (diferente do
    // tomador e das restantes).
    const insuredUniquenessHint = currentInsuredPerson === 1
        ? "Diferente do tomador"
        : "Diferente do tomador e das restantes pessoas seguras";
    const emailPlaceholder = isPolicyHolder
        ? "Ex: nome@dominio.pt"
        : insuredUniquenessHint;
    const phonePlaceholder = isPolicyHolder
        ? "Ex: 912345678"
        : insuredUniquenessHint;
    const addressPlaceholder = isCompany
        ? "Ex: Rua das Empresas, 1, 1000-001 Lisboa"
        : isPolicyHolder
            ? "Ex: Rua de Exemplo, 100"
            : "Se for igual: Mesma do tomador";
    const zipCodePlaceholder = isPolicyHolder
        ? "Ex: 1000-100"
        : "Se for igual: Mesmo do tomador";

    const ccPersonLabel = isPolicyHolder
        ? "o tomador"
        : `a ${currentInsuredPerson}.ª pessoa segura`;

    return (
        <form ref={formRef} onSubmit={submit}>
            {cc.enabled && !isCompany && (
                <CitizenCardFirstStep cc={cc} ccFirst={ccFirst} personLabel={ccPersonLabel} genders={genders} />
            )}
            <div className={cc.showForm ? "flex flex-col gap-5" : "hidden"}>
                {isPolicyHolder && (
                    <SingleSelectionInput
                        options={["Pessoa Singular", "Empresa"]}
                        title="Tipo de tomador"
                        value={entityTypeDisplayValue()}
                        onChange={handleEntityTypeChoice}
                        errorMessage={errors.entity_type}
                    />
                )}

                <TextInput
                    id="name"
                    type="text"
                    name="name"
                    value={data.name}
                    title="Nome completo"
                    placeholder={isCompany ? "Ex: Empresa Exemplo, Lda." : "Ex: João Silva"}
                    onChange={(e) => setData("name", e.target.value)}
                    errorMessage={errors.name && "Insira o nome completo"}
                />
                {cc.marked("name") && <CcReadMark />}

                <NifInput
                    id="taxpayer_number"
                    name="taxpayer_number"
                    title="NIF"
                    value={data.taxpayer_number}
                    className="mt-1 block w-full"
                    onChange={(e) => setData("taxpayer_number", e.target.value)}
                    isForeign={data.taxpayer_number_is_foreign}
                    onForeignChange={
                        isCompany
                            ? undefined
                            : (v) => setData((prev) => ({
                                  ...prev,
                                  taxpayer_number_is_foreign: v,
                                  taxpayer_number: "",
                              }))
                    }
                    errorMessage={errors.taxpayer_number || ""}
                />
                {cc.marked("taxpayer_number") && <CcReadMark />}

                {!isHidden("identity_document_type") && (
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
                )}

                {!isHidden("citizen_card") && (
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
                )}
                {!isHidden("citizen_card") && cc.marked("citizen_card") && <CcReadMark />}

                {!isHidden("citizen_card_expiration") && isCC && (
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
                {!isHidden("citizen_card_expiration") && cc.marked("citizen_card_expiration") && <CcReadMark />}

                {!isHidden("birth_date") && (
                    <DateInput
                        title="Data de Nascimento"
                        name="birth_date"
                        value={data.birth_date}
                        onChange={(e) => setData("birth_date", e.target.value)}
                        errorMessage={
                            errors.birth_date && "Insira a data de nascimento"
                        }
                    />
                )}
                {!isHidden("birth_date") && cc.marked("birth_date") && <CcReadMark />}

                {!isHidden("citizenship") && (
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
                )}
                {!isHidden("citizenship") && cc.marked("citizenship") && <CcReadMark />}

                {!isHidden("gender") && (
                    <SingleSelectionInput
                        options={genders}
                        title="Género"
                        value={data.gender}
                        onChange={(data) => setData("gender", data)}
                        errorMessage={errors.gender && "Escolha um género"}
                        eloquent
                    />
                )}
                {!isHidden("gender") && cc.marked("gender") && <CcReadMark />}

                <TextInput
                    id="email"
                    type="email"
                    name="email"
                    value={data.email}
                    title="EMAIL"
                    placeholder={emailPlaceholder}
                    onChange={(e) => setData("email", e.target.value)}
                    // An email that was typed but refused gets the server's reason, not «Insira».
                    errorMessage={errors.email && (String(data.email ?? "").trim() ? errors.email : "Insira o seu email")}
                />
                <PhoneNumberInput
                    id="phone_number"
                    name="phone_number"
                    title="Contacto telefónico"
                    value={data.phone_number}
                    placeholder={phonePlaceholder}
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
                    title={isCompany ? "MORADA DA SEDE" : "MORADA COMPLETA"}
                    value={data.address}
                    placeholder={addressPlaceholder}
                    onChange={(e) => setData("address", e.target.value)}
                    errorMessage={errors.address && "Insira a sua morada"}
                />

                {!isHidden("place_of_birth") && (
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
                )}
                {!isHidden("place_of_birth") && cc.marked("place_of_birth") && <CcReadMark />}

                <TextInput
                    id="zip_code"
                    type="text"
                    name="zip_code"
                    title="CÓDIGO POSTAL"
                    value={data.zip_code}
                    placeholder={zipCodePlaceholder}
                    onChange={(e) => setData("zip_code", e.target.value)}
                    errorMessage={
                        errors.zip_code && "Insira o seu código postal"
                    }
                />

                <SingleSelectionInput
                    options={["Sim", "Não"]}
                    title={isCompany ? "Sede em Portugal?" : "Reside em Portugal?"}
                    value={residenceDisplayValue()}
                    onChange={handleResidenceChoice}
                    errorMessage={
                        errors.resides_in_portugal &&
                        (isCompany
                            ? "Indique se a sede é em Portugal"
                            : "Indique se reside em Portugal")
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

                {!isHidden("marital_status") && (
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
                )}

                {!isHidden("profession") && (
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
                )}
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

            {cc.showForm && asksContactConsent && (
                <ContactConsentQuestions data={data} setData={setData} errors={errors} clearErrors={clearErrors} />
            )}

            {cc.showForm && !isCompany && (
                <CitizenCardReviewCheckbox
                    cc={cc}
                    checked={data.cc_read_reviewed}
                    onChange={(v) => setData("cc_read_reviewed", v)}
                    error={errors.cc_read_reviewed}
                />
            )}

            <div className="flex gap-2 mt-5">
                <BackButton previousRoute={previousRoute} />
                <SecondaryButton 
                    type="button" 
                    className={cc.showForm ? "" : "hidden"}
                    onClick={async (e) => {
                        e.preventDefault();
                        try {
                            // LF-100561 — every insured person keeps its own
                            // step: a draft saved on the 3rd/4th was stored as
                            // the 2nd, overwriting it.
                            const stepKey = isPolicyHolder
                                ? 'proposal.policyholder'
                                : `proposal.${INSURED_STEP_ORDINALS[currentInsuredPerson]}-insured-person`;

                            // LF-324 — o servidor junta este passo à sessão e grava-o na conta.
                            await saveDraftFromSession(data, stepKey);
                            handleToast({
                                message: 'Rascunho guardado na sua conta.',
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
                <PrimaryButton disabled={processing} className={cc.showForm ? "ml-2" : "hidden"}>
                    Seguinte
                </PrimaryButton>
            </div>
        </form>
    );
});

export default Person;
