import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link, router } from "@inertiajs/react";
import { PersonIcon } from "@/Components/Icons";
import ActiveListFilters from "@/Components/ProcessManagement/ActiveListFilters";
import ReviewTabs from "@/Components/Proposals/ReviewTabs";
// LF-1374 — cada navegação interna leva consigo o estreitamento do URL atual.
import { creditRoute } from "@/lib/creditListScope";
import { FaStar, FaTimes, FaExclamationTriangle, FaBan } from "react-icons/fa";
import { Button } from "@/Components/ui/button";

// Priority Icon Components
function PriorityHighIcon({ className = "" }) {
    return (
        <div className={`flex flex-col items-center justify-center space-y-1.5 ${className}`}>
            <div className="w-16 h-3 bg-primary rounded-lg"></div>
            <div className="w-14 h-3 bg-primary rounded-lg"></div>
            <div className="w-12 h-3 bg-primary rounded-lg"></div>
        </div>
    );
}

function PriorityMediumIcon({ className = "" }) {
    return (
        <div className={`flex flex-col items-center justify-center space-y-1.5 ${className}`}>
            <div className="w-16 h-3 bg-primary-light rounded-lg"></div>
            <div className="w-14 h-3 bg-primary rounded-lg"></div>
            <div className="w-12 h-3 bg-primary rounded-lg"></div>
        </div>
    );
}

function PriorityLowIcon({ className = "" }) {
    return (
        <div className={`flex flex-col items-center justify-center space-y-1.5 ${className}`}>
            <div className="w-16 h-3 bg-primary-light rounded-lg"></div>
            <div className="w-14 h-3 bg-primary-light rounded-lg"></div>
            <div className="w-12 h-3 bg-primary rounded-lg"></div>
        </div>
    );
}

// Priority Card Component
function PriorityCard({ Icon, label, priority }) {
    // LF-100369 B3 — os cartões eram <div onClick>: sem foco, por teclado não
    // se abria nenhum processo. Um <Link> dá foco, Enter e nome de graça.
    const priorityValue = (() => {
        const priorityMap = {
            "Alta": "alta",
            "Média": "media",
            "Baixa": "baixa"
        };
        return priorityMap[label] || "alta";
    })();

    return (
        <div className="flex flex-col items-center w-full">
            <Link
                href={creditRoute('process.priority', { priority: priorityValue })}
                aria-label={`Prioridade ${label}`}
                className="bg-white rounded-2xl sm:rounded-2xl shadow-sm w-full aspect-square max-w-[140px] sm:max-w-[160px] md:max-w-[180px] lg:max-w-[192px] flex flex-col items-center justify-center cursor-pointer hover:shadow-lg transition-shadow focus:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2"
            >
                <Icon className="w-12 sm:w-14 md:w-16" />
            </Link>
            <span className="mt-3 sm:mt-4 text-black font-normal text-center text-xs sm:text-sm max-w-[140px] sm:max-w-[160px] md:max-w-[180px] lg:max-w-[192px]">{label}</span>
        </div>
    );
}

// Stage Component
function Stage({ count, label }) {
    // URL encode the stage label to handle spaces and special characters
    const encodedStage = encodeURIComponent(label);

    return (
        <div className="flex flex-col items-center">
            <Link
                href={creditRoute('process.stage', { stage: encodedStage })}
                aria-label={`${label}: ${count}`}
                className="bg-accent rounded-full w-16 h-16 sm:w-20 sm:h-20 md:w-24 md:h-24 flex items-center justify-center shadow-sm cursor-pointer hover:scale-105 transition-transform flex-shrink-0 focus:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2"
            >
                <span className="text-accent-foreground font-bold text-lg sm:text-xl md:text-2xl">{count}</span>
            </Link>
            <span className="mt-3 text-black font-normal text-center text-xs sm:text-sm max-w-[120px] sm:max-w-[140px] md:max-w-[160px] leading-tight">
                {label}
            </span>
        </div>
    );
}

