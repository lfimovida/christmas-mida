import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router } from "@inertiajs/react";
import { useMemo, useState } from "react";
import { FaArrowLeft, FaBars, FaCaretDown, FaCaretRight } from "react-icons/fa";
import SearchInput from "@/Components/SearchInput";
import { handleToast } from "@/Components/toast";
import { useAskDialog } from "@/Components/AskDialog";
import SideMenu from "@/Components/RealEstateProcesses/SideMenu";
import DropZone from "@/Components/RealEstateProcesses/DropZone";
import ProcessCard from "@/Components/RealEstateProcesses/ProcessCard";
import { PRIORITY_META, PRIORITY_ORDER, COMPLETED_TARGETS, groupByMonth, processCountLabel, matchesProcessQuery } from "@/lib/realEstateProcess";

const PAGE = 6;

/** Um mês da lista (XD: «▼ Agosto 2026  8 Processos» + grelha + «Ver mais»). */
function MonthGroup({ group, mode, filter, canDrag, canClose, onMove }) {
    const [open, setOpen] = useState(true);
    const [showAll, setShowAll] = useState(false);
    const items = showAll ? group.items : group.items.slice(0, PAGE);

    return (
        <section className="mb-8">
            <button type="button" onClick={() => setOpen((v) => !v)} className="flex items-center gap-2 mb-4">
                {open ? <FaCaretDown className="w-5 h-5 text-accent-ink" /> : <FaCaretRight className="w-5 h-5 text-accent-ink" />}
                <span className="font-black text-xl text-black">{group.label}</span>
                <span className="text-accent-ink text-sm">{processCountLabel(group.items.length)}</span>
            </button>
            {open && (
                <>
                    <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4 sm:gap-6 items-stretch">
                        {items.map((p) => (
                            <ProcessCard key={p.id} process={p} from={mode} filter={filter} canDrag={canDrag} canClose={canClose} onMove={onMove} />
                        ))}
                    </div>
                    {!showAll && group.items.length > PAGE && (
                        <button type="button" onClick={() => setShowAll(true)} className="mt-4 text-accent-ink font-bold text-sm hover:underline">Ver mais</button>
                    )}
                </>
            )}
        </section>
    );
}

/**
 * Lista de processos (XD ecrã 48) — serve as vistas por prioridade, por etapa,
 * por consultor, concluídas e a pesquisa do hub. Agrupa por mês (escritura
 * nos Escriturados, criação nas restantes), com pesquisa local e o arrastar
 * de cartões para prioridade/estado.
 */
