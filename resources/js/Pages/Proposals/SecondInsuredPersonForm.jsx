import InputError from "@/Components/InputError";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link, useForm } from "@inertiajs/react";
import { IoMdArrowDropdown } from "react-icons/io";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TextInput from "@/Components/TextInput";

export default function SecondInsuredPersonForm({
    auth,
    genders,
    canAddMoreSecuredPersons = false,
}) {
    const { data, setData, post, processing, errors } = useForm({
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

    const handleGenderChoice = (e) => {
        const newData = e.target.value != data.gender ? e.target.value : "";
        setData("gender", newData);
    };

    const handleNewInsuredPersonChoice = (e) => {
        if (e.target.value == "SIM") {
            setData(
                "add_new_insured_person",
                data.add_new_insured_person == true ? null : true
            );
        } else if (e.target.value == "NÃO") {
            setData(
                "add_new_insured_person",
                data.add_new_insured_person == false ? null : false
            );
        }
    };

    const submit = (e) => {
        e.preventDefault();
        if (!canAddMoreSecuredPersons) setData("add_new_insured_person", false);
        post(route("proposals.second-insured-person-post"));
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
                <section className="flex justify-center">
                    <div className="w-full flex justify-between items-center">
                        <div className="flex flex-col">
                            <span className="uppercase font-black text-5xl text-lf-blue">
                                Emitir Proposta
                            </span>
                            <span>
                                Aqui estás a emitir uma proposta para seguros
                            </span>
                        </div>
                        <div className="inline-flex items-center bg-white rounded-lg px-4">
                            <span className="uppercase  text-black text-base">
                                Contactar suporte
                            </span>
                            <IoMdArrowDropdown color="#00A4DF"></IoMdArrowDropdown>
                        </div>
                    </div>
                </section>

                <section className="mt-10 pt-5 flex flex-col bg-lf-blue rounded-3xl">
                    <span className="ml-10 text-white uppercase font-bold text-xl">
                        Dados pessoais da 2ª pessoa segura
                    </span>
                    <section className="mt-5 p-10 flex-col bg-white rounded-3xl">
                        <form onSubmit={submit}>
                            <div className="flex flex-col gap-10">
                                <TextInput
                                    id="name"
                                    type="text"
                                    name="name"
                                    className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                                    placeholder="Nome completo da 1ª pessoa segura *"
                                    isFocused={true}
                                    onChange={(e) =>
                                        setData("name", e.target.value)
                                    }
                                    errorMessage={
                                        errors.name &&
                                        "Insira o nome do segurado"
                                    }
                                />
                                <TextInput
                                    id="taxpayer_number"
                                    type="text"
                                    name="taxpayer_number"
                                    className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                                    placeholder="NIF *"
                                    isFocused={true}
                                    onChange={(e) =>
                                        setData(
                                            "taxpayer_number",
                                            e.target.value
                                        )
                                    }
                                    errorMessage={errors.nif && "Insira o NIF"}
                                />

                                <TextInput
                                    id="citizen_card"
                                    type="text"
                                    name="citizen_card"
                                    className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                                    placeholder="Número do C.C *"
                                    isFocused={true}
                                    onChange={(e) =>
                                        setData("citizen_card", e.target.value)
                                    }
                                    errorMessage={
                                        errors.citizen_card &&
                                        "Insira o número do cartão de cidadão"
                                    }
                                />

                                <TextInput
                                    id="citizen_card_expiration"
                                    type="text"
                                    name="citizen_card_expiration"
                                    className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                                    placeholder="Validade do C.C *"
                                    isFocused={true}
                                    onChange={(e) =>
                                        setData(
                                            "citizen_card_expiration",
                                            e.target.value
                                        )
                                    }
                                    errorMessage={
                                        errors.cc_expiration_date &&
                                        "Insira a validade do cartão de cidadão"
                                    }
                                />

                                <TextInput
                                    id="birth_date"
                                    type="text"
                                    name="birth_date"
                                    className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                                    placeholder="Data de nascimento *"
                                    isFocused={true}
                                    onChange={(e) =>
                                        setData("birth_date", e.target.value)
                                    }
                                    errorMessage={
                                        errors.birth_date &&
                                        "Insira a validade do cartão de cidadão"
                                    }
                                />

                                <TextInput
                                    id="citizenship"
                                    type="text"
                                    name="citizenship"
                                    className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                                    placeholder="Nacionalidade *"
                                    isFocused={true}
                                    onChange={(e) =>
                                        setData("citizenship", e.target.value)
                                    }
                                    errorMessage={
                                        errors.citizenship &&
                                        "Insira a nacionalidade"
                                    }
                                />

                                <div className="flex flex-col">
                                    <div className="inline-flex">
                                        <span className="text-lf-blue uppercase font-bold">
                                            Género
                                        </span>
                                        <span className="text-lf-orange uppercase font-bold">
                                            *
                                        </span>
                                    </div>

                                    <div className="flex flex-col gap-2">
                                        <div className="mt-2">
                                            {genders.map((item, i) => (
                                                <div key={i}>
                                                    <div className="inline-flex items-center gap-2">
                                                        <input
                                                            className="rounded-sm border-none  bg-lf-light-gray size-6 opacity-60"
                                                            type="checkbox"
                                                            checked={
                                                                data.gender ==
                                                                item.name
                                                            }
                                                            value={item.name}
                                                            onChange={
                                                                handleGenderChoice
                                                            }
                                                        />
                                                        <span className="text-normal text-black">
                                                            {item.name}
                                                        </span>
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                </div>

                                <TextInput
                                    id="email"
                                    type="email"
                                    name="email"
                                    className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                                    placeholder="EMAIL - O EMAIL TEM DE SER SEMPRE DIFERENTE DO TOMADOR E DA 2ª PESSOA SEGURA *"
                                    isFocused={true}
                                    onChange={(e) =>
                                        setData("email", e.target.value)
                                    }
                                    errorMessage={
                                        errors.email && "Insira o seu email"
                                    }
                                />

                                <TextInput
                                    id="phone_number"
                                    type="text"
                                    name="phone_number"
                                    className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                                    placeholder="NÚMERO DE TELEMÓVEL - O Nº DE TELEMÓVEL TEM DE SER SEMPRE DIFERENTE DO TOMADOR E DA 2ª PESSOA SEGURA *"
                                    isFocused={true}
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
                                    className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                                    placeholder="MORADA COMPLETA - SE A MORADA FOR A MESMA ESCREVA: MESMA DO TOMADOR *"
                                    isFocused={true}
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
                                    className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                                    placeholder="CÓDIGO POSTAL - SE O CÓDIGO POSTAL FOR O MESMO ESCREVA: MESMA DO TOMADOR *"
                                    isFocused={true}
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
                                    className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                                    placeholder="ESTADO CIVIL *"
                                    isFocused={true}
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
                                    className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                                    placeholder="PROFISSÃO *"
                                    isFocused={true}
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
                                    className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                                    placeholder="Peso *"
                                    isFocused={true}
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
                                    className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                                    placeholder="Altura *"
                                    isFocused={true}
                                    onChange={(e) =>
                                        setData("height", e.target.value)
                                    }
                                    errorMessage={
                                        errors.height && "Insira a sua altura"
                                    }
                                />

                                <TextInput
                                    id="health_issues"
                                    type="text"
                                    name="health_issues"
                                    className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                                    placeholder="PROBLEMA DE SAÚDE - TODA A VERDADE SOBRE AS PATOLOGIAS DO CLIENTE DEVEM SER DESCRITAS AQUI. OMISSÃO É UMA ... *"
                                    isFocused={true}
                                    onChange={(e) =>
                                        setData("health_issues", e.target.value)
                                    }
                                    errorMessage={
                                        errors.health_issues &&
                                        "Insira os seus problemas de saúde"
                                    }
                                />

                                {canAddMoreSecuredPersons && (
                                    <div className="mt-2">
                                        <div className="flex flex-col">
                                            <div className="inline-flex">
                                                <span className="text-lf-blue uppercase font-bold">
                                                    ADICIONAR 3ª PESSOA SEGURA
                                                </span>
                                                <span className="text-lf-orange uppercase font-bold">
                                                    *
                                                </span>
                                            </div>
                                            <InputError
                                                className="mt-1"
                                                message={
                                                    errors.add_new_insured_person &&
                                                    "Escolha uma das opções"
                                                }
                                            />
                                            <div className="inline-flex items-center gap-2">
                                                <input
                                                    className="rounded-sm border-none  bg-lf-light-gray size-5 opacity-60"
                                                    type="checkbox"
                                                    checked={
                                                        data.add_new_insured_person ==
                                                        true
                                                    }
                                                    value="SIM"
                                                    onChange={
                                                        handleNewInsuredPersonChoice
                                                    }
                                                />
                                                <span className="text-normal text-black">
                                                    SIM
                                                </span>
                                            </div>
                                            <div className="inline-flex items-center gap-2">
                                                <input
                                                    className="rounded-sm border-none  bg-lf-light-gray size-5 opacity-60"
                                                    type="checkbox"
                                                    checked={
                                                        data.add_new_insured_person ==
                                                        false
                                                    }
                                                    value="NÃO"
                                                    onChange={
                                                        handleNewInsuredPersonChoice
                                                    }
                                                />
                                                <span className="text-normal text-black">
                                                    NÃO
                                                </span>
                                            </div>
                                        </div>
                                    </div>
                                )}
                            </div>

                            <Link
                                href={route("proposals.first-insured-person")}
                            >
                                <SecondaryButton>Anterior</SecondaryButton>
                            </Link>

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
