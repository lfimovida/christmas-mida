import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router } from "@inertiajs/react";
import { useState } from "react";
import { FaSearch } from "react-icons/fa";
import { PersonIcon } from "@/Components/Icons";
import PriorityIcon from "@/Components/RealEstateProcesses/PriorityIcon";
import { CompletedIcon } from "@/Components/RealEstateProcesses/SideMenu";
import { PRIORITY_META, PRIORITY_ORDER, COMPLETED_MENU } from "@/lib/realEstateProcess";

/** Cartão quadrado branco do hub (o «+ Criar Processo» e os «Por consultor»). */
function SquareCard({ onClick, label, children, sub = null }) {
    return (
        <div className="flex flex-col items-center w-full">
            <button type="button" onClick={onClick} className="bg-white rounded-full shadow-sm w-full aspect-square max-w-[140px] sm:max-w-[160px] md:max-w-[176px] flex flex-col items-center justify-center hover:shadow-lg hover:scale-[1.03] transition-all">
                {children}
            </button>
            <span className="mt-3 text-black text-center text-xs sm:text-sm max-w-[176px]">{label}</span>
            {sub && <span className="text-neutral-600 text-xs">{sub}</span>}
        </div>
    );
}

/**
 * Hub «Processos de Imobiliário» (XD ecrã 47): pesquisa, «+ Criar Processo»,
 * Por Prioridade (4), Por Etapa (as 9 etapas com contador), Por consultor
 * (para quem vê mais do que os seus) e Concluídas (Escriturados, Não
 * Qualificadas, Recusadas, Expiradas).
 */