export default function List({ auth, mode, filter, title, processes = [], sideMenu = {}, canUseDragAndDrop = false, canClose = false, activeFilters = {} }) {
    const [ask, askDialog] = useAskDialog();
    const [query, setQuery] = useState(activeFilters?.search || "");
    const [draggedOverZone, setDraggedOverZone] = useState(null);
    const [menuOpen, setMenuOpen] = useState(false);

    const filtered = useMemo(() => processes.filter((p) => matchesProcessQuery(p, query)), [processes, query]);
    const groups = useMemo(
        () => groupByMonth(filtered, mode === "completed" && filter === "escriturados" ? (p) => p.escrituradoAt || p.closedAt || p.createdAt : (p) => p.createdAt),
        [filtered, mode, filter],
    );

    const move = async (process, target) => {
        if (PRIORITY_ORDER.includes(target)) {
            router.patch(route("real-estate.process.update-priority", { id: process.id }), { priority: target }, {
                preserveScroll: true, preserveState: false,
                onSuccess: () => handleToast({ message: `Prioridade alterada para «${PRIORITY_META[target].label}»`, type: "success" }),
                onError: (errors) => handleToast({ message: errors?.priority || "Não foi possível alterar a prioridade.", type: "error" }),
            });
            return;
        }

        const stageTarget = COMPLETED_TARGETS.find((t) => t.type === target);
        if (!stageTarget) return;
        if (!(await ask({ title: `Fechar o processo ${process.number} como «${stageTarget.stage}»?`, confirmLabel: "Fechar processo", tone: "danger" }))) return;

        router.patch(route("real-estate.process.update-stage", { id: process.id }), { stage: stageTarget.stage }, {
            preserveScroll: true, preserveState: false,
            onSuccess: () => handleToast({ message: `Processo movido para «${stageTarget.stage}»`, type: "success" }),
            onError: (errors) => handleToast({ message: errors?.stage || "Não foi possível mover o processo.", type: "error" }),
        });
    };

    const subtitle = mode === "priority" ? `Prioridade ${title}` : title;
    const sideProps = {
        stages: sideMenu.stages, completed: sideMenu.completed, consultants: sideMenu.consultants, showConsultants: sideMenu.showConsultants,
        currentPriority: mode === "priority" ? filter : null,
        currentStage: mode === "stage" ? filter : null,
        currentCompleted: mode === "completed" ? filter : null,
        currentConsultantId: mode === "consultant" ? Number(filter) : null,
    };

    return (
        <AuthenticatedLayout bgColor="bg-secondary" user={auth.user} header={<h2 className="font-semibold text-xl text-neutral-900 leading-tight">Processos — {subtitle}</h2>}>
            <Head title={`Processos — ${subtitle}`} />
            {askDialog}
            <div className="pt-6 sm:pt-8 md:pt-12 bg-secondary min-h-screen pb-16">
                <div className="flex flex-col lg:flex-row gap-6 lg:gap-8 px-2 sm:px-6 md:px-12 lg:px-6 xl:px-12">
                    <SideMenu {...sideProps} isMobileMenuOpen={menuOpen} setIsMobileMenuOpen={setMenuOpen} />

                    <div className="flex-1 min-w-0">
                        <section className="mb-6 sm:mb-8">
                            <div className="lg:hidden flex justify-between items-center mb-4">
                                <button onClick={() => router.visit(route("real-estate.processes"))} className="flex items-center gap-2 text-primary font-bold hover:underline"><FaArrowLeft className="w-4 h-4" />Voltar</button>
                                <button onClick={() => setMenuOpen(true)} className="bg-white rounded-lg p-3 shadow-sm" aria-label="Abrir menu"><FaBars className="w-6 h-6 text-accent-ink" /></button>
                            </div>
                            <div className="flex flex-col md:flex-row md:justify-between md:items-start gap-4">
                                <div>
                                    <h1 className="font-black text-3xl sm:text-4xl lg:text-5xl text-primary">Processos</h1>
                                    <p className="font-black text-xl sm:text-2xl text-accent-ink mt-1">{subtitle}</p>
                                    {activeFilters?.consultant && mode !== "consultant" && (
                                        <p className="text-xs text-neutral-600 mt-1">A mostrar apenas {activeFilters.consultant.name}</p>
                                    )}
                                </div>
                                <div className="w-full md:w-80"><SearchInput placeholder="Procura aqui um tópico..." onSearch={setQuery} initialValue={query} /></div>
                            </div>
                        </section>

                        {groups.length === 0 ? (
                            <div className="bg-white rounded-2xl p-10 shadow-sm max-w-md text-center mx-auto">
                                <h3 className="text-primary font-bold text-xl mb-2">{query ? "Sem resultados" : "Nenhum processo"}</h3>
                                <p className="text-neutral-700 text-sm">{query ? `Nenhum processo desta lista corresponde a «${query}».` : `Não há processos em «${subtitle}» neste momento.`}</p>
                            </div>
                        ) : (
                            groups.map((g) => <MonthGroup key={g.key} group={g} mode={mode} filter={filter} canDrag={canUseDragAndDrop} canClose={canClose} onMove={move} />)
                        )}

                        {canUseDragAndDrop && (
                            <div className="hidden lg:block">
                                <DropZone onDrop={move} draggedOverZone={draggedOverZone} setDraggedOverZone={setDraggedOverZone} canClose={canClose} excludeType={mode === "priority" ? filter : null} />
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
