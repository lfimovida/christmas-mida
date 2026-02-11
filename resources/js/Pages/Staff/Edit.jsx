import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import { FaCamera } from "react-icons/fa";
import { useForm, router } from "@inertiajs/react";
import TextInput from "@/Components/TextInput";
import DateInput from "@/Components/DateInput";
import PhoneNumberInput from "@/Components/PhoneNumberInput";
import NumberInput from "@/Components/NumberInput";
import DocumentsUploaderInput from "@/Components/DocumentsUploaderInput";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import PersonSelectorInput from "@/Components/PersonSelectorInput";
import CheckboxInput from "@/Components/CheckboxInput";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import PhotoUpload from "@/Components/PhotoUpload";
import { format } from 'date-fns';

const ChooseRoleContainer = ({ data, roles, handleRoleChoice, errors, onPhotoChange, currentPhoto }) => {
    return (
        <div className="bg-white rounded-2xl p-10 flex flex-col gap-y-5">
            <PhotoUpload
                onPhotoChange={onPhotoChange}
                currentPhoto={currentPhoto}
                title="Foto do Utilizador"
                className="mb-5"
            />

            <SingleSelectionInput
                title="Cargo a desempenhar"
                options={roles}
                onChange={handleRoleChoice}
                value={data.role}
                eloquent
                errorMessage={errors.role && "Escolha um dos cargos"}
            />
        </div>
    );
};

const PersonalInformationForm = ({ data, setData, errors, possibleSupervisors, possibleResponsiblePersons }) => {
    return (
        <div className="bg-white rounded-2xl p-10 flex flex-col gap-y-5">
            <div className="flex flex-col">
                <span className="text-primary text-lg font-black">Informações Pessoais</span>
            </div>

            <TextInput
                id="name"
                name="name"
                title="Nome Completo"
                value={data.name}
                className="mt-1 block w-full"
                onChange={(e) => setData("name", e.target.value)}
                errorMessage={errors.name && 'Insira o nome completo'}
                disabled={true}
            />

            <TextInput
                id="email"
                name="email"
                title="Email"
                value={data.email}
                className="mt-1 block w-full"
                onChange={(e) => setData("email", e.target.value)}
                errorMessage={errors.email && 'Insira o email'}
                disabled={true}
            />

            <DateInput
                id="birth_date"
                name="birth_date"
                title="Data de Nascimento"
                value={data.birth_date}
                className="mt-1 block w-full"
                onChange={(e) => setData("birth_date", e.target.value)}
                errorMessage={errors.birth_date && 'Insira a data de nascimento'}
            />

            <PhoneNumberInput
                id="phone_number"
                name="phone_number"
                title="Número de Telefone"
                value={data.phone_number}
                className="mt-1 block w-full"
                onChange={(e) => setData("phone_number", e.target.value)}
                errorMessage={errors.phone_number && 'Insira o número de telefone'}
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
                disabled={!!data.agent_code}
            />

            <PersonSelectorInput
                title="Supervisor"
                showRole
                value={data.supervisor}
                onChange={(e) =>
                    setData("supervisor", e.target.value)
                }
                people={possibleSupervisors}
                optional={true}
            />

            <PersonSelectorInput
                title="Responsável pela Entrada"
                showRole
                value={data.responsible_person}
                onChange={(e) =>
                    setData("responsible_person", e.target.value)
                }
                people={possibleResponsiblePersons}
                optional={true}
            />
        </div>
    );
};

const ProfessionalInformationForm = ({ data, setData, errors }) => {
    return (
        <div className="bg-white rounded-2xl p-10 flex flex-col gap-y-5">
            <div className="flex flex-col">
                <span className="text-primary text-lg font-black">Informações Profissionais</span>
            </div>

            <DateInput
                id="register_date"
                name="register_date"
                title="Data de Registo na Plataforma"
                value={data.register_date}
                className="mt-1 block w-full"
                onChange={(e) => setData("register_date", e.target.value)}
                errorMessage={errors.register_date && 'Insira a data de registo'}
            />

            <TextInput
                id="iban"
                name="iban"
                title="IBAN"
                value={data.iban}
                className="mt-1 block w-full"
                onChange={(e) => setData("iban", e.target.value)}
                errorMessage={errors.iban && 'Insira o IBAN'}
            />

            <CheckboxInput
                id="is_interno"
                name="is_interno"
                labelName="Interno (pagamento de salário)"
                checked={data.is_interno || false}
                onChange={(e) => setData("is_interno", e.target.checked)}
            />
        </div>
    );
};

