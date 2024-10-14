import FundingProposalsLayout from "@/Layouts/FundingProposalsLayout";
import { Link, useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import TextInput from "@/Components/TextInput";
import InputError from "@/Components/InputError";
import { IoMdDownload } from "react-icons/io";

export default function FistHolder({ auth }) {
    const { data, setData, post, processing, errors } = useForm({
        rgpd: "",
        consent: "",
        name: "",
        birth_date: "",
        email: "",
        phone_number: "",
        capital: "",
        add_next_holder: null,
    });

    const handleNextHolderChoice = (e) => {
        if (e.target.value == "SIM") {
            setData(
                "add_next_holder",
                data.add_next_holder == true ? null : true
            );
        } else if (e.target.value == "NÃO") {
            setData(
                "add_next_holder",
                data.add_next_holder == false ? null : false
            );
        }
    };

    const handleFileChange = (event, name) => {
        const file = event.target.files[0];
        if (file) {
            setData(name, file);
        }
    };

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.first-holder-post"));
    };

    return (
        <FundingProposalsLayout auth={auth} formTitle="1º Titular">
            <span className="text-normal text-black">
                SE NÃO TIVER AS DECLARAÇÕES NA SUA POSSE, SOLICITE-AS AO
                GERAL@LFIMOVIDA.PT
            </span>
            <form onSubmit={submit}>
                <div className="flex flex-col gap-5 mt-5">
                    <div className="flex flex-col">
                        <input
                            type="file"
                            id="rgpd"
                            onChange={(e) => handleFileChange(e, "rgpd")}
                            className="hidden w-full"
                        />

                        <label
                            htmlFor="rgpd"
                            className="inline-flex items-center mt-1 w-full bg-lf-light-gray focus:ring-0 rounded-3xl shadow-sm p-3 text-xs text-lf-blue uppercase"
                        >
                            <IoMdDownload />
                            {!data.consent ? (
                            <span>RGPD DO 1º TITULAR *</span>

                            ) : (
                                <span>
                                    {`RGPD carregado: ` + data.consent.name}
                                </span>
                            )}
                        </label>
                    </div>

                    <div className="flex flex-col">
                        <input
                            type="file"
                            id="consent"
                            onChange={(e) => handleFileChange(e, "consent")}
                            name="consent"
                            className="hidden w-full"
                        />

                        <label
                            htmlFor="consent"
                            className="inline-flex items-center mt-1 w-full bg-lf-light-gray focus:ring-0 rounded-3xl shadow-sm p-3 text-xs text-lf-blue uppercase"
                        >
                            <IoMdDownload />

                            {!data.consent ? (
                                <span>
                                    DECLARAÇÃO DE CONSENTIMENTO LF 1º TITULAR *
                                </span>
                            ) : (
                                <span>
                                    {`Declaração carregada: ` + data.consent.name}
                                </span>
                            )}
                        </label>
                    </div>

                    <TextInput
                        id="name"
                        type="text"
                        name="name"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="NOME DO CLIENTE *"
                        onChange={(e) => setData("name", e.target.value)}
                        errorMessage={errors.name && "Insira o nome do cliente"}
                    />

                    <TextInput
                        id="birth_date"
                        type="text"
                        name="birth_date"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="DATA DE NASCIMENTO *"
                        onChange={(e) => setData("birth_date", e.target.value)}
                        errorMessage={
                            errors.birth_date && "Insira a data de nascimento"
                        }
                    />

                    <TextInput
                        id="email"
                        type="text"
                        name="email"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="E-MAIL *"
                        onChange={(e) => setData("email", e.target.value)}
                        errorMessage={data.email && "Insira o e-mail"}
                    />

                    <TextInput
                        id="phone_number"
                        type="text"
                        name="phone_number"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="Nº DE TELEMÓVEL (TEM DE SER SEMPRE DIFERENTE DA 1ª OU DA 2ª PESSOA SEGURA) *"
                        onChange={(e) =>
                            setData("phone_number", e.target.value)
                        }
                        errorMessage={
                            data.phone_number && "Insira o número de telemóvel"
                        }
                    />

                    <TextInput
                        id="capital"
                        type="text"
                        name="capital"
                        className="mt-1 block w-full bg-lf-light-gray text-black placeholder-lf-blue uppercase"
                        placeholder="CAPITAL REQUISITADO *"
                        onChange={(e) => setData("capital", e.target.value)}
                        errorMessage={
                            data.capital && "Insira o capital requisitado"
                        }
                    />

                    <div className="mt-2">
                        <div className="flex flex-col">
                            <div className="inline-flex">
                                <span className="text-lf-blue uppercase font-bold">
                                TEM SEGUNDO TITULAR?
                                </span>
                                <span className="text-lf-orange uppercase font-bold">
                                    *
                                </span>
                            </div>
                            <InputError
                                className="mt-1"
                                message={
                                    errors.add_next_holder &&
                                    "Escolha uma das opções"
                                }
                            />
                            <div className="inline-flex items-center gap-2">
                                <input
                                    className="rounded-sm border-none  bg-lf-light-gray size-5 opacity-60"
                                    type="checkbox"
                                    checked={data.add_next_holder == true}
                                    value="SIM"
                                    onChange={handleNextHolderChoice}
                                />
                                <span className="text-normal text-black">
                                    SIM
                                </span>
                            </div>
                            <div className="inline-flex items-center gap-2">
                                <input
                                    className="rounded-sm border-none  bg-lf-light-gray size-5 opacity-60"
                                    type="checkbox"
                                    checked={data.add_next_holder == false}
                                    value="NÃO"
                                    onChange={handleNextHolderChoice}
                                />
                                <span className="text-normal text-black">
                                    NÃO
                                </span>
                            </div>
                        </div>
                    </div>
                </div>

                <Link href={route("proposal.funding-information")}>
                    <SecondaryButton>Anterior</SecondaryButton>
                </Link>

                <PrimaryButton disabled={processing} className="mt-5 ml-2">
                    Seguinte
                </PrimaryButton>
            </form>
        </FundingProposalsLayout>
    );
}
