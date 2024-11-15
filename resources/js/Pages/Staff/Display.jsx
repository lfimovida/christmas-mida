import PrimaryButton from "@/Components/PrimaryButton";
import SearchInput from "@/Components/SearchInput";
import SimpleDropdown from "@/Components/SimpleDropdown";
import TeamDisplay from "@/Components/Staff/TeamDisplay";
import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import { Link } from "@inertiajs/react";

export default function Display({
    auth,
    internal_members,
    consultants,
    team_directors,
    junior_district_directors,
    coordinators,
    inactive_members,
}) {
    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Staff"
            title="A nossa rede"
        >
            <div className="mt-10 flex justify-between">
                <div className="flex justify-between gap-x-5">
                    <SimpleDropdown text="Filtrar por cargo" />
                    <SimpleDropdown disabled="true" text="Filtrar por estado" />

                    <Link href={route("staff.create")}>
                        <PrimaryButton>Criar user</PrimaryButton>
                    </Link>
                </div>

                <SearchInput />
            </div>

            <div className="py-10 flex flex-col gap-10">
                <TeamDisplay
                    title="Os membros da equipa interna"
                    people={internal_members}
                />
                <TeamDisplay title="Consultores" people={consultants} />
                <TeamDisplay
                    title="Diretores de Equipa"
                    people={team_directors}
                />
                <TeamDisplay
                    title="Diretores de Distrito Júnior"
                    people={junior_district_directors}
                />
                <TeamDisplay title="Coordenadores" people={coordinators} />
                <TeamDisplay
                    title="Inativos na Rede"
                    people={inactive_members}
                />
            </div>
        </GenericResponsibilityLayout>
    );
}
