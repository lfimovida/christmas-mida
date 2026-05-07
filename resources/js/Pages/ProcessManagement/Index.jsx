import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router } from "@inertiajs/react";
import { PersonIcon } from "@/Components/Icons";
import { FaStar, FaTimes, FaExclamationTriangle, FaBan } from "react-icons/fa";

// Priority Icon Components
function PriorityHighIcon({ className = "" }) {
    return (
        <div className={`flex flex-col items-center justify-center space-y-1.5 ${className}`}>
            <div className="w-16 h-3 bg-primary rounded"></div>
            <div className="w-14 h-3 bg-primary rounded"></div>
            <div className="w-12 h-3 bg-primary rounded"></div>
        </div>
    );
}

function PriorityMediumIcon({ className = "" }) {
    return (
        <div className={`flex flex-col items-center justify-center space-y-1.5 ${className}`}>
            <div className="w-16 h-3 bg-primary-light rounded"></div>
            <div className="w-14 h-3 bg-primary rounded"></div>
            <div className="w-12 h-3 bg-primary rounded"></div>
        </div>
    );
}

function PriorityLowIcon({ className = "" }) {
    return (
        <div className={`flex flex-col items-center justify-center space-y-1.5 ${className}`}>
            <div className="w-16 h-3 bg-primary-light rounded"></div>
            <div className="w-14 h-3 bg-primary-light rounded"></div>
            <div className="w-12 h-3 bg-primary rounded"></div>
        </div>
    );
}

// Priority Card Component
function PriorityCard({ Icon, label, priority }) {
    const handleClick = () => {
        const priorityMap = {
            "Alta": "alta",
            "Média": "media",
            "Baixa": "baixa"
        };
        const priorityValue = priorityMap[label] || "alta";
        router.visit(route('process.priority', { priority: priorityValue }));
    };

    return (
        <div className="flex flex-col items-center w-full">
            <div
                onClick={handleClick}
                className="bg-white rounded-2xl sm:rounded-3xl shadow-below w-full aspect-square max-w-[140px] sm:max-w-[160px] md:max-w-[180px] lg:max-w-[192px] flex flex-col items-center justify-center cursor-pointer hover:shadow-lg transition-shadow"
            >
                <Icon className="w-12 sm:w-14 md:w-16" />
            </div>
            <span className="mt-3 sm:mt-4 text-black font-normal text-center text-xs sm:text-sm max-w-[140px] sm:max-w-[160px] md:max-w-[180px] lg:max-w-[192px]">{label}</span>
        </div>
    );
}

// Stage Component
function Stage({ count, label }) {
    const handleClick = () => {
        // URL encode the stage label to handle spaces and special characters
        const encodedStage = encodeURIComponent(label);
        router.visit(route('process.stage', { stage: encodedStage }));
    };

    return (
        <div className="flex flex-col items-center">
            <div
                onClick={handleClick}
                className="bg-accent rounded-full w-16 h-16 sm:w-20 sm:h-20 md:w-24 md:h-24 flex items-center justify-center shadow-below cursor-pointer hover:scale-105 transition-transform flex-shrink-0"
            >
                <span className="text-white font-bold text-lg sm:text-xl md:text-2xl">{count}</span>
            </div>
            <span className="mt-3 text-black font-normal text-center text-xs sm:text-sm max-w-[120px] sm:max-w-[140px] md:max-w-[160px] leading-tight">
                {label}
            </span>
        </div>
    );
}

// Issuer Card Component
function IssuerCard({ name }) {
    const handleClick = () => {
        // URL encode the issuer name to handle spaces and special characters
        const encodedIssuer = encodeURIComponent(name);
        router.visit(route('process.issuer', { issuer: encodedIssuer }));
    };

    return (
        <div className="flex flex-col items-center w-full">
            <div
                onClick={handleClick}
                className="bg-white rounded-2xl sm:rounded-3xl shadow-below w-full aspect-square max-w-[140px] sm:max-w-[160px] md:max-w-[180px] lg:max-w-[192px] flex flex-col items-center justify-center cursor-pointer hover:shadow-lg transition-shadow"
            >
                <PersonIcon className="w-12 h-12 sm:w-14 sm:h-14 md:w-16 md:h-16 text-accent" />
            </div>
            <span className="mt-3 sm:mt-4 text-black font-normal text-center text-xs sm:text-sm max-w-[140px] sm:max-w-[160px] md:max-w-[180px] lg:max-w-[192px]">{name}</span>
        </div>
    );
}

