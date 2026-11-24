import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import { FaCamera } from "react-icons/fa";
import { useForm } from "@inertiajs/react";
import { isVisualDesignerRole } from "@/lib/visualDesignerRole";
import TextInput from "@/Components/TextInput";
import DateInput from "@/Components/DateInput";
import PhoneNumberInput from "@/Components/PhoneNumberInput";
import NumberInput from "@/Components/NumberInput";
import DocumentsUploaderInput from "@/Components/DocumentsUploaderInput";
import PrimaryButton from "@/Components/PrimaryButton";
import PersonSelectorInput from "@/Components/PersonSelectorInput";
import CheckboxInput from "@/Components/CheckboxInput";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import PhotoUpload from "@/Components/PhotoUpload";
import { format } from 'date-fns';
import { scrollToFirstError } from "@/lib/scrollToFirstError";


const ChooseRoleContainer = ({ data, roles, handleRoleChoice, errors, onPhotoChange }) => {
    return (
        <div className="bg-white rounded-2xl p-5 md:p-10 flex flex-col gap-y-5">
            <PhotoUpload
                onPhotoChange={onPhotoChange}
                title="Foto do Utilizador"
                className="mb-5"
            />

            <SingleSelectionInput
                title="Cargo a desempenhar"
                options={roles}
                data={data.role}
                onChange={(data) => handleRoleChoice(data)}
                value={data.role}
                eloquent
                listClassName="sm:grid sm:grid-cols-2 sm:gap-x-6 md:block"
                errorMessage={errors.role && "Escolha um dos cargos"}
            />
        </div>
    );
};