// Issuer Card Component
function IssuerCard({ id, name, isMe = false }) {
    return (
        <div className="flex flex-col items-center w-full">
            <Link
                href={creditRoute('process.issuer', { issuerId: id })}
                aria-label={`Processos de ${name}`}
                className="bg-white rounded-2xl sm:rounded-2xl shadow-sm w-full aspect-square max-w-[140px] sm:max-w-[160px] md:max-w-[180px] lg:max-w-[192px] flex flex-col items-center justify-center cursor-pointer hover:shadow-lg transition-shadow focus:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2"
            >
                <PersonIcon className="w-12 h-12 sm:w-14 sm:h-14 md:w-16 md:h-16 text-accent-ink" />
            </Link>
            <span className="mt-3 sm:mt-4 text-black font-normal text-center text-xs sm:text-sm max-w-[140px] sm:max-w-[160px] md:max-w-[180px] lg:max-w-[192px]">
                {name}{isMe && <span className="text-neutral-600"> (eu)</span>}
            </span>
        </div>
    );
}

// Gestor(a) de Crédito Card Component (LF-148) — same shape and colours as
// IssuerCard, so the grouping sections read as one family.
function CreditManagerCard({ id, name, count, isSuper = false, isMe = false }) {
    return (
        <div className="flex flex-col items-center w-full">
            <Link
                href={creditRoute('process.credit-manager', { gcId: id })}
                aria-label={count > 0 ? `Processos de ${name}: ${count}` : `Processos de ${name}`}
                className="bg-white rounded-2xl sm:rounded-2xl shadow-sm w-full aspect-square max-w-[140px] sm:max-w-[160px] md:max-w-[180px] lg:max-w-[192px] flex flex-col items-center justify-center cursor-pointer hover:shadow-lg transition-shadow focus:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2"
            >
                <PersonIcon className={`w-12 h-12 sm:w-14 sm:h-14 md:w-16 md:h-16 ${isSuper ? 'text-neutral-600' : 'text-accent-ink'}`} />
                {count > 0 && (
                    <span className={`mt-2 font-bold text-lg sm:text-xl ${isSuper ? 'text-neutral-700' : 'text-accent-ink'}`}>{count}</span>
                )}
            </Link>
            <span className="mt-3 sm:mt-4 text-black font-normal text-center text-xs sm:text-sm max-w-[140px] sm:max-w-[160px] md:max-w-[180px] lg:max-w-[192px]">
                {name}{isMe && <span className="text-neutral-600"> (eu)</span>}
            </span>
            {isSuper && (
                <span className="mt-1 text-neutral-600 text-xs text-center max-w-[140px] sm:max-w-[160px] md:max-w-[180px] lg:max-w-[192px]">Super Gestor(a) de Crédito</span>
            )}
        </div>
    );
}

// Processes awaiting a Gestor(a) de Crédito — the triage queue. Rendered as a
// banner at the top of the page rather than as one more card among the issuer
// and GC grids: it is the only list on the page that asks for a decision, so it
// outranks every "browse by ..." section. Renders nothing at zero, so a cleared
// queue leaves no permanent alarm on the page.
//
// Deliberately no explanatory subtitle: an unassigned process is NOT blocked —
// it still moves through RGPD and the early stages. What needs a Gestor(a) is
// the document-handling work further along, so any "não avançam" wording here
// would be wrong.
function UnassignedBanner({ count }) {
    if (!count) return null;

    const handleClick = () => {
        router.visit(creditRoute('process.credit-manager.unassigned'));
    };

    return (
        <button
            type="button"
            onClick={handleClick}
            aria-label={`Ver os ${count} processos por atribuir`}
            className="mt-6 w-full flex items-center gap-4 sm:gap-5 text-left bg-warning/10 border-2 border-warning rounded-2xl px-4 py-4 sm:px-6 sm:py-5 hover:bg-warning/20 transition-colors"
        >
            <FaExclamationTriangle className="w-8 h-8 sm:w-10 sm:h-10 text-warning flex-shrink-0" />
            <div className="flex-1 min-w-0">
                <p className="text-black font-bold text-base sm:text-xl">
                    {count} {count === 1 ? 'processo à espera' : 'processos à espera'} de Gestor(a) de Crédito
                </p>
            </div>
            <span className="hidden sm:inline-flex items-center gap-2 bg-warning text-white font-bold text-sm px-4 py-2 rounded-lg flex-shrink-0">
                Ver processos <span aria-hidden="true">▸</span>
            </span>
        </button>
    );
}