const RoleHistorySection = ({ roleHistory = [] }) => {
    if (roleHistory.length === 0) {
        return null;
    }

    const roleDisplayNames = {
        'Consultant': 'Consultor(a)',
        'TeamDirector': 'Diretor(a) de Equipa',
        'JuniorDistrictDirector': 'Diretor(a) de Distrito Júnior',
        'Coordinator': 'Coordenador(a)',
        'NationalCoordinator': 'Coordenador(a) Nacional',
        'FinancialDirector': 'Diretor(a) Financeiro',
        'OperationsDirector': 'Diretor(a) de Operações',
        'AdministrativeCoordinator': 'Coordenador(a) Administrativo(a)',
        'MarketingDirector': 'Diretor(a) de Marketing',
        'CEO': 'CEO',
        'AcademyDirector': 'Director(a) da Academia',
        'Trainer': 'Formador(a)',
        'Trainee': 'Formando(a)',
        'CreditManager': 'Gestor(a) de Crédito',
        'Inactive': 'Inativo(a)',
        'NorthCoordinator': 'Coordenador(a) Norte',
        'SouthCoordinator': 'Coordenador(a) Sul',
        'RealEstateManager': 'Gestor(a) de Imobiliário',
        'RealEstateAgent': 'Agente Imobiliário',
    };

    return (
        <div className="bg-white rounded-2xl p-10 flex flex-col gap-y-5">
            <div className="flex flex-col">
                <span className="text-primary text-lg font-black">Histórico de Cargos</span>
            </div>

            <div className="overflow-x-auto">
                <table className="w-full text-sm text-left">
                    <thead className="text-xs text-gray-700 uppercase bg-gray-50">
                        <tr>
                            <th className="px-4 py-3">Cargo</th>
                            <th className="px-4 py-3">Data Início</th>
                            <th className="px-4 py-3">Data Fim</th>
                            <th className="px-4 py-3">Alterado por</th>
                        </tr>
                    </thead>
                    <tbody>
                        {roleHistory.map((entry) => (
                            <tr key={entry.id} className="border-b">
                                <td className="px-4 py-3 font-medium">
                                    {roleDisplayNames[entry.role_name] || entry.role_name}
                                </td>
                                <td className="px-4 py-3">{entry.start_date || '-'}</td>
                                <td className="px-4 py-3">
                                    {entry.end_date || (
                                        <span className="text-green-600 font-medium">Atual</span>
                                    )}
                                </td>
                                <td className="px-4 py-3">{entry.changed_by || '-'}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
};

export default function Edit({ auth, user, roles, possibleSupervisors, possibleResponsiblePersons, roleHistory = [] }) {
    const { data, setData, patch, post, errors, processing } = useForm({
        name: user.name || "",
        email: user.email || "",
        role: user.role ? String(roles.find(r => r.name === user.role)?.id) : "",
        birth_date: user.birth_date ? format(new Date(user.birth_date), 'yyyy-MM-dd') : "",
        phone_number: user.phone_number || "",
        taxpayer_number: user.taxpayer_number || "",
        agent_code: user.agent_code || "",
        supervisor: user.supervisor_id ? String(user.supervisor_id) : "",
        responsible_person: user.entry_responsible_id ? String(user.entry_responsible_id) : "",
        register_date: user.register_date ? format(new Date(user.register_date), 'yyyy-MM-dd') : "",
        iban: user.iban || "",
        is_interno: user.is_interno || false,
        morada: user.morada || "",
        photo: null
    });

    const selectedRoleIsConsultant = () => {
        const selectedRole = roles.find(role => role.id === data.role);
        return selectedRole?.name === 'Consultant';
    };

    const handleRoleChoice = (roleId) => {
        setData("role", roleId);
    };

    const handleSubmit = (e) => {
        e.preventDefault();

        if (data.photo && data.photo instanceof File) {
            // For photo uploads, use POST with _method=PATCH
            const formData = new FormData();
            formData.append('_method', 'PATCH');
            Object.keys(data).forEach(key => {
                if (data[key] !== null && data[key] !== undefined) {
                    formData.append(key, data[key]);
                }
            });

            // Use post method with FormData
            post(route('staff.update', user.id), {
                data: formData,
                forceFormData: true,
            });
        } else {
            // For regular updates without photo, use patch
            patch(route('staff.update', user.id));
        }
    };

    const handlePhotoChange = (file) => {
        setData("photo", file);
    };

    const isCEO = auth.user?.roles?.some(role => role.name === 'CEO' || (typeof role === 'string' && role === 'CEO'));

    const handleArchive = () => {
        if (confirm('Tem a certeza que deseja arquivar este utilizador? Esta ação não pode ser desfeita.')) {
            router.post(route('staff.archive', user.id), {}, {
                onSuccess: () => {
                    router.visit(route('staff'));
                },
                onError: (errors) => {
                    console.error('Error archiving user:', errors);
                }
            });
        }
    };

    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Editar Utilizador"
            title={`Editar ${user.name}`}
        >
            <form onSubmit={handleSubmit} className="flex flex-col gap-y-10">
                <ChooseRoleContainer
                    data={data}
                    roles={roles}
                    handleRoleChoice={handleRoleChoice}
                    errors={errors}
                    onPhotoChange={handlePhotoChange}
                    currentPhoto={user.photo ? `/storage/${user.photo}` : null}
                />

                <PersonalInformationForm
                    data={data}
                    setData={setData}
                    errors={errors}
                    possibleSupervisors={possibleSupervisors}
                    possibleResponsiblePersons={possibleResponsiblePersons}
                />

                <ProfessionalInformationForm
                    data={data}
                    setData={setData}
                    errors={errors}
                />

                <RoleHistorySection roleHistory={roleHistory} />

                <div className="flex justify-between items-center">
                    {isCEO && (
                        <SecondaryButton
                            type="button"
                            onClick={handleArchive}
                            className="!bg-red-600 !hover:bg-red-700 !text-white"
                        >
                            Arquivar Utilizador
                        </SecondaryButton>
                    )}
                    <div className={isCEO ? "ml-auto" : ""}>
                        <PrimaryButton disabled={processing}>
                            {processing ? 'A atualizar...' : 'Atualizar Utilizador'}
                        </PrimaryButton>
                    </div>
                </div>
            </form>
        </GenericResponsibilityLayout>
    );
}
