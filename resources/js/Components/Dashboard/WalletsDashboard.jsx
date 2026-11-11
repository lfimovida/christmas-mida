import React, { useState, useEffect, useRef } from "react";
import { Link, router, usePage } from "@inertiajs/react";
import Pagination from "@/Components/Pagination";
import { paginate, readPageParam, withPageParam } from "@/lib/clientPagination";
import { replaceUrlKeepingInertia } from "@/lib/inertiaUrl";
import { Bar } from "react-chartjs-2";
import RankingTeam from "./RankingTeam";
import { IoCaretUpOutline } from "react-icons/io5";
import UserAvatar from "../UserAvatar";
import InfoTip from "@/Components/InfoTip";
import { formatMoneyPt, formatNumberPt, pluralise, formatPercentPt } from "@/lib/formatPt";
import "@/lib/chartPt";

/**
 * LF-1376 — definições dos números do separador «Carteiras»
 * (DashboardController::wallets), verificadas numa amostra de dev e escritas
 * em docs/dashboards/financeira.md. Este separador fica no painel da
 * Financeira nas duas configurações da flag.
 */
const HINTS = {
    chart:
        "Pagamentos de carteira por mês, no ano civil em curso: soma das linhas de comissão de tipo WP (carteira pessoal) e WT (carteira de equipa), pelo mês A QUE a comissão diz respeito. Na base de dev não existe nenhuma linha WT, pelo que hoje o gráfico é só carteira pessoal.",
    totalCarteira:
        "Soma da API (base + complementar) de todas as apólices da empresa no estado «Ativa» e sem data de cancelamento. Sem período: é o valor da carteira agora. «Valor em Carteira» e «Valor Total em Carteira» são exatamente o mesmo número calculado de duas maneiras — a API da apólice.",
    emDia:
        "A mesma soma, limitada às apólices cujo estado de pagamento é «tudo pago» (current_payment_status = all_paid). Sem período. As restantes estão em cobrança, em atraso ou canceladas — é o que o separador Cobranças detalha.",
    totalEsperado:
        "Soma de TODAS as linhas de carteira (WP e WT) alguma vez geradas, sem qualquer limite de período nem de estado — inclui as já pagas. Não é o que falta pagar este mês; para isso, a lista de comissões.",
    porUtilizador:
        "Uma ficha por pessoa com apólices ativas: «Valor em Carteira» é a API dessas apólices (sem período) e «Pagamentos Esperados» é a soma de todas as linhas de carteira dessa pessoa, desde sempre. Ordenadas pelo valor de carteira.",
    userCarteira:
        "API (base + complementar) das apólices ativas e sem data de cancelamento desta pessoa. Sem período — é o estado da carteira agora. O número de apólices ao lado abre a lista já filtrada.",
    userDesbloqueio:
        "Estado do desbloqueio da carteira pessoal desta pessoa (users.wallet_unlocked), com o limiar do cargo e a data a partir da qual a janela de avaliação conta. O desbloqueio é decidido na geração de comissões sobre 12 meses a partir dessa data, não por este ecrã. Só se aplica a Consultores e Diretores de Equipa.",
    userEsperado:
        "Soma de todas as linhas de carteira (WP e WT) desta pessoa, desde sempre, e por baixo a parte cujas comissões são do mês corrente.",
    userCancelados:
        "Apólices desta pessoa com data de cancelamento dentro do ano civil em curso, e a API que saiu da carteira com elas. Período: ano corrente, pela data de cancelamento.",
};

/** Título com o seu ⓘ, opcionalmente marcado como cartão para o teste. */
const Titled = ({ title, hint, className, card = false, as: Tag = "p" }) => (
    <Tag className={className} {...(card ? { "data-dashboard-card": title } : {})}>
        {title}
        <InfoTip
            label={card ? `O que conta em "${title}"` : `Como funciona "${title}"`}
            className="ml-1 align-middle text-neutral-400 hover:text-accent transition-colors"
            contentClassName="text-left font-normal"
        >
            {hint}
        </InfoTip>
    </Tag>
);

// [Ponto 118] Ocultar os totais de carteira na dashboard. Pôr a false para
// voltar a mostrar os valores totais de carteira.
const HIDE_WALLET_TOTALS = true;

// LF-100709 — «Carteiras por Utilizador» desenhava um cartão por pessoa (cada
// um ~230 px empilhado num telemóvel). 12 por página = 4 linhas de 3 no
// computador. Os totais globais vêm do servidor e não dependem da página.
const WALLETS_PAGE_SIZE = 12;

