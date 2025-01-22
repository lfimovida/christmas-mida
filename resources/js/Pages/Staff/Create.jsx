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
import CheckboxInput from "@/Components/CheckboxInput";
import SingleSelectionInput from "@/Components/SingleSelectionInput";

const ChooseRoleContainer = ({ roles, handleRoleChoice, errors }) => {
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

            <SingleSelectionInput
                title="Cargo a desempenhar"
                options={roles}
                onChange={(data) => handleRoleChoice(data)}
                eloquent
                errorMessage={errors.role && "Escolha um dos cargos"}
            />
        </div>
    );
};

const ChooseCommissionType = ({
    commissionTypes,
    handleCommissionTypeChange,
    selectedRoleIsConsultant,
    errors,
}) => {
    console.log(selectedRoleIsConsultant());
    return (
        <div className={`bg-white rounded-2xl p-10 flex flex-col gap-y-5 ${!selectedRoleIsConsultant() && 'opacity-50'}`}>
            <div className="flex flex-col">
                <span className="text-lf-blue font-bold uppercase text-sm">
                    Tipo de comissão
                </span>
                <span className="text-xs font-thin">
                    Apenas disponível para consultores
                </span>
            </div>

            <SingleSelectionInput
                title="Tipo de comissão"
                options={commissionTypes}
                onChange={(data) => handleCommissionTypeChange(data)}
                errorMessage={errors.commission_type && "Escolha um dos tipos de comissões"}
                eloquent
            />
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

    const handleRoleChoice = (newRole) => {
        const newData = newRole != data.role ? newRole : "";

        if (newData != undefined && newData != "") {
            const role = roles.find((item) => item.id == newRole);
            if (role.name !== "Consultant") {
                setData((prevData) => ({
                    ...prevData,
                    role: newData,
                    commission_type: "",
                }));
                return;
            }
        }
        setData("role", newData);
    };

    const handleCommissionTypeChange = (comissionType) => {
        const newData =
        comissionType != data.commission_type ? comissionType : "";
        setData("commission_type", newData);
    };

    const selectedRoleIsConsultant = () => {
        if (data.role === undefined || data.role === '')
            return false;

        const role = roles.find((item) => item.id == data.role);
        return role.name == "Consultant";
    }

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
                                errors={errors}
                            />
                            <ChooseCommissionType
                                data={data}
                                commissionTypes={commissionTypes}
                                handleCommissionTypeChange={
                                    handleCommissionTypeChange
                                }
                                selectedRoleIsConsultant={selectedRoleIsConsultant}
                                errors={errors}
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
