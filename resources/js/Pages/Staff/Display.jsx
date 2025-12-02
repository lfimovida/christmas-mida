import PrimaryButton from "@/Components/PrimaryButton";
import SearchInput from "@/Components/SearchInput";
import SimpleDropdown from "@/Components/SimpleDropdown";
import TeamDisplay from "@/Components/Staff/TeamDisplay";
import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import { Link } from "@inertiajs/react";
import { useState } from "react";
import { hasStaffManagementAccess } from "@/Utils/permissions";

export default function Display({
    auth,
    internal_members,
    consultants,
    team_directors,
    junior_district_directors,
    coordinators,
    inactive_members,
}) {
    const memberCategories = [
        {
            label: "Todos",
            members: [
                ...internal_members,
                ...consultants,
                ...team_directors,
                ...junior_district_directors,
                ...coordinators,
                ...inactive_members,
            ],
        },
        { label: "Equipa Interna", members: internal_members },
        { label: "Consultores", members: consultants },
        { label: "Diretores de Equipa", members: team_directors },
        {
            label: "Diretores de Distrito Júnior",
            members: junior_district_directors,
        },
        { label: "Coordenadores", members: coordinators },
        { label: "Inativos Members", members: inactive_members },
    ];

    const [selectedCategoryIndex, setSelectedCategoryIndex] = useState(0);
    const [searchQuery, setSearchQuery] = useState("");

    const handleSearch = (query) => {
        setSearchQuery(query.toLowerCase());
    };

    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Staff"
            title="A nossa rede"
        >
            <div className="mt-10 flex justify-between">
                <div className="flex justify-between gap-x-5 align-items-center">
                    <SimpleDropdown
                        text="Filtrar por cargo"
                        options={memberCategories.map((category, index) => ({
                            id: index,
                            name: category.label,
                        }))}
                        optionSelectCallback={setSelectedCategoryIndex}
                    />

                    {hasStaffManagementAccess(auth.user) && (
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
                {(selectedCategoryIndex === 0 || selectedCategoryIndex === 1) &&
                    internal_members.filter((person) =>
                        person.name.toLowerCase().includes(searchQuery)
                    ).length > 0 && (
                        <TeamDisplay
                            title="Os membros da equipa interna"
                            people={internal_members.filter((person) =>
                                person.name.toLowerCase().includes(searchQuery)
                            )}
                            currentUser={auth.user}
                        />
                    )}

                {(selectedCategoryIndex === 0 || selectedCategoryIndex === 2) &&
                    consultants.filter((person) =>
                        person.name.toLowerCase().includes(searchQuery)
                    ).length > 0 && (
                        <TeamDisplay
                            title="Consultores"
                            people={consultants.filter((person) =>
                                person.name.toLowerCase().includes(searchQuery)
                            )}
                            currentUser={auth.user}
                        />
                    )}

                {(selectedCategoryIndex === 0 || selectedCategoryIndex === 3) &&
                    team_directors.filter((person) =>
                        person.name.toLowerCase().includes(searchQuery)
                    ).length > 0 && (
                        <TeamDisplay
                            title="Diretores de Equipa"
                            people={team_directors.filter((person) =>
                                person.name.toLowerCase().includes(searchQuery)
                            )}
                            currentUser={auth.user}
                        />
                    )}

                {(selectedCategoryIndex === 0 || selectedCategoryIndex === 4) &&
                    junior_district_directors.filter((person) =>
                        person.name.toLowerCase().includes(searchQuery)
                    ).length > 0 && (
                        <TeamDisplay
                            title="Diretores de Distrito Júnior"
                            people={junior_district_directors.filter((person) =>
                                person.name.toLowerCase().includes(searchQuery)
                            )}
                            currentUser={auth.user}
                        />
                    )}

                {(selectedCategoryIndex === 0 || selectedCategoryIndex === 5) &&
                    coordinators.filter((person) =>
                        person.name.toLowerCase().includes(searchQuery)
                    ).length > 0 && (
                        <TeamDisplay
                            title="Coordenadores"
                            people={coordinators.filter((person) =>
                                person.name.toLowerCase().includes(searchQuery)
                            )}
                            currentUser={auth.user}
                        />
                    )}

                {/* Show Inactive Members */}
                {(selectedCategoryIndex === 0 || selectedCategoryIndex === 6) &&
                    inactive_members.filter((person) =>
                        person.name.toLowerCase().includes(searchQuery)
                    ).length > 0 && (
                        <TeamDisplay
                            title="Inativos na Rede"
                            people={inactive_members.filter((person) =>
                                person.name.toLowerCase().includes(searchQuery)
                            )}
                            currentUser={auth.user}
                        />
                    )}

                {/* Show "No users found" if nothing matches the search */}
                {selectedCategoryIndex !== 0 &&
                    memberCategories[selectedCategoryIndex].members.filter(
                        (person) =>
                            person.name.toLowerCase().includes(searchQuery)
                    ).length === 0 && (
                        <div className="text-center text-primary font-bold">
                            Nenhum utilizador encontrado.
                        </div>
                    )}

                {selectedCategoryIndex === 0 &&
                    ![
                        ...internal_members,
                        ...consultants,
                        ...team_directors,
                        ...junior_district_directors,
                        ...coordinators,
                        ...inactive_members,
                    ].some((person) =>
                        person.name.toLowerCase().includes(searchQuery)
                    ) && (
                        <div className="text-center text-primary font-bold">
                            Nenhum utilizador encontrado.
                        </div>
                    )}
            </div>
        </GenericResponsibilityLayout>
    );
}
