import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link, useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TextInput from "@/Components/TextInput";
import TitleSection from "@/Components/TitleSection";
import TextAreaInput from "@/Components/TextAreaInput";
import DateInput from "@/Components/DateInput";
import PhoneNumberInput from "@/Components/PhoneNumberInput";
import NumberInput from "@/Components/NumberInput";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import { Inertia } from "@inertiajs/inertia";
import BackButton from "@/Components/BackButton";

export default function PersonForm({
    auth,
    genders,
    allowMoreInsuredPersons,
    currentInsuredPerson = 0,
    isPolicyHolder = false,
    policyHolderIsAnInsuredPerson = false,
}) {
    // Initialize useForm for the current insured person
    const { data, setData, post, processing, errors, reset } = useForm({
        name: "",
        taxpayer_number: "",
        citizen_card: "",
        citizen_card_expiration: "",
        birth_date: "",
        citizenship: "",
        gender: "",
        email: "",
        phone_number: "",
        address: "",
        zip_code: "",
        marital_status: "",
        profession: "",
        weight: "",
        height: "",
        health_issues: "",
        add_new_insured_person: null,
    });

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
                reset(); // Reset form data after successful submission
            },
        });
    };

    const getFormTitle = () => {
        if (isPolicyHolder) {
            return `Dados pessoais do tomador`;
        } else {
            return `Dados pessoais da ${currentInsuredPerson}ª pessoa segura`;
        }
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    Propostas
                </h2>
            }
        >
            <Head title="Propostas" />

            <div className="pt-12 px-40">
                <TitleSection
                    title="Emitir Proposta"
                    subtitle="Aqui estás a emitir uma proposta para seguros"
                />

                <section className="mt-10 pt-5 flex flex-col bg-lf-blue rounded-3xl">
                    <span className="ml-10 text-white uppercase font-bold text-xl">
                        {getFormTitle()}
                    </span>
                    <section className="mt-5 p-10 flex-col bg-white rounded-3xl">
                        <form onSubmit={submit}>
                            <div className="flex flex-col gap-5">
                                <TextInput
                                    id="name"
                                    type="text"
                                    name="name"
                                    value={data.name}
                                    title="Nome completo"
                                    onChange={(e) =>
                                        setData("name", e.target.value)
                                    }
                                    errorMessage={
                                        errors.name && "Insira o nome completo"
                                    }
                                />

                                <NumberInput
                                    id="taxpayer_number"
                                    name="taxpayer_number"
                                    title="NIF"
                                    value={data.taxpayer_number}
                                    className="mt-1 block w-full"
                                    onChange={(e) =>
                                        setData(
                                            "taxpayer_number",
                                            e.target.value
                                        )
                                    }
                                    errorMessage={
                                        errors.taxpayer_number && "Insira o NIF"
                                    }
                                />

                                <TextInput
                                    id="citizen_card"
                                    type="text"
                                    name="citizen_card"
                                    title="Número do C.C"
                                    value={data.citizen_card}
                                    onChange={(e) =>
                                        setData("citizen_card", e.target.value)
                                    }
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
                                        setData(
                                            "citizen_card_expiration",
                                            e.target.value
                                        )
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
                                    onChange={(e) =>
                                        setData("birth_date", e.target.value)
                                    }
                                    errorMessage={
                                        errors.citizenship &&
                                        "Insira a data de nascimento"
                                    }
                                />

                                <TextInput
                                    id="citizenship"
                                    type="text"
                                    name="citizenship"
                                    value={data.citizenship}
                                    title="Nacionalidade"
                                    onChange={(e) =>
                                        setData("citizenship", e.target.value)
                                    }
                                    errorMessage={
                                        errors.citizenship &&
                                        "Insira a nacionalidade"
                                    }
                                />

                                <SingleSelectionInput
                                    key={
                                        isPolicyHolder
                                            ? "policyHolder"
                                            : `gender-insured-${currentInsuredPerson}`
                                    }
                                    options={genders}
                                    title="Género"
                                    onChange={(data) => setData("gender", data)}
                                    errorMessage={
                                        errors.gender && "Escolha um género"
                                    }
                                    eloquent
                                />

                                <TextInput
                                    id="email"
                                    type="email"
                                    name="email"
                                    value={data.email}
                                    title="EMAIL"
                                    placeholder="O email tem de ser o sempre diferente do tomador e da 2ª pessoa seguro"
                                    onChange={(e) =>
                                        setData("email", e.target.value)
                                    }
                                    errorMessage={
                                        errors.email && "Insira o seu email"
                                    }
                                />
                                <PhoneNumberInput
                                    id="phone_number"
                                    name="phone_number"
                                    title="Contato Telefónico"
                                    value={data.phone_number}
                                    placeholder="O número de telemóvel tem ser diferente do tomador e da 2ª pessoa segura"
                                    onChange={(e) =>
                                        setData("phone_number", e.target.value)
                                    }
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
                                    onChange={(e) =>
                                        setData("address", e.target.value)
                                    }
                                    errorMessage={
                                        errors.address && "Insira a sua morada"
                                    }
                                />

                                <TextInput
                                    id="zip_code"
                                    type="text"
                                    name="zip_code"
                                    title="CÓDIGO POSTAL"
                                    value={data.zip_code}
                                    placeholder="Se o código postal for o mesmo escreve: Mesmo do tomador"
                                    onChange={(e) =>
                                        setData("zip_code", e.target.value)
                                    }
                                    errorMessage={
                                        errors.zip_code &&
                                        "Insira o seu código postal"
                                    }
                                />

                                <TextInput
                                    id="marital_status"
                                    type="text"
                                    name="marital_status"
                                    value={data.marital_status}
                                    title="ESTADO CIVIL"
                                    onChange={(e) =>
                                        setData(
                                            "marital_status",
                                            e.target.value
                                        )
                                    }
                                    errorMessage={
                                        errors.marital_status &&
                                        "Insira o seu estado civil"
                                    }
                                />

                                <TextInput
                                    id="profession"
                                    type="text"
                                    name="profession"
                                    title="PROFISSÃO"
                                    value={data.profession}
                                    onChange={(e) =>
                                        setData("profession", e.target.value)
                                    }
                                    errorMessage={
                                        errors.profession &&
                                        "Insira a sua profissão"
                                    }
                                />
                                <TextInput
                                    id="weight"
                                    type="text"
                                    name="weight"
                                    title="Peso"
                                    value={data.weight}
                                    onChange={(e) =>
                                        setData("weight", e.target.value)
                                    }
                                    errorMessage={
                                        errors.weight && "Insira o seu peso"
                                    }
                                />

                                <TextInput
                                    id="height"
                                    type="text"
                                    name="height"
                                    title="Altura"
                                    value={data.height}
                                    onChange={(e) =>
                                        setData("height", e.target.value)
                                    }
                                    errorMessage={
                                        errors.height && "Insira a sua altura"
                                    }
                                />

                                <TextAreaInput
                                    id="health_issues"
                                    type="text"
                                    name="health_issues"
                                    title="PROBLEMA DE SAÚDE"
                                    value={data.health_issues}
                                    placeholder="Toda a verdade sobre as patologias devem ser descritas aqui"
                                    onChange={(e) =>
                                        setData("health_issues", e.target.value)
                                    }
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
                                            onChange={
                                                handleNewInsuredPersonChoice
                                            }
                                        />
                                    </div>
                                )}
                            </div>

                            <BackButton />

                            <PrimaryButton
                                disabled={processing}
                                className="mt-5 ml-2"
                            >
                                Seguinte
                            </PrimaryButton>
                        </form>
                    </section>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
