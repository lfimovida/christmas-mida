import PrimaryButton from "@/Components/PrimaryButton";
import SearchInput from "@/Components/SearchInput";
import SimpleDropdown from "@/Components/SimpleDropdown";
import TeamDisplay from "@/Components/Staff/TeamDisplay";
import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import { Link, usePage } from "@inertiajs/react";
import { useState } from "react";

export default function Display({
    auth,
    internal_members,
    consultants,
    team_directors,
    junior_district_directors,
    coordinators,
    north_coordinators,
    south_coordinators,
    ceos,
    operations_directors,
    national_coordinators,
    financial_directors,
    administrative_coordinators,
    marketing_directors,
    academy_directors,
    credit_managers,
    credit_team_managers,
    inactive_members,
    trainees,
    trainers,
    designers,
}) {
    // Ensure all arrays are defined
    const safeArray = (arr) => arr || [];
    const canRegisterStaff = usePage().props?.canRegisterStaff === true;
    
    const memberCategories = [
        {
            label: "Todos",
            members: [
                ...safeArray(internal_members),
                ...safeArray(consultants),
                ...safeArray(team_directors),
                ...safeArray(junior_district_directors),
                ...safeArray(coordinators),
                ...safeArray(north_coordinators),
                ...safeArray(south_coordinators),
                ...safeArray(ceos),
                ...safeArray(operations_directors),
                ...safeArray(national_coordinators),
                ...safeArray(financial_directors),
                ...safeArray(administrative_coordinators),
                ...safeArray(marketing_directors),
                ...safeArray(academy_directors),
                ...safeArray(credit_managers),
                ...safeArray(credit_team_managers),
                ...safeArray(trainers),
                ...safeArray(trainees),
                ...safeArray(inactive_members),
                ...safeArray(designers),
            ],
        },
        { label: "Equipa Interna", members: safeArray(internal_members) },
        { label: "Consultores", members: safeArray(consultants) },
        { label: "Diretores de Equipa", members: safeArray(team_directors) },
        { label: "Diretores de Distrito Júnior", members: safeArray(junior_district_directors) },
        { label: "Coordenadores", members: safeArray(coordinators) },
        { label: "Coordenadores Norte", members: safeArray(north_coordinators) },
        { label: "Coordenadores Sul", members: safeArray(south_coordinators) },
        { label: "CEO", members: safeArray(ceos) },
        { label: "Diretores de Operações", members: safeArray(operations_directors) },
        { label: "Coordenadores Nacionais", members: safeArray(national_coordinators) },
        { label: "Diretores Financeiros", members: safeArray(financial_directors) },
        { label: "Coordenadores Administrativos", members: safeArray(administrative_coordinators) },
        { label: "Diretores de Marketing", members: safeArray(marketing_directors) },
        { label: "Diretores da Academia", members: safeArray(academy_directors) },
        { label: "Super Gestor(a) de Crédito", members: safeArray(credit_managers) },
        { label: "Gestor(a) de Crédito", members: safeArray(credit_team_managers) },
        { label: "Formadores", members: safeArray(trainers) },
        { label: "Formandos", members: safeArray(trainees) },
        { label: "Inativos", members: safeArray(inactive_members) },
        { label: "Designers 3D", members: safeArray(designers) },
    ];

    const isCreditTeamManager = auth.user?.roles?.some(
        (r) => (typeof r === 'string' ? r : r?.name) === 'CreditTeamManager'
    ) ?? false;

    const [selectedCategoryIndex, setSelectedCategoryIndex] = useState(0);
    const [searchQuery, setSearchQuery] = useState("");

    const normalize = (str) =>
        str?.toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "") ?? "";

    const handleSearch = (query) => {
        setSearchQuery(normalize(query));
    };

    const renderTeamSection = (title, members, categoryIndex) => {
        const membersArray = members || [];
        const filtered = membersArray.filter((person) =>
            normalize(person.name).includes(searchQuery)
        );
        
        if (filtered.length === 0) return null;

        return (
            <TeamDisplay
                title={title}
                people={filtered}
                currentUser={auth.user}
            />
        );
    };

    const shouldShowCategory = (categoryIndex) => {
        return selectedCategoryIndex === 0 || selectedCategoryIndex === categoryIndex;
    };

    // Only show filter categories that have at least one member (except "Todos" which is always shown)
    const visibleCategories = memberCategories.filter(
        (cat, idx) => idx === 0 || cat.members.length > 0
    );

    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Staff"
            title={isCreditTeamManager ? "A tua equipa" : "A nossa rede"}
        >
            <div className="mt-10 flex flex-col gap-4 sm:flex-row sm:justify-between">
                <div className="flex justify-between gap-x-5 align-items-center">
                    <SimpleDropdown
                        text="Filtrar por cargo"
                        options={visibleCategories.map((category) => ({
                            id: memberCategories.indexOf(category),
                            name: category.label,
                        }))}
                        optionSelectCallback={setSelectedCategoryIndex}
                    />

                    {/* LF-100308 — só a quem a rota /equipa/criar deixa passar. */}
                    {canRegisterStaff && (
                        <Link href={route("staff.create")}>
                            <button className="inline-flex items-center bg-primary rounded-lg px-4 py-2 uppercase font-semibold text-white">
                                Criar user
                            </button>
                        </Link>
                    )}
                </div>

                <SearchInput
                    placeholder="Procura aqui um utilizador..."
                    onSearch={handleSearch}
                />
            </div>

            <div className="py-10 flex flex-col gap-10">
                {shouldShowCategory(1) && renderTeamSection("Os membros da equipa interna", safeArray(internal_members), 1)}
                {shouldShowCategory(2) && renderTeamSection("Consultores", safeArray(consultants), 2)}
                {shouldShowCategory(3) && renderTeamSection("Diretores de Equipa", safeArray(team_directors), 3)}
                {shouldShowCategory(4) && renderTeamSection("Diretores de Distrito Júnior", safeArray(junior_district_directors), 4)}
                {shouldShowCategory(5) && renderTeamSection("Coordenadores", safeArray(coordinators), 5)}
                {shouldShowCategory(6) && renderTeamSection("Coordenadores Norte", safeArray(north_coordinators), 6)}
                {shouldShowCategory(7) && renderTeamSection("Coordenadores Sul", safeArray(south_coordinators), 7)}
                {shouldShowCategory(8) && renderTeamSection("CEO", safeArray(ceos), 8)}
                {shouldShowCategory(9) && renderTeamSection("Diretores de Operações", safeArray(operations_directors), 9)}
                {shouldShowCategory(10) && renderTeamSection("Coordenadores Nacionais", safeArray(national_coordinators), 10)}
                {shouldShowCategory(11) && renderTeamSection("Diretores Financeiros", safeArray(financial_directors), 11)}
                {shouldShowCategory(12) && renderTeamSection("Coordenadores Administrativos", safeArray(administrative_coordinators), 12)}
                {shouldShowCategory(13) && renderTeamSection("Diretores de Marketing", safeArray(marketing_directors), 13)}
                {shouldShowCategory(14) && renderTeamSection("Diretores da Academia", safeArray(academy_directors), 14)}
                {shouldShowCategory(15) && renderTeamSection("Super Gestor(a) de Crédito", safeArray(credit_managers), 15)}
                {shouldShowCategory(16) && renderTeamSection("Gestor(a) de Crédito", safeArray(credit_team_managers), 16)}
                {shouldShowCategory(17) && renderTeamSection("Formadores", safeArray(trainers), 17)}
                {shouldShowCategory(18) && renderTeamSection("Formandos", safeArray(trainees), 18)}
                {shouldShowCategory(19) && renderTeamSection("Inativos", safeArray(inactive_members), 19)}
                {shouldShowCategory(20) && renderTeamSection("Designers 3D", safeArray(designers), 20)}

                {/* Show "No users found" if nothing matches the search */}
                {selectedCategoryIndex !== 0 &&
                    memberCategories[selectedCategoryIndex].members.filter(
                        (person) =>
                            normalize(person.name).includes(searchQuery)
                    ).length === 0 && (
                        <div className="text-center text-primary font-bold">
                            Nenhum utilizador encontrado.
                        </div>
                    )}

                {selectedCategoryIndex === 0 &&
                    memberCategories[0].members.filter(
                        (person) =>
                            normalize(person.name).includes(searchQuery)
                    ).length === 0 && (
                        <div className="text-center text-primary font-bold">
                            Nenhum utilizador encontrado.
                        </div>
                    )}
            </div>
        </GenericResponsibilityLayout>
    );
}