export default function Index({ auth, stages = [], priorities = {}, completed = {}, consultants = [], showConsultants = false }) {
    const [query, setQuery] = useState("");

    const search = (e) => {
        e.preventDefault();
        if (query.trim()) router.visit(route("real-estate.process.search", { search: query.trim() }));
    };

    return (
        <AuthenticatedLayout bgColor="bg-secondary" user={auth.user} header={<h2 className="font-semibold text-xl text-neutral-900 leading-tight">Processos de Imobiliário</h2>}>
            <Head title="Processos de Imobiliário" />
            <div className="pt-6 sm:pt-8 md:pt-12 px-2 sm:px-6 md:px-12 lg:px-20 xl:px-40 bg-secondary min-h-screen pb-16">
                <section className="flex flex-col md:flex-row md:justify-between md:items-center gap-4">
                    <h1 className="font-black text-3xl sm:text-4xl lg:text-5xl text-primary">Processos de Imobiliário</h1>
                    <form onSubmit={search} className="flex items-center rounded-full bg-white px-5 py-3 shadow-sm w-full md:w-80">
                        <input type="text" value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Procura aqui um tópico..." className="flex-1 min-w-0 bg-transparent border-none outline-none text-sm text-neutral-900 placeholder-neutral-400 focus:ring-0" aria-label="Pesquisar processos" />
                        <button type="submit" aria-label="Pesquisar"><FaSearch className="w-4 h-4 text-accent-ink" /></button>
                    </form>
                </section>

                <section className="mt-8 sm:mt-10 flex justify-center">
                    <SquareCard onClick={() => router.visit(route("real-estate.process.create"))} label="Criar Processo">
                        <span className="text-accent-ink text-7xl font-light leading-none" aria-hidden="true">+</span>
                    </SquareCard>
                </section>

                <section className="mt-10 sm:mt-12">
                    <h2 className="text-accent-ink text-base lg:text-2xl font-bold uppercase text-center tracking-wide">Por Prioridade</h2>
                    <div className="mt-6 w-full max-w-4xl mx-auto grid grid-cols-2 md:grid-cols-4 gap-4 md:gap-8 justify-items-center">
                        {PRIORITY_ORDER.map((p) => (
                            <div key={p} className="flex flex-col items-center w-full">
                                <button type="button" onClick={() => router.visit(route("real-estate.process.priority", { priority: p }))} className="w-full max-w-[140px] sm:max-w-[160px] md:max-w-[176px] shadow-sm rounded-full hover:scale-[1.03] transition-transform" aria-label={`Prioridade ${PRIORITY_META[p].label}`}>
                                    <PriorityIcon priority={p} size="lg" />
                                </button>
                                <span className="mt-3 text-black text-xs sm:text-sm">{PRIORITY_META[p].label}{priorities?.[p] ? <span className="text-neutral-600"> ({priorities[p]})</span> : null}</span>
                            </div>
                        ))}
                    </div>
                </section>

                <section className="mt-10 sm:mt-12">
                    <h2 className="text-accent-ink text-base lg:text-2xl font-bold uppercase text-center tracking-wide">Por Etapa</h2>
                    <div className="mt-6 flex flex-wrap justify-center gap-4 md:gap-6">
                        {stages.map((stage) => (
                            <div key={stage.label} className="flex flex-col items-center w-[120px] sm:w-[140px]">
                                <button type="button" onClick={() => router.visit(route("real-estate.process.stage", { stage: encodeURIComponent(stage.label) }))} className="bg-accent rounded-full w-16 h-16 sm:w-20 sm:h-20 flex items-center justify-center shadow-sm hover:scale-105 transition-transform" aria-label={`${stage.label}: ${stage.count}`}>
                                    <span className="text-accent-foreground font-bold text-xl sm:text-2xl">{stage.count}</span>
                                </button>
                                <span className="mt-3 text-black text-center text-xs sm:text-sm leading-tight">{stage.label}</span>
                            </div>
                        ))}
                    </div>
                </section>

                {showConsultants && (
                    <section className="mt-10 sm:mt-12">
                        <h2 className="text-accent-ink text-base lg:text-2xl font-bold uppercase text-center tracking-wide">Por Consultor</h2>
                        <p className="text-center text-xs text-neutral-600 mt-1">*Apenas com processos ativos</p>
                        <div className="mt-6 w-full max-w-5xl mx-auto grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 gap-4 md:gap-6 justify-items-center">
                            {consultants.length === 0 && <p className="col-span-full text-neutral-600 text-sm">Nenhum consultor com processos ativos</p>}
                            {consultants.map((c) => (
                                <SquareCard key={c.id} onClick={() => router.visit(route("real-estate.process.consultant", { userId: c.id }))} label={c.isMe ? `${c.name} (eu)` : c.name} sub={c.count ? `${c.count} ${c.count === 1 ? "processo" : "processos"}` : null}>
                                    <PersonIcon className="w-14 h-14 text-accent-ink" />
                                </SquareCard>
                            ))}
                        </div>
                    </section>
                )}

                <section className="mt-10 sm:mt-12">
                    <h2 className="text-accent-ink text-base lg:text-2xl font-bold uppercase text-center tracking-wide">Concluídas</h2>
                    {/* Mesma forma da secção «Por Prioridade» acima e dos alvos do
                        arrastar: o quadrado de cor É o cartão. Sem o `SquareCard`
                        branco à volta, que punha uma caixa dentro de outra — e, no
                        «Escriturados», uma caixa branca sobre um cartão branco. */}
                    <div className="mt-6 w-full max-w-4xl mx-auto grid grid-cols-2 md:grid-cols-4 gap-4 md:gap-8 justify-items-center">
                        {COMPLETED_MENU.map((item) => (
                            <div key={item.slug} className="flex flex-col items-center w-full">
                                <button type="button" onClick={() => router.visit(route("real-estate.process.completed", { status: item.slug }))} className="w-full max-w-[140px] sm:max-w-[160px] md:max-w-[176px] shadow-sm rounded-full hover:scale-[1.03] transition-transform" aria-label={item.label}>
                                    <CompletedIcon slug={item.slug} size="lg" />
                                </button>
                                <span className="mt-3 text-black text-center text-xs sm:text-sm">{item.label}{completed?.[item.slug] ? <span className="text-neutral-600"> ({completed[item.slug]})</span> : null}</span>
                            </div>
                        ))}
                    </div>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
