import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import { FaCamera } from "react-icons/fa";
import { useForm } from "@inertiajs/react";
import TextInput from "@/Components/TextInput";
import DateInput from "@/Components/DateInput";
import PhoneNumberInput from "@/Components/PhoneNumberInput";
import NumberInput from "@/Components/NumberInput";
import DocumentsUploaderInput from "@/Components/DocumentsUploaderInput";
import PrimaryButton from "@/Components/PrimaryButton";
import PersonSelectorInput from "@/Components/PersonSelectorInput";

const ChooseRoleContainer = ({ roles, data, handleRoleChoice }) => {
    return (
        <div className="bg-white rounded-2xl p-10 flex flex-col gap-y-5">
            <div className="flex justify-center">
                <div className="flex flex-col gap-y-2 items-center justify-center rounded-full bg-lf-orange w-32 h-32 p-2">
                    <FaCamera size={24} className="text-white"></FaCamera>
                    <span className="text-center uppercase font-bold text-xs text-white">
                        Faz upload de uma foto
                    </span>
                </div>
            </div>

            <span className="text-lf-blue font-bold uppercase text-sm">
                Cargo a desempenhar
            </span>

            <div>
                {roles.map((item, i) => (
                    <div key={i}>
                        <div className="inline-flex items-center gap-2">
                            <input
                                className="rounded-sm border-none  bg-lf-light-gray size-6"
                                type="checkbox"
                                checked={data.role == item.name}
                                value={item.name}
                                onChange={handleRoleChoice}
                            />
                            <span className="text-sm text-black">
                                {item.display_name}
                            </span>
                        </div>
                    </div>
                ))}
            </div>
        </div>
    );
};

const ChooseCommissionType = ({
    commissionTypes,
    data,
    handleCommissionTypeChange,
}) => {
    return (
        <div className="bg-white rounded-2xl p-10 flex flex-col gap-y-5">
            <div className="flex flex-col">
                <span className="text-lf-blue font-bold uppercase text-sm">
                    Tipo de comissão
                </span>
                <span className="text-xs font-thin">
                    Apenas disponível para consultores
                </span>
            </div>

            <div>
                {commissionTypes.map((item, i) => (
                    <div key={i}>
                        <div className="inline-flex items-center gap-2">
                            <input
                                className="rounded-sm border-none  bg-lf-light-gray size-6"
                                type="checkbox"
                                checked={data.commission_type == item.id}
                                value={item.id}
                                onChange={handleCommissionTypeChange}
                                disabled={data.role != "Consultant"}
                            />
                            <span className="text-sm text-black">
                                {item.name}
                            </span>
                        </div>
                    </div>
                ))}
            </div>
        </div>
    );
};

export default function Create({
    auth,
    roles,
    commissionTypes,
    possibleSupervisors,
    possibleResponsiblePersons,
}) {
    const { data, setData, post, processing, errors, reset } = useForm({
        role: "",
        commission_type: "",
        name: "",
        birth_date: "",
        email: "",
        phone_number: "",
        iban: "",
        taxpayer_number: "",
        supervisor: "",
        responsible_person: "",
        documents: [],
    });

    const submit = (e) => {
        e.preventDefault();
        post(route("staff.store"));
    };

    const handleRoleChoice = (e) => {
        const newData = e.target.value != data.role ? e.target.value : "";

        if (newData != "Consultant") {
            setData((prevData) => ({
                ...prevData,
                role: newData,
                commission_type: "",
            }));
        } else setData("role", newData);
    };

    const handleCommissionTypeChange = (e) => {
        const newData =
            e.target.value != data.commission_type ? e.target.value : "";
        setData("commission_type", newData);
    };

    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Staff"
            title="Criar user"
        >
            <form onSubmit={submit}>
                <div className="py-10">
                    <div className="flex gap-x-10 w-full">
                        <div className="flex flex-col w-1/3 gap-y-5">
                            <ChooseRoleContainer
                                data={data}
                                roles={roles}
                                handleRoleChoice={handleRoleChoice}
                            />
                            <ChooseCommissionType
                                data={data}
                                commissionTypes={commissionTypes}
                                handleCommissionTypeChange={
                                    handleCommissionTypeChange
                                }
                            />
                        </div>

                        <div className="flex flex-col w-2/3">
                            <div className="bg-white rounded-2xl p-10 flex flex-col gap-y-5">
                                <TextInput
                                    id="name"
                                    title="Nome Completo"
                                    name="name"
                                    value={data.name}
                                    onChange={(e) =>
                                        setData("name", e.target.value)
                                    }
                                    errorMessage={errors.name}
                                />

                                <DateInput
                                    title="Data de Nascimento"
                                    name="birth_date"
                                    value={data.birth_date}
                                    onChange={(e) =>
                                        setData("birth_date", e.target.value)
                                    }
                                />

                                <TextInput
                                    id="email"
                                    name="email"
                                    title="Email"
                                    type="email"
                                    value={data.email}
                                    className="mt-1 block w-full"
                                    autoComplete="email"
                                    onChange={(e) =>
                                        setData("email", e.target.value)
                                    }
                                    errorMessage={errors.email}

                                />

                                <PhoneNumberInput
                                    id="phone_number"
                                    name="phone_number"
                                    title="Contato Telefónico"
                                    onChange={(e) =>
                                        setData("phone_number", e.target.value)
                                    }
                                />

                                <TextInput
                                    id="iban"
                                    name="iban"
                                    title="IBAN"
                                    value={data.iban}
                                    className="mt-1 block w-full uppercase"
                                    onChange={(e) =>
                                        setData("iban", e.target.value)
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
                                />

                                <PersonSelectorInput
                                    title="Supervisor"
                                    onChange={(e) =>
                                        setData("supervisor", e.target.value)
                                    }
                                    people={possibleSupervisors}
                                />

                                <PersonSelectorInput
                                    title="Responsável pela entrada"
                                    onChange={(e) =>
                                        setData(
                                            "responsible_person",
                                            e.target.value
                                        )
                                    }
                                    people={possibleResponsiblePersons}
                                    optional={true}
                                />

                                <DocumentsUploaderInput
                                    title={"Documentos"}
                                    description={
                                        "Faça upload dos documentos que achar necessários"
                                    }
                                    required={false}
                                    onFilesUploaded={(files) =>
                                        setData("documents", files)
                                    }
                                />

                                <div className="mt-5 flex justify-end">
                                    <PrimaryButton disabled={processing}>
                                        Submeter
                                    </PrimaryButton>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
        </GenericResponsibilityLayout>
    );
}