// Completed Status Icon Components
function EscrituradosIcon({ className = "" }) {
    return <FaStar className={`w-12 h-12 sm:w-14 sm:h-14 md:w-16 md:h-16 text-accent-ink ${className}`} />;
}

function DescontinuadosIcon({ className = "" }) {
    return <FaTimes className={`w-12 h-12 sm:w-14 sm:h-14 md:w-16 md:h-16 text-warning ${className}`} />;
}

function CanceladosIcon({ className = "" }) {
    return (
        <div className={`relative flex items-center justify-center ${className}`}>
            <FaExclamationTriangle className="w-12 h-12 sm:w-14 sm:h-14 md:w-16 md:h-16 text-warning" />
            <span className="absolute text-white font-bold text-lg sm:text-xl leading-none">
                !
            </span>
        </div>
    );
}

function RecusadosRgpdIcon({ className = "" }) {
    return <FaBan className={`w-12 h-12 sm:w-14 sm:h-14 md:w-16 md:h-16 text-warning ${className}`} />;
}

// Completed Card Component
function CompletedCard({ Icon, label }) {
    const status = (() => {
        // Map label to route status value
        const statusMap = {
            "Escriturados": "escriturados",
            "Descontinuados": "descontinuados",
            "Cancelados": "cancelados",
            "Recusados RGPD": "recusados-rgpd",
        };
        return statusMap[label] || label.toLowerCase();
    })();

    return (
        <div className="flex flex-col items-center w-full">
            <Link
                href={creditRoute('process.completed', { status: status })}
                aria-label={label}
                className="bg-white rounded-2xl sm:rounded-2xl shadow-sm w-full aspect-square max-w-[140px] sm:max-w-[160px] md:max-w-[180px] lg:max-w-[192px] flex flex-col items-center justify-center cursor-pointer hover:shadow-lg transition-shadow focus:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2"
            >
                <Icon />
            </Link>
            <span className="mt-3 sm:mt-4 text-black font-normal text-center text-xs sm:text-sm max-w-[140px] sm:max-w-[160px] md:max-w-[180px] lg:max-w-[192px]">{label}</span>
        </div>
    );
}

