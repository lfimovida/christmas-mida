import FundingProposalsLayout from "@/Layouts/FundingProposalsLayout";
import { useForm } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import TextInput from "@/Components/TextInput";
import BackButton from "@/Components/BackButton";
import DateInput from "@/Components/DateInput";
import PhoneNumberInput from "@/Components/PhoneNumberInput";

export default function SecondHolder({ auth, stepData, previousRoute }) {
    const { data, setData, post, processing, errors } = useForm({
        name: stepData?. name || "",
        birth_date: stepData?. birth_date || "",
        email: stepData?. email || "",
        phone_number: stepData?. phone_number || "",
    });

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.second-holder-post"));
    };

    return (
        <FundingProposalsLayout auth={auth} formTitle="2º Titular">
            <form onSubmit={submit}>
                <div className="flex flex-col gap-5 ">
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
                </div>

                <BackButton previousRoute={previousRoute} />

                <PrimaryButton disabled={processing} className="mt-5 ml-2">
                    Seguinte
                </PrimaryButton>
            </form>
        </FundingProposalsLayout>
    );
}