export default function WalletsDashboard({ resultados }) {
    // LF-100408 — a lista de apólices (/proposta/revisao) não abre para todos
    // os papéis que veem as carteiras (o Coordenador Nacional leva 404): sem
    // acesso à rota, a contagem fica sem link.
    const canReviewProposals = usePage().props?.routeAccess?.reviewProposals === true;
    const selectedUserIdFromUrl = resultados?.selected_user_id;
    const walletByUser = resultados?.by_user?.wallet_values || [];
    const cancelledWalletByUser = resultados?.by_user?.cancelled_wallet || {};

    // Find user from URL parameter if provided
    const initialSelectedUser = selectedUserIdFromUrl 
        ? walletByUser.find(u => u.id === selectedUserIdFromUrl) 
        : null;
    
    const [selectedUser, setSelectedUser] = useState(initialSelectedUser);
    const [viewMode, setViewMode] = useState(initialSelectedUser ? 'user' : 'global'); // 'global' or 'user'

    // Update selected user when URL parameter changes
    useEffect(() => {
        if (selectedUserIdFromUrl) {
            const user = walletByUser.find(u => u.id === selectedUserIdFromUrl);
            if (user) {
                setSelectedUser(user);
                setViewMode('user');
            }
        }
    }, [selectedUserIdFromUrl, walletByUser]);

    const globalWalletValue = resultados?.global?.wallet_value ?? 0;
    const globalPortfolioValue = resultados?.global?.portfolio_value ?? 0;
    const globalPaidValue = resultados?.global?.paid_value ?? 0;
    const totalExpectedPayments = resultados?.global?.total_expected_payments ?? 0;
    
    const expectedPaymentsByUser = resultados?.by_user?.expected_payments || [];
    
    const chartData = resultados?.chart?.data || [];
    const chartLabels = resultados?.chart?.labels || ["JAN", "FEV", "MAR", "ABR", "MAI", "JUN", "JUL", "AGO", "SET", "OUT", "NOV", "DEZ"];

    const labelColors = { titleColor: "#FF6600", barColor: "#FF6600" };

    // Combine wallet values and expected payments for user list
    const userList = walletByUser.map(walletUser => {
        const expectedPayment = expectedPaymentsByUser.find(ep => ep.id === walletUser.id);
        return {
            ...walletUser,
            total_expected: expectedPayment?.total_expected ?? 0,
            current_month_expected: expectedPayment?.current_month_expected ?? 0
        };
    }).sort((a, b) => b.wallet_value - a.wallet_value);

    // Página da lista por utilizador, em ?pagina= (recarregar e «voltar» mantêm-na).
    const [page, setPage] = useState(() =>
        typeof window === "undefined" ? 1 : readPageParam(window.location.search)
    );
    const listTopRef = useRef(null);
    const pageData = paginate(userList, page, WALLETS_PAGE_SIZE);

    useEffect(() => {
        if (typeof window === "undefined" || viewMode !== 'global') return;
        const next = withPageParam(window.location.href, pageData.page);
        if (next !== window.location.href) {
            replaceUrlKeepingInertia(next, router);
        }
    }, [pageData.page, viewMode]);

    const handlePageChange = (next) => {
        setPage(next);
        const top = listTopRef.current;
        if (top?.scrollIntoView) {
            const reduce = window.matchMedia?.("(prefers-reduced-motion: reduce)")?.matches;
            top.scrollIntoView({ behavior: reduce ? "auto" : "smooth", block: "start" });
        }
    };

    const handleUserClick = (user) => {
        setSelectedUser(user);
        setViewMode('user');
    };

    const handleBackToGlobal = () => {
        setSelectedUser(null);
        setViewMode('global');
    };

    if (viewMode === 'user' && selectedUser) {
        return (
            <section className="space-y-6 sm:space-y-8">
                <div className="bg-white rounded-2xl p-4 sm:p-6 md:p-8 lg:p-10">
                    <button
                        onClick={handleBackToGlobal}
                        className="mb-4 text-primary hover:text-accent-ink flex items-center gap-2"
                    >
                        <IoCaretUpOutline className="rotate-[-90deg]" /> Voltar
                    </button>
                    <h2 className="text-2xl sm:text-3xl font-black text-primary mb-6">
                        Carteira: {selectedUser.name}
                    </h2>
                    
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4 sm:gap-6">
                        <div className="bg-accent-light rounded-2xl p-4 sm:p-6">
                            <Titled
                                title="Valor em Carteira"
                                hint={HINTS.userCarteira}
                                card
                                className="text-primary font-bold text-lg sm:text-xl mb-2"
                            />
                            <p className="text-accent font-black text-2xl sm:text-3xl md:text-4xl break-words">
                                {formatMoneyPt((selectedUser.wallet_value ?? 0))}
                            </p>
                            {/* LF-100407 — a linha «N/A» das apólices sem dono tem id vazio:
                                um user_id vazio não filtra e abriria a lista de toda a gente. */}
                            {!selectedUser.id || !canReviewProposals ? (
                                <p className="text-sm text-primary font-semibold mt-2">
                                    {selectedUser.policy_count} {selectedUser.policy_count === 1 ? 'apólice' : 'apólices'}
                                </p>
                            ) : (
                            <Link
                                href={route('proposal.review', { user_id: selectedUser.id, start_date: '2000-01-01', end_date: new Date().toISOString().split('T')[0], view: 'policies' })}
                                className="text-sm text-primary hover:text-accent-ink font-semibold mt-2 cursor-pointer hover:underline inline-block"
                            >
                                {selectedUser.policy_count} {selectedUser.policy_count === 1 ? 'apólice' : 'apólices'}
                            </Link>
                            )}
                        </div>
                        
                        <div className="bg-accent-light rounded-2xl p-4 sm:p-6">
                            <Titled
                                title="Estado do Desbloqueio da Carteira"
                                hint={HINTS.userDesbloqueio}
                                card
                                className="text-primary font-bold text-lg sm:text-xl mb-2"
                            />
                            {selectedUser.wallet_supported === false ? (
                                <div>
                                    <p className="text-neutral-600 font-bold text-lg sm:text-xl mb-2">
                                        Carteira não aplicável
                                    </p>
                                    <p className="text-sm text-neutral-600">
                                        O desbloqueio de carteira não se aplica a este cargo. Apenas Consultores e Diretores de Equipa têm acesso à carteira desbloqueada.
                                    </p>
                                </div>
                            ) : selectedUser.wallet_unlocked ? (
                                <div>
                                    <p className="text-green-600 font-bold text-lg sm:text-xl mb-2">
                                        ✓ Carteira Desbloqueada
                                    </p>
                                    {selectedUser.register_date && (
                                        <p className="text-sm text-neutral-700">
                                            Data de início: {new Date(selectedUser.register_date).toLocaleDateString('pt-PT')}
                                        </p>
                                    )}
                                    {selectedUser.unlock_start_date && (
                                        <p className="text-sm text-neutral-600 mt-1">
                                            Período de avaliação atual: {new Date(selectedUser.unlock_start_date).toLocaleDateString('pt-PT')}
                                        </p>
                                    )}
                                </div>
                            ) : (
                                <div>
                                    <p className="text-orange-600 font-bold text-lg sm:text-xl mb-2">
                                        Carteira Bloqueada
                                    </p>
                                    {selectedUser.current_api != null && selectedUser.required_api != null && (
                                        <div className="mt-3">
                                            <div className="w-full bg-neutral-100 rounded-full h-4 mb-2">
                                                <div
                                                    className="bg-primary h-4 rounded-full transition-all"
                                                    style={{ width: `${Math.min(selectedUser.api_percentage, 100)}%` }}
                                                ></div>
                                            </div>
                                            <p className="text-sm text-neutral-700">
                                                {formatNumberPt(selectedUser.current_api, { min: 2, max: 2 })} API / {formatNumberPt(selectedUser.required_api)} API
                                            </p>
                                            <p className="text-xs text-neutral-600 mt-1">
                                                {formatPercentPt(selectedUser.api_percentage)} concluído
                                            </p>
                                        </div>
                                    )}
                                    {selectedUser.register_date && (
                                        <p className="text-sm text-neutral-700 mt-2">
                                            Data de início: {new Date(selectedUser.register_date).toLocaleDateString('pt-PT')}
                                        </p>
                                    )}
                                    {selectedUser.unlock_start_date && (
                                        <p className="text-sm text-neutral-600 mt-1">
                                            Período de avaliação atual: {new Date(selectedUser.unlock_start_date).toLocaleDateString('pt-PT')}
                                        </p>
                                    )}
                                </div>
                            )}
                        </div>
                        
                        <div className="bg-accent-light rounded-2xl p-4 sm:p-6">
                            <Titled
                                title="Pagamentos Esperados (Total)"
                                hint={HINTS.userEsperado}
                                card
                                className="text-primary font-bold text-lg sm:text-xl mb-2"
                            />
                            <p className="text-accent font-black text-2xl sm:text-3xl md:text-4xl break-words">
                                {formatMoneyPt((selectedUser.total_expected ?? 0))}
                            </p>
                            <p className="text-sm text-neutral-700 mt-2">
                                Este mês: {formatMoneyPt((selectedUser.current_month_expected ?? 0))}
                            </p>
                        </div>
                    </div>

                    {/* Cancelled wallet policies card */}
                    {cancelledWalletByUser[selectedUser.id] && cancelledWalletByUser[selectedUser.id].count > 0 && (
                        <div className="mt-6 bg-red-50 border border-red-200 rounded-2xl p-4 sm:p-6">
                            <div className="flex items-center justify-between mb-3">
                                <Titled
                                    title={`Apólices Canceladas em ${new Date().getFullYear()}`}
                                    hint={HINTS.userCancelados}
                                    card
                                    className="text-red-700 font-bold text-lg sm:text-xl"
                                />
                                <span className="text-sm font-semibold text-red-600">
                                    {pluralise(cancelledWalletByUser[selectedUser.id].count, "apólice", "apólices")} · {formatMoneyPt((cancelledWalletByUser[selectedUser.id].total_wallet_value ?? 0))} retirados da carteira
                                </span>
                            </div>
                            {/* LF-100403 — anonimizado, o servidor não manda as apólices. */}
                            {cancelledWalletByUser[selectedUser.id].policies.length > 0 && (
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="text-left text-red-700 border-b border-red-200">
                                            <th className="py-2 pr-3">Apólice</th>
                                            <th className="py-2 pr-3">Tipo</th>
                                            <th className="py-2 pr-3">Data Início</th>
                                            <th className="py-2 pr-3">Data Cancelamento</th>
                                            <th className="py-2 pr-3 text-right">Valor Carteira</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {cancelledWalletByUser[selectedUser.id].policies.map((p, idx) => (
                                            <tr key={`${p.number}-${idx}`} className="border-b border-red-100">
                                                <td className="py-2 pr-3 font-mono">{p.number}</td>
                                                <td className="py-2 pr-3 uppercase">{p.insurance_type || '—'}</td>
                                                <td className="py-2 pr-3">{p.start_date ? new Date(p.start_date).toLocaleDateString('pt-PT') : '—'}</td>
                                                <td className="py-2 pr-3">{p.cancel_date ? new Date(p.cancel_date).toLocaleDateString('pt-PT') : '—'}</td>
                                                <td className="py-2 pr-3 text-right font-semibold">
                                                    {formatMoneyPt((p.wallet_value ?? 0))}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            )}
                        </div>
                    )}
                </div>
            </section>
        );
    }

    return (
        <section className="space-y-6 sm:space-y-8">
            <div className="bg-white rounded-2xl rounded-tr-none p-4 sm:p-6 md:p-8 lg:p-10">
                <div className="flex flex-col xl:flex-row gap-6 sm:gap-8">
                    <div className="w-full xl:w-3/4 min-w-0">
                        <div className="p-2 sm:p-4">
                            <Titled
                                title={`Pagamentos de Carteira por Mês (${new Date().getFullYear()})`}
                                hint={HINTS.chart}
                                className="font-black text-lg sm:text-xl pb-2 text-primary"
                            />
                            <Bar
                                data={{
                                    labels: chartLabels,
                                    datasets: [
                                        {
                                            data: chartData,
                                            backgroundColor: labelColors.barColor,
                                            borderColor: labelColors.barColor,
                                            borderRadius: 50,
                                            barPercentage: 0.4,
                                            categoryPercentage: 0.9,
                                        },
                                    ],
                                }}
                                options={{
                                    plugins: {
                                        legend: { display: false },
                                    },
                                    scales: {
                                        x: {
                                            ticks: {
                                                display: true,
                                            },
                                            border: {
                                                display: false,
                                            },
                                            grid: {
                                                drawOnChartArea: false,
                                                drawBorder: false,
                                                lineWidth: 0,
                                            },
                                        },
                                        y: {
                                            beginAtZero: true,
                                            ticks: {
                                                display: true,
                                                // pt-PT: «1.400», não o «1,400» do en-US do browser.
                                                callback: (value) => formatNumberPt(value),
                                            },
                                            border: {
                                                display: false,
                                            },
                                            grid: {
                                                drawOnChartArea: false,
                                                drawBorder: false,
                                                lineWidth: 0,
                                            },
                                        },
                                    },
                                }}
                            />
                        </div>
                    </div>
                    <div className="w-full xl:w-1/4 xl:pt-14 text-center flex flex-col gap-4 sm:gap-6">
                        {!HIDE_WALLET_TOTALS && (
                        <div className="p-2 sm:p-4 bg-white rounded-2xl">
                            <Titled
                                title="Valor Total em Carteira"
                                hint={HINTS.totalCarteira}
                                card
                                className="font-black text-lg sm:text-xl pb-1 text-primary"
                            />
                            <p className="font-black text-2xl sm:text-3xl md:text-4xl pb-1 text-accent break-words">
                                {formatMoneyPt(globalPortfolioValue)}
                            </p>
                            <p className="text-xs text-neutral-600 pb-3">
                                Soma do prémio anual de todas as apólices ativas
                            </p>
                            <div className="border-t border-neutral-200 my-2"></div>
                            <Titled
                                title="Valor em Carteira (em dia)"
                                hint={HINTS.emDia}
                                card
                                className="font-bold text-sm sm:text-base pb-1 text-primary"
                            />
                            <p className="font-bold text-lg sm:text-xl pb-1 text-accent break-words">
                                {formatMoneyPt(globalPaidValue)}
                            </p>
                            <p className="text-xs text-neutral-600">
                                Apenas apólices com todos os pagamentos em dia
                            </p>
                        </div>
                        )}
                        <div className="p-2 sm:p-4 bg-white rounded-2xl">
                            <Titled
                                title="Total Pagamentos Esperados"
                                hint={HINTS.totalEsperado}
                                card
                                className="font-black text-lg sm:text-xl pb-2 text-primary"
                            />
                            <p className="font-black text-2xl sm:text-3xl md:text-4xl pb-2 text-accent break-words">
                                {formatMoneyPt(totalExpectedPayments)}
                            </p>
                        </div>
                    </div>
                </div>
            </div>

            <div ref={listTopRef} className="bg-white rounded-2xl p-4 sm:p-6 md:p-8 lg:p-10 scroll-mt-4">
                <Titled
                    as="h2"
                    title="Carteiras por Utilizador"
                    hint={HINTS.porUtilizador}
                    className="text-xl sm:text-2xl font-black text-primary mb-6"
                />
                <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 sm:gap-6">
                    {pageData.items.map((user) => (
                        <div
                            key={user.id}
                            onClick={() => handleUserClick(user)}
                            className="bg-accent-light rounded-2xl p-4 sm:p-6 cursor-pointer hover:shadow-lg transition-shadow"
                        >
                            <div className="flex items-center gap-3 mb-4">
                                <UserAvatar
                                    photo={user.avatar}
                                    name={user.name}
                                    size="w-12 h-12"
                                />
                                <div>
                                    <p className="font-bold text-primary">{user.name}</p>
                                    {user.email && (
                                        <p className="text-sm text-neutral-700">{user.email}</p>
                                    )}
                                </div>
                            </div>
                            <div className="space-y-2">
                                <div>
                                    <p className="text-sm text-neutral-700">Valor em Carteira</p>
                                    <p className="font-black text-lg sm:text-xl text-accent-ink">
                                        {formatMoneyPt((user.wallet_value ?? 0))}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-sm text-neutral-700">Pagamentos Esperados</p>
                                    <p className="font-black text-lg sm:text-xl text-accent-ink">
                                        {formatMoneyPt((user.total_expected ?? 0))}
                                    </p>
                                </div>
                                <p className="text-xs text-neutral-600 mt-2">
                                    {user.policy_count} {user.policy_count === 1 ? 'apólice' : 'apólices'} • Clique para ver detalhes
                                </p>
                            </div>
                        </div>
                    ))}
                </div>
                <Pagination
                    className="mt-6"
                    page={pageData.page}
                    pageCount={pageData.pageCount}
                    onPageChange={handlePageChange}
                />
            </div>
        </section>
    );
}