export default function ProcessManagement({ auth, stages = [], priorities = {}, issuers = [], creditManagers = [], showCreditManagers = false, unassignedCount = 0, completed = {}, userRole = null, canCreateProcesso = false, activeFilters = {} }) {
    const isMockMode = auth?.user?.roles?.includes('Trainee') || false;
    // Use real data from backend, with empty defaults as fallback
    const stagesData = stages.length > 0 ? stages : [];
    const issuersData = issuers;
    const showIssuers = userRole !== 'Consultant';
    const creditManagersData = creditManagers;

    return (
        <AuthenticatedLayout
            bgColor="bg-secondary"
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                    Processos de Crédito
                </h2>
            }
        >
            <Head title="Processos de Crédito" />
            <div className="pt-6 sm:pt-8 md:pt-12 px-2 sm:px-6 md:px-12 lg:px-20 xl:px-40 bg-secondary min-h-screen">
                {/* Mock Mode Banner */}
                {isMockMode && (
                    <div className="mb-6 bg-orange-100 border-2 border-orange-400 rounded-lg p-4">
                        <div className="flex items-center gap-2 mb-2">
                            <span className="text-2xl">⚠️</span>
                            <h3 className="text-lg font-black text-orange-800 uppercase">
                                Modo de Treino
                            </h3>
                        </div>
                        <p className="text-sm text-orange-700">
                            <strong>Dados não são reais.</strong> Todas as ações neste modo são simuladas e não afetarão dados reais do sistema.
                        </p>
                    </div>
                )}
                
                {/* LF-1403 — «Rever»: Seguros | Crédito, só para quem entra nas duas. */}
                <ReviewTabs current="credit" />

                {/* Header Section */}
                <section className="flex justify-between items-center">
                    <h1 data-tour="processes-title" className="uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-primary">
                        PROCESSOS DE CRÉDITO
                    </h1>
                    {canCreateProcesso && (
                        <Button variant="primary" size="lg" className="flex" data-tour="processes-create"
                            onClick={() => router.visit(route('process.create'))}
                        >
                            <span className="text-xl">+</span>
                            <span>Criar Novo Processo</span>
                        </Button>
                    )}
                </section>

                {/* LF-1374 — o quadro chegado de um contador do dashboard vem
                    estreitado às pessoas que o contador usou. Sem isto, um
                    quadro de 4 sobre um universo de 6 lê-se como o retrato
                    completo, e não haveria por onde desfazer o filtro. Mesmos
                    chips das páginas de etapa e de concluídos. */}
                <div className="mt-4">
                    <ActiveListFilters filters={activeFilters} />
                </div>

                {/* Triage queue — first thing on the page for whoever can act on it. */}
                {showCreditManagers && <UnassignedBanner count={unassignedCount} />}

                {/* Priority Section */}
                <section data-tour="processes-priority" className="mt-6 sm:mt-8 md:mt-10">
                    <div className="flex flex-col items-center">
                        <span className="text-accent-ink text-base lg:text-2xl font-bold uppercase">
                            POR PRIORIDADE
                        </span>

                        {/* Priority Cards */}
                        <div className="mt-6 sm:mt-8 md:mt-10 w-full max-w-4xl mx-auto px-2 sm:px-4 md:px-6">
                            <div className="grid grid-cols-2 sm:grid-cols-3 justify-center items-center gap-3 sm:gap-4 md:gap-6 lg:gap-8">
                                <PriorityCard Icon={PriorityHighIcon} label="Alta" priority="alta" />
                                <PriorityCard Icon={PriorityMediumIcon} label="Média" priority="media" />
                                <div className="col-span-2 sm:col-span-1 flex justify-center">
                                    <PriorityCard Icon={PriorityLowIcon} label="Baixa" priority="baixa" />
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                {/* Stage Section */}
                <section data-tour="processes-stage" className="mt-10 sm:mt-12 md:mt-16">
                    <div className="flex flex-col items-center">
                        <span className="text-accent-ink text-base lg:text-2xl font-bold uppercase">
                            POR ETAPA
                        </span>

                        {/* Stages Flow */}
                        <div className="mt-6 sm:mt-8 md:mt-10 w-full">
                            {/* Stages */}
                            <div className="flex flex-wrap justify-between items-start gap-2 sm:gap-4 md:gap-6 w-full px-2 sm:px-4">
                                {stagesData.length > 0 ? (
                                    stagesData.map((stage, index) => (
                                        <div key={index} className="flex-1 min-w-[100px] sm:min-w-[120px] md:min-w-[140px] flex justify-center">
                                            <Stage count={stage.count} label={stage.label} />
                                        </div>
                                    ))
                                ) : (
                                    // Fallback when no data — backend already filters
                                    // "Novo" / "RGPD Submetido" when count = 0, so we
                                    // omit them here too for consistency.
                                    [
                                        { label: "RGPD enviado", count: 0 },
                                        { label: "Documentos requisitados", count: 0 },
                                        { label: "Documentos em validação", count: 0 },
                                        { label: "Documentos Aprovados", count: 0 },
                                        { label: "Simulação banco", count: 0 },
                                        { label: "Simulação de Bancos Enviada", count: 0 },
                                        { label: "Banco Selecionado", count: 0 },
                                        { label: "Crédito Aprovado", count: 0 },
                                        { label: "Escrituras Agendada", count: 0 },
                                    ].map((stage, index) => (
                                        <div key={index} className="flex-1 min-w-[100px] sm:min-w-[120px] md:min-w-[140px] flex justify-center">
                                            <Stage count={stage.count} label={stage.label} />
                                        </div>
                                    ))
                                )}
                            </div>
                        </div>
                    </div>
                </section>

                {/* Quem tem o processo em mãos — o Responsável, ou quem o
                    submeteu enquanto não houver responsável definido.
                    Escondido para Consultores, que só veem os seus. */}
                {showIssuers && (
                    <section data-tour="processes-issuers" className="mt-10 sm:mt-12 md:mt-16">
                        <div className="flex flex-col items-center">
                            <span className="text-accent-ink text-base lg:text-2xl font-bold uppercase">
                                POR CONSULTOR
                            </span>
                            <span className="mt-1 text-xs sm:text-sm text-neutral-700 font-normal">
                                *Apenas com pendências
                            </span>

                            {/* Issuer Cards Grid */}
                            <div className="mt-6 sm:mt-8 md:mt-10 w-full max-w-6xl mx-auto px-2 sm:px-4 md:px-6">
                                {issuersData.length > 0 ? (
                                    <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 gap-3 sm:gap-4 md:gap-6 lg:gap-8 justify-items-center">
                                        {issuersData.map((issuer) => (
                                            <IssuerCard key={issuer.id} id={issuer.id} name={issuer.name} isMe={issuer.isMe} />
                                        ))}
                                    </div>
                                ) : (
                                    <div className="text-center text-neutral-600 text-sm mt-4">
                                        Nenhum emissor com pendências
                                    </div>
                                )}
                            </div>
                        </div>
                    </section>
                )}

                {/* Gestor(a) de Crédito Section (LF-148) — CEO and Super Gestor(a) only */}
                {showCreditManagers && (
                    <section data-tour="processes-credit-managers" className="mt-10 sm:mt-12 md:mt-16">
                        <div className="flex flex-col items-center">
                            <span className="text-accent-ink text-base lg:text-2xl font-bold uppercase">
                                POR GESTOR(A) DE CRÉDITO
                            </span>
                            <span className="mt-1 text-xs sm:text-sm text-neutral-700 font-normal">
                                *Apenas com pendências
                            </span>

                            {/* Credit Manager Cards Grid */}
                            <div className="mt-6 sm:mt-8 md:mt-10 w-full max-w-6xl mx-auto px-2 sm:px-4 md:px-6">
                                {creditManagersData.length > 0 ? (
                                    <div className="flex flex-wrap justify-center gap-3 sm:gap-4 md:gap-6 lg:gap-8">
                                        {creditManagersData.map((gc) => (
                                            <div key={gc.id} className="w-[140px] sm:w-[160px] md:w-[180px] lg:w-[192px]">
                                                <CreditManagerCard id={gc.id} name={gc.name} count={gc.count} isSuper={gc.isSuper} isMe={gc.isMe} />
                                            </div>
                                        ))}
                                    </div>
                                ) : (
                                    <div className="text-center text-neutral-600 text-sm mt-4">
                                        Nenhum processo delegado a uma Gestor(a) de Crédito
                                    </div>
                                )}
                            </div>
                        </div>
                    </section>
                )}

                {/* Completed Section */}
                <section data-tour="processes-completed" className="mt-10 sm:mt-12 md:mt-16">
                    <div className="flex flex-col items-center">
                        <span className="text-accent-ink text-base lg:text-2xl font-bold uppercase">
                            CONCLUÍDOS
                        </span>

                        {/* Completed Cards */}
                        <div className="mt-6 sm:mt-8 md:mt-10 w-full max-w-4xl mx-auto px-2 sm:px-4 md:px-6">
                            <div className="grid grid-cols-2 md:grid-cols-4 justify-center items-center gap-3 sm:gap-4 md:gap-6 lg:gap-8">
                                <CompletedCard Icon={EscrituradosIcon} label="Escriturados" />
                                <CompletedCard Icon={DescontinuadosIcon} label="Descontinuados" />
                                <CompletedCard Icon={CanceladosIcon} label="Cancelados" />
                                <CompletedCard Icon={RecusadosRgpdIcon} label="Recusados RGPD" />
                            </div>
                        </div>
                    </div>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}

