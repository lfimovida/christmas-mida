import Pagination from "@/Components/Pagination";
import { Button } from "@/Components/ui/button";
import SearchInput from "@/Components/SearchInput";
import SimpleDropdown from "@/Components/SimpleDropdown";
import TeamDisplay from "@/Components/Staff/TeamDisplay";
import StaffBulkChange from "@/Components/Staff/StaffBulkChange";
import { handleToast } from "@/Components/toast";
import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import { Link, router, usePage } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import { paginate, readPageParam, withPageParam } from "@/lib/clientPagination";
import { replaceUrlKeepingInertia } from "@/lib/inertiaUrl";
import { useSessionFilter } from "@/Utils/useSessionFilter";

// LF-100369 F6 — 24 pessoas por página (divide as grelhas de 2, 3 e 4 colunas).
const STAFF_PAGE_SIZE = 24;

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
    canSeeTeamCommissions,
    bulkChange = null,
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

    // LF-279 — categoria, pesquisa e filtro PDEADS mantêm-se até o browser
    // fechar. Guarda-se o texto escrito (não o normalizado), para a caixa de
    // pesquisa voltar a mostrar o que a pessoa escreveu.
    const [selectedCategoryIndex, setSelectedCategoryIndex] = useSessionFilter("category", 0);
    const [searchText, setSearchText] = useSessionFilter("search", "");
    // LF-1411 — 0 = todos, 1 = já fizeram o curso PDEADS, 2 = ainda não fizeram.
    const [pdeadsFilter, setPdeadsFilter] = useSessionFilter("pdeads", 0);
    // LF-100369 F6 — página atual, lida da URL (?pagina=N) ao abrir, para o
    // recarregar e o «voltar» manterem a página.
    const [page, setPage] = useState(() =>
        typeof window === "undefined" ? 1 : readPageParam(window.location.search)
    );
    const listTopRef = useRef(null);

    // LF-1394 — alteração em massa: só aparece a quem o servidor deixa
    // (bulkChange). A seleção guarda o nome para o diálogo e sobrevive à
    // mudança de página e de filtro.
    const [selecting, setSelecting] = useState(false);
    const [selected, setSelected] = useState(() => new Map());
    const [bulkOpen, setBulkOpen] = useState(false);
    const selection = selecting
        ? {
              isSelected: (id) => selected.has(id),
              toggle: (person) =>
                  setSelected((prev) => {
                      const next = new Map(prev);
                      if (next.has(person.id)) next.delete(person.id);
                      else next.set(person.id, person.name);
                      return next;
                  }),
          }
        : null;
    const stopSelecting = () => {
        setSelecting(false);
        setSelected(new Map());
    };

    const normalize = (str) =>
        str?.toLowerCase().normalize("NFD").replace(/[\u0300-\u036f]/g, "") ?? "";

    const searchQuery = normalize(searchText);

    const handleSearch = (query) => {
        setSearchText(query ?? "");
        setPage(1);
    };

    const handlePdeadsFilter = (value) => {
        setPdeadsFilter(value);
        setPage(1);
    };

    const handleCategorySelect = (index) => {
        setSelectedCategoryIndex(index);
        setPage(1);
    };

    const shouldShowCategory = (categoryIndex) => {
        return selectedCategoryIndex === 0 || selectedCategoryIndex === categoryIndex;
    };

    // Only show filter categories that have at least one member (except "Todos" which is always shown)
    const visibleCategories = memberCategories.filter(
        (cat, idx) => idx === 0 || cat.members.length > 0
    );

    // As secções, pela ordem de sempre (índice = posição em memberCategories).
    // Achatadas numa lista (secção, pessoa) para paginar; depois cada página
    // volta a ser agrupada pela secção, com o título por cima.
    const sectionTitles = {
        1: "Os membros da equipa interna",
    };
    const entries = memberCategories.flatMap((category, categoryIndex) => {
        if (categoryIndex === 0 || !shouldShowCategory(categoryIndex)) return [];
        const title = sectionTitles[categoryIndex] ?? category.label;
        return category.members
            .filter((person) => normalize(person.name).includes(searchQuery))
            .filter((person) =>
                pdeadsFilter === 0 || (pdeadsFilter === 1) === (person.pdeads_course_done === true)
            )
            .map((person) => ({ categoryIndex, title, person }));
    });

    const pageData = paginate(entries, page, STAFF_PAGE_SIZE);
    const pageGroups = pageData.items.reduce((groups, entry) => {
        const lastGroup = groups[groups.length - 1];
        if (lastGroup && lastGroup.categoryIndex === entry.categoryIndex) {
            lastGroup.people.push(entry.person);
        } else {
            groups.push({ categoryIndex: entry.categoryIndex, title: entry.title, people: [entry.person] });
        }
        return groups;
    }, []);

    // A URL segue a página (replaceState: sem uma entrada no histórico por
    // clique). Guarda o estado do Inertia que já está no histórico. Se a lista
    // encolheu e a página pedida já não existe, escreve a página corrigida.
    useEffect(() => {
        if (typeof window === "undefined") return;
        const next = withPageParam(window.location.href, pageData.page);
        if (next !== window.location.href) {
            // Pelo router do Inertia: só com o history, a visita seguinte
            // (p. ex. «Editar») repunha o URL sem ?pagina= e o «voltar» caía
            // na página 1 (lib/inertiaUrl).
            replaceUrlKeepingInertia(next, router);
        }
    }, [pageData.page]);

    const handlePageChange = (next) => {
        setPage(next);
        const top = listTopRef.current;
        if (top?.scrollIntoView) {
            const reduce = window.matchMedia?.("(prefers-reduced-motion: reduce)")?.matches;
            top.scrollIntoView({ behavior: reduce ? "auto" : "smooth", block: "start" });
        }
    };

    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Equipa"
            title={isCreditTeamManager ? "A tua equipa" : "A nossa rede"}
        >
            <div className="mt-10 flex flex-col gap-4 lg:flex-row lg:justify-between">
                <div className="flex flex-wrap gap-x-5 gap-y-3 align-items-center">
                    <SimpleDropdown
                        text="Filtrar por cargo"
                        options={visibleCategories.map((category) => ({
                            id: memberCategories.indexOf(category),
                            name: category.label,
                        }))}
                        optionSelectCallback={handleCategorySelect}
                        selectedValue={selectedCategoryIndex}
                    />

                    <SimpleDropdown
                        text="Curso PDEADS"
                        options={[
                            { id: 0, name: "Curso PDEADS: todos" },
                            { id: 1, name: "Já fizeram o curso" },
                            { id: 2, name: "Ainda não fizeram o curso" },
                        ]}
                        optionSelectCallback={handlePdeadsFilter}
                        selectedValue={pdeadsFilter}
                    />

                    {/* LF-1399 — DE, DDJ e Coordenador Nacional: comissões e carteira da estrutura. */}
                    {canSeeTeamCommissions === true && (
                        <Button variant="secondary" className="uppercase" asChild>
                            <Link href={route("commissions.team")}>Comissões da equipa</Link>
                        </Button>
                    )}

                    {bulkChange && (
                        <Button variant={selecting ? "secondary" : "dark"} className="uppercase" type="button"
                            onClick={() => (selecting ? stopSelecting() : setSelecting(true))}>
                            {selecting ? "Cancelar seleção" : "Alteração em massa"}
                        </Button>
                    )}

                    {/* LF-100308 — só a quem a rota /equipa/criar deixa passar. */}
                    {canRegisterStaff && (
                        <Button variant="dark" className="uppercase" asChild>
                            <Link href={route("staff.create")}>Criar utilizador</Link>
                        </Button>
                    )}
                </div>

                <SearchInput
                    placeholder="Procura aqui um utilizador..."
                    onSearch={handleSearch}
                    initialValue={searchText}
                />
            </div>

            {selecting && (
                <div className="sticky top-2 z-20 mt-4 flex flex-wrap items-center gap-3 rounded-2xl border border-neutral-100 bg-white p-3 shadow-sm">
                    <span className="text-sm font-semibold text-neutral-800">
                        {selected.size === 1 ? "1 pessoa selecionada" : `${selected.size} pessoas selecionadas`}
                    </span>
                    <Button variant="secondary" size="sm" type="button"
                        onClick={() => setSelected((prev) => {
                            const next = new Map(prev);
                            pageData.items.forEach(({ person }) => person?.id != null && next.set(person.id, person.name));
                            return next;
                        })}>
                        Selecionar esta página
                    </Button>
                    <Button variant="secondary" size="sm" type="button" disabled={selected.size === 0} onClick={() => setSelected(new Map())}>
                        Limpar
                    </Button>
                    <Button variant="primary" size="sm" type="button" disabled={selected.size === 0} onClick={() => setBulkOpen(true)}>
                        Alterar cargo / supervisor
                    </Button>
                </div>
            )}

            <div ref={listTopRef} className="scroll-mt-6 py-8 flex flex-col gap-8">
                {pageData.total > 0 && (
                    <p className="text-sm text-neutral-700">
                        A mostrar {pageData.from}–{pageData.to} de {pageData.total} utilizadores
                    </p>
                )}

                {pageGroups.map((group) => (
                    <TeamDisplay
                        key={`${group.categoryIndex}-${pageData.page}`}
                        title={group.title}
                        people={group.people}
                        currentUser={auth.user}
                        selection={selection}
                    />
                ))}

                {/* Show "No users found" if nothing matches the search */}
                {pageData.total === 0 && (
                    <div className="text-center text-primary font-bold">
                        Nenhum utilizador encontrado.
                    </div>
                )}

                <Pagination
                    page={pageData.page}
                    pageCount={pageData.pageCount}
                    onPageChange={handlePageChange}
                />
            </div>
            {bulkChange && (
                <StaffBulkChange
                    show={bulkOpen}
                    onClose={() => setBulkOpen(false)}
                    ids={[...selected.keys()]}
                    bulkChange={bulkChange}
                    onDone={(message) => {
                        setBulkOpen(false);
                        stopSelecting();
                        handleToast({ message, type: "success" });
                        router.reload({ preserveScroll: true });
                    }}
                />
            )}
        </GenericResponsibilityLayout>
    );
}
