import FundingProposalsLayout from "@/Layouts/FundingProposalsLayout";
import { Link, useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TextInput from "@/Components/TextInput";
import BackButton from "@/Components/BackButton";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import DateInput from "@/Components/DateInput";
import PhoneNumberInput from "@/Components/PhoneNumberInput";
import { handleToast } from "@/Components/toast";
import { saveDraftFromSession, isLocalStorageAvailable } from "@/Utils/draftStorage";
import { fillFormWithTestData } from "@/Utils/testDataFiller";
import CitizenCardFirstStep, { CcReadMark, CitizenCardReviewCheckbox, useCitizenCardFirst } from "@/Components/Proposals/CitizenCardFirstStep";

// LF-1556 — o que a leitura do CC preenche no titular (o resto não está no CC).
const CC_FIRST_FIELDS = ["name", "birth_date"];

export default function FirstHolder({ auth, stepData, previousRoute, ccFirst = null }) {
    const { data, setData, post, processing, errors } = useForm({
        name: stepData?.name || "",
        birth_date: stepData?.birth_date || "",
        email: stepData?.email || "",
        phone_number: stepData?.phone_number || "",
        // LF-100561 — the stored answer, so returning to the step shows it.
        add_next_holder: typeof stepData?.add_next_holder === "boolean" ? stepData.add_next_holder : null,
        cc_read_reviewed: false,
    });

    const cc = useCitizenCardFirst({ ccFirst, data, setData, fields: CC_FIRST_FIELDS, startWithForm: !!ccFirst?.stored });

    const nextHolderDisplayValue = () => {
        if (data.add_next_holder === true) return "Sim";
        if (data.add_next_holder === false) return "Não";
        return "";
    };

    const handleNextHolderChoice = (data) => {
        if (data == "Sim") {
            setData("add_next_holder", true);
        } else if (data == "Não") {
            setData("add_next_holder", false);
        } else {
            setData("add_next_holder", null);
        }
    };

    const submit = (e) => {
        e.preventDefault();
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
                <CitizenCardFirstStep cc={cc} ccFirst={ccFirst} personLabel="o 1.º titular" />
                <div className={cc.showForm ? "flex flex-col gap-5" : "hidden"}>
                    <TextInput
                        id="name"
                        type="text"
                        name="name"
                        value={data.name}
                        title="NOME DO CLIENTE"
                        onChange={(e) => setData("name", e.target.value)}
                        errorMessage={errors.name && "Insira o nome do cliente"}
                    />
                    {cc.marked("name") && <CcReadMark />}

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
                    {cc.marked("birth_date") && <CcReadMark />}

                    <TextInput
                        id="email"
                        type="text"
                        name="email"
                        value={data.email}
                        title="E-mail"
                        onChange={(e) => setData("email", e.target.value)}
                        errorMessage={errors.email}
                    />
                    <small className="block text-xs text-neutral-600 mt-1 mb-2">
                        Email do cliente: confirme antes de submeter (RGPD será enviado para aqui).
                    </small>

                    <PhoneNumberInput
                        id="phone_number"
                        name="phone_number"
                        title="Contacto telefónico"
                        value={data.phone_number}
                        onChange={(e) => setData("phone_number", e.target.value)}
                        errorMessage={
                            errors.phone_number &&
                            "Insira um número de telemóvel válido"
                        }
                    />

                    <div className="mt-2">
                        <SingleSelectionInput
                            options={["Sim", "Não"]}
                            title="Tem segundo titular?"
                            value={nextHolderDisplayValue()}
                            onChange={handleNextHolderChoice}
                            errorMessage={
                                errors.add_next_holder &&
                                "Escolha uma das opções"
                            }
                        />
                    </div>
                </div>

                {cc.showForm && (
                    <CitizenCardReviewCheckbox
                        cc={cc}
                        checked={data.cc_read_reviewed}
                        onChange={(v) => setData("cc_read_reviewed", v)}
                        error={errors.cc_read_reviewed}
                    />
                )}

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
                        className={cc.showForm ? "" : "hidden"}
                        disabled={processing}
                    >
                        Guardar Rascunho
                    </SecondaryButton>
                    {/* The drafts list is only linked from the sector chooser, which
                        credit-only users never see — give them a way to reach it. */}
                    <Link href={route('proposal.drafts')} className="ml-2">
                        <SecondaryButton type="button">
                            Ver Rascunhos
                        </SecondaryButton>
                    </Link>
                    <PrimaryButton disabled={processing} className={cc.showForm ? "ml-2" : "hidden"}>
                        Seguinte
                    </PrimaryButton>
                </div>
            </form>
        </FundingProposalsLayout>
    );
}