const ChooseCommissionType = ({
    data,
    commissionTypes,
    handleCommissionTypeChange,
    selectedRoleIsConsultant,
    errors,
}) => {
    return (
        <div className={`bg-white rounded-2xl p-10 flex flex-col gap-y-5 ${!selectedRoleIsConsultant() && 'opacity-50'}`}>
            <div className="flex flex-col">
                <span className="text-primary font-bold uppercase text-sm">
                    Tipo de comissão
                </span>
                <span className="text-xs font-thin">
                    Apenas disponível para consultores
                </span>
            </div>

            <SingleSelectionInput
                title="Tipo de comissão"
                options={commissionTypes}
                value={data.commission_type}
                onChange={(data) => handleCommissionTypeChange(data)}
                errorMessage={errors.commission_type && "Escolha um dos tipos de comissões"}
                eloquent
                disabled={!selectedRoleIsConsultant()}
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
    possibleCreditManagers = [],
}) {
    const { data, setData, post, processing, errors, reset } = useForm({
        role: "",
        name: "",
        birth_date: "",
        email: "",
        phone_number: "",
        iban: "",
        taxpayer_number: "",
        agent_code: "",
        supervisor: "",
        responsible_person: "",
        documents: [],
        register_date: format(new Date(), 'yyyy-MM-dd'),
        is_interno: false,
        can_access_insurance: true,
        default_credit_manager: "",
        morada: "",
        photo: null
    });

    const submit = (e) => {
        e.preventDefault();
        const form = e.currentTarget;
        post(route("staff.store"), {
            forceFormData: true,
            // LF-100787 — no telemóvel o erro do cargo fica longe do «Submeter».
            onError: () => scrollToFirstError(form),
        });
    };

    const handlePhotoChange = (file) => {
        setData("photo", file);
    };

    const handleRoleChoice = (newRole) => {
        const newData = newRole != data.role ? newRole : "";
        if (newData != undefined && newData != '') {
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

        if (newData == '') {
            setData((prevData) => ({
                ...prevData,
                role: "",
                commission_type: "",
            }));
            return;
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

    // LF-100429 — a Designer 3D não é paga pela plataforma: sem dados de
    // pagamento nem da estrutura comercial (o servidor também não os grava).
    const isDesigner = isVisualDesignerRole(roles, data.role);

    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Equipa"
            title="Criar utilizador"
        >
            <form onSubmit={submit}>
                <div className="py-10">
                    {/* LF-100818: below 768 px one column (photo + roles, then the fields). */}
                    <div className="flex flex-col md:flex-row gap-y-5 md:gap-x-10 w-full">
                        <div className="flex flex-col w-full md:w-1/3 gap-y-5">
                            <ChooseRoleContainer
                                data={data}
                                roles={roles}
                                handleRoleChoice={handleRoleChoice}
                                errors={errors}
                                onPhotoChange={handlePhotoChange}
                            />
                        </div>

                        <div className="flex flex-col w-full md:w-2/3">
                            <div className="bg-white rounded-2xl p-5 md:p-10 flex flex-col gap-y-5">
                                <TextInput
                                    id="name"
                                    title="Nome Completo"
                                    name="name"
                                    value={data.name}
                                    onChange={(e) =>
                                        setData("name", e.target.value)
                                    }
                                    errorMessage={errors.name && 'Insira o nome' }
                                />

                                {!isDesigner && (
                                    <DateInput
                                        title="Data de Nascimento"
                                        name="birth_date"
                                        value={data.birth_date}
                                        onChange={(e) =>
                                            setData("birth_date", e.target.value)
                                        }
                                        errorMessage={errors.birth_date && "Insira a data de nascimento"}
                                    />
                                )}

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
                                    title="Contacto telefónico"
                                    onChange={(e) =>
                                        setData("phone_number", e.target.value)
                                    }
                                    errorMessage={errors.phone_number && 'Insira o contato telefónico'}
                                    optional={isDesigner}

                                />

                                <TextInput
                                    id="morada"
                                    name="morada"
                                    title="Morada"
                                    value={data.morada}
                                    className="mt-1 block w-full"
                                    onChange={(e) => setData("morada", e.target.value)}
                                    errorMessage={errors.morada}
                                    optional={true}
                                />

                                {!isDesigner && (
                                    <>
                                        <TextInput
                                            id="iban"
                                            name="iban"
                                            title="IBAN"
                                            value={data.iban}
                                            className="mt-1 block w-full uppercase"
                                            onChange={(e) =>
                                                setData("iban", e.target.value)
                                            }
                                            errorMessage={errors.iban && 'Insira o IBAN'}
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
                                            errorMessage={errors.taxpayer_number && 'Insira o NIF'}
                                        />

                                        <TextInput
                                            id="agent_code"
                                            name="agent_code"
                                            title="Código de Agente"
                                            value={data.agent_code}
                                            className="mt-1 block w-full"
                                            onChange={(e) =>
                                                setData("agent_code", e.target.value)
                                            }
                                            errorMessage={errors.agent_code && 'Insira o código de agente'}
                                            optional={true}
                                        />

                                        <PersonSelectorInput
                                            title="Supervisor"
                                            showRole
                                            emptyLabel="Sem Supervisor(a) atribuído(a)"
                                            // Controlado: o bloco desmonta-se com o cargo
                                            // Designer 3D e, ao voltar, tem de mostrar o
                                            // superior que vai ser gravado (LF-100429).
                                            value={data.supervisor ?? ""}
                                            onChange={(e) =>
                                                setData("supervisor", e.target.value)
                                            }
                                            people={possibleSupervisors}
                                            optional={true}
                                        />
                                    </>
                                )}

                                <PersonSelectorInput
                                    title="Responsável pela entrada"
                                    showRole
                                    emptyLabel="Sem Responsável pela Entrada atribuído(a)"
                                    onChange={(e) =>
                                        setData(
                                            "responsible_person",
                                            e.target.value
                                        )
                                    }
                                    people={possibleResponsiblePersons}
                                    optional={true}
                                />

                                <DateInput
                                    title="Data de Entrada"
                                    name="birth_date"
                                    value={data.register_date}
                                    onChange={(e) =>
                                        setData("register_date", e.target.value)
                                    }
                                />

                                {!isDesigner && (
                                    <>
                                        <CheckboxInput
                                            id="is_interno"
                                            name="is_interno"
                                            labelName="Interno (pagamento de salário)"
                                            checked={data.is_interno || false}
                                            onChange={(e) => setData("is_interno", e.target.checked)}
                                        />

                                        <CheckboxInput
                                            id="can_access_insurance"
                                            name="can_access_insurance"
                                            labelName="Acesso a Seguros"
                                            checked={data.can_access_insurance ?? true}
                                            onChange={(e) => setData("can_access_insurance", e.target.checked)}
                                        />

                                        <div>
                                            <PersonSelectorInput
                                                title="Gestor(a) de Crédito predefinida"
                                                showRole
                                                emptyLabel="Sem Gestor(a) de Crédito atribuído(a)"
                                                value={data.default_credit_manager}
                                                onChange={(e) => setData("default_credit_manager", e.target.value)}
                                                people={possibleCreditManagers}
                                                optional={true}
                                                errorMessage={errors.default_credit_manager}
                                            />
                                            <p className="text-xs text-neutral-600 mt-1">
                                                Os processos de crédito criados por este agente ficam automaticamente atribuídos a esta Gestor(a) de Crédito. Não altera processos já existentes.
                                            </p>
                                        </div>
                                    </>
                                )}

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