// Completed Status Icon Components
function EscrituradosIcon({ className = "" }) {
    return <FaStar className={`w-12 h-12 sm:w-14 sm:h-14 md:w-16 md:h-16 text-accent ${className}`} />;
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
    const handleClick = () => {
        // Map label to route status value
        const statusMap = {
            "Escriturados": "escriturados",
            "Descontinuados": "descontinuados",
            "Cancelados": "cancelados",
            "Recusados RGPD": "recusados-rgpd",
        };
        const status = statusMap[label] || label.toLowerCase();
        router.visit(route('process.completed', { status: status }));
    };

    return (
        <div className="flex flex-col items-center w-full">
            <div
                onClick={handleClick}
                className="bg-white rounded-2xl sm:rounded-3xl shadow-below w-full aspect-square max-w-[140px] sm:max-w-[160px] md:max-w-[180px] lg:max-w-[192px] flex flex-col items-center justify-center cursor-pointer hover:shadow-lg transition-shadow"
            >
                <Icon />
            </div>
            <span className="mt-3 sm:mt-4 text-black font-normal text-center text-xs sm:text-sm max-w-[140px] sm:max-w-[160px] md:max-w-[180px] lg:max-w-[192px]">{label}</span>
        </div>
    );
}

export default function ProcessManagement({ auth, stages = [], priorities = {}, issuers = [], completed = {}, userRole = null, canCreateProcesso = false }) {
    const isMockMode = auth?.user?.roles?.includes('Trainee') || false;
    // Use real data from backend, with empty defaults as fallback
    const stagesData = stages.length > 0 ? stages : [];
    const issuersData = issuers.length > 0 ? issuers.map(issuer => issuer.name) : [];
    const showIssuers = userRole !== 'Consultant';

    return (
        <AuthenticatedLayout
            bgColor="bg-secondary"
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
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
                
                {/* Header Section */}
                <section className="flex justify-between items-center">
                    <span className="uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-primary">
                        PROCESSOS DE CRÉDITO
                    </span>
                    {canCreateProcesso && (
                        <button
                            onClick={() => router.visit(route('process.create'))}
                            className="bg-accent text-white px-4 py-2 sm:px-6 sm:py-3 rounded-lg text-sm sm:text-base font-bold hover:bg-accent/90 transition-colors flex items-center gap-2 shadow-lg"
                        >
                            <span className="text-xl">+</span>
                            <span>Criar Novo Processo</span>
                        </button>
                    )}
                </section>

                {/* Priority Section */}
                <section className="mt-6 sm:mt-8 md:mt-10">
                    <div className="flex flex-col items-center">
                        <span className="text-accent text-base lg:text-2xl font-bold uppercase">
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
                <section className="mt-10 sm:mt-12 md:mt-16">
                    <div className="flex flex-col items-center">
                        <span className="text-accent text-base lg:text-2xl font-bold uppercase">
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
                                    // Show all stages with 0 count if no data
                                    [
                                        { label: "Novo", count: 0 },
                                        { label: "RGPD enviado", count: 0 },
                                        { label: "RGPD Submetido", count: 0 },
                                        { label: "Documentos requisitados", count: 0 },
                                        { label: "Documentos Submetidos", count: 0 },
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

                {/* Issuer Section - Hidden for Consultants */}
                {showIssuers && (
                    <section className="mt-10 sm:mt-12 md:mt-16">
                        <div className="flex flex-col items-center">
                            <span className="text-accent text-base lg:text-2xl font-bold uppercase">
                                POR EMISSOR
                            </span>
                            <span className="mt-1 text-xs sm:text-sm text-gray-600 font-normal">
                                *Apenas com pendências
                            </span>

                            {/* Issuer Cards Grid */}
                            <div className="mt-6 sm:mt-8 md:mt-10 w-full max-w-6xl mx-auto px-2 sm:px-4 md:px-6">
                                {issuersData.length > 0 ? (
                                    <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 gap-3 sm:gap-4 md:gap-6 lg:gap-8 justify-items-center">
                                        {issuersData.map((issuer, index) => (
                                            <IssuerCard key={index} name={issuer} />
                                        ))}
                                    </div>
                                ) : (
                                    <div className="text-center text-gray-500 text-sm mt-4">
                                        Nenhum emissor com pendências
                                    </div>
                                )}
                            </div>
                        </div>
                    </section>
                )}

                {/* Completed Section */}
                <section className="mt-10 sm:mt-12 md:mt-16">
                    <div className="flex flex-col items-center">
                        <span className="text-accent text-base lg:text-2xl font-bold uppercase">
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

