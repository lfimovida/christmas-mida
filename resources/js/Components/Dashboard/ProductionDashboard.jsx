import React from "react";
import { router } from "@inertiajs/react";
import ProductionChart from "@/Components/Dashboard/ProductionChart";
import MonthlyProductionChart from "@/Components/Dashboard/MonthlyProductionChard";
import CardSingle from "@/Components/Dashboard/CardSingle";
import { IoCaretUpOutline } from "react-icons/io5";
import { formatMoneyPt, formatNumberPt } from "@/lib/formatPt";

// The ⓘ texts of this tab, in one place so docs/dashboards/administrativa.md
// and the screen cannot drift apart (LF-1390 method). Each says WHAT is
// summed, WHOSE it is and over WHICH period. `who` is "de toda a empresa" or
// "de <nome>" when the tab was opened for one person (from Carteiras).
export const HINTS = {
    insuranceYear: (who) =>
        `API (base + complementar) das apólices ${who} no estado «Ativa» e sem data de cancelamento, somada por mês da data de início, no ano escolhido. Uma apólice cancelada deixa de contar no mês em que começou — produção líquida de cancelamentos, a mesma regra das comissões.`,
    insuranceMonth: (who) =>
        `A mesma API das apólices ${who} (ativas, sem data de cancelamento), somada por dia da data de início, no mês escolhido.`,
    fundingYear: (who) =>
        `Valor das escrituras registadas pela Direção Financeira ${who}, somado por mês da data da escritura, no ano escolhido. Escrituras feitas mas ainda por registar não entram.`,
    fundingMonth: (who) =>
        `O mesmo valor das escrituras registadas ${who}, somado por dia da data da escritura, no mês escolhido.`,
    insuranceTotal: (who) =>
        `Soma dos doze meses do gráfico anual de seguros: toda a API das apólices ${who} ativas e sem data de cancelamento com início no ano escolhido.`,
    fundingTotal: (who) =>
        `Soma dos doze meses do gráfico anual de financiamentos: todas as escrituras registadas ${who} com data no ano escolhido.`,
};

const sum = (values) => (values || []).reduce((total, value) => total + (Number(value) || 0), 0);
const pt = (value, unit) => (unit === "€" ? formatMoneyPt(value) : `${formatNumberPt(value, { min: 2, max: 2 })} ${unit}`);

/**
 * The company-wide production tab (CEO, Financeira and, since LF-1375, the
 * Coordenadora Administrativa): seguros AND financiamentos, one after the
 * other, each with its year chart and its month chart. With ?user_id it
 * narrows to one person (the link from the Carteiras tab).
 */
export default function ProductionDashboard({ resultados }) {
    const selectedUser = resultados?.selected_user;
    const selectedUserId = resultados?.selected_user_id;
    const isAnonymized = resultados?.is_anonymized || false;
    const urlParams = new URLSearchParams(window.location.search);

    // LF-1380 — a Diretor de Operações restricted to their own structure gets
    // the structure's production, and the payload says so (`scope`).
    const scope = resultados?.scope ?? null;
    const subject = selectedUser ? selectedUser.name : (scope?.subject ?? "Toda a empresa");
    const who = selectedUser ? `de ${selectedUser.name}` : (scope?.who ?? "de toda a empresa");
    const selectedYear = urlParams.get('production_yearly_year') ? parseInt(urlParams.get('production_yearly_year')) : new Date().getFullYear();

    const insuranceYearly = resultados?.production?.insurance?.yearly || resultados?.production?.yearly || [];
    const fundingYearly = resultados?.production?.funding?.yearly || [];

    const handleBackToAll = () => {
        router.get(route('dashboard.production'), {}, {
            preserveState: false,
            preserveScroll: false
        });
    };

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-2xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8 md:space-y-10">
            {selectedUser && (
                <div className="mb-4">
                    <button
                        onClick={handleBackToAll}
                        className="mb-4 text-primary hover:text-accent-ink flex items-center gap-2"
                    >
                        <IoCaretUpOutline className="rotate-[-90deg]" /> Voltar para Produção Global
                    </button>
                    <h2 className="text-2xl sm:text-3xl font-black text-primary mb-2">
                        Produção: {selectedUser.name}
                    </h2>
                    {selectedUser.email && !isAnonymized && (
                        <p className="text-sm text-neutral-700">{selectedUser.email}</p>
                    )}
                    {isAnonymized && (
                        <p className="text-sm text-neutral-600 italic">Dados anonimizados</p>
                    )}
                </div>
            )}

            {/* Produção total do ano: the two sectors side by side, in their
                own units (API is not euros, so there is no single grand
                total to print — "total" here means both businesses). */}
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 sm:gap-4">
                <CardSingle
                    title={`Total ${selectedYear} · Seguros`}
                    value={pt(sum(insuranceYearly), "API")}
                    hint={HINTS.insuranceTotal(who)}
                />
                <CardSingle
                    title={`Total ${selectedYear} · Financiamentos`}
                    value={pt(sum(fundingYearly), "€")}
                    hint={HINTS.fundingTotal(who)}
                />
            </div>

            <div className="w-full">
                <div>
                    <span className="p-2 pl-4 sm:pl-6 pr-4 sm:pr-6 rounded-tl-2xl rounded-tr-2xl bg-primary-light text-primary font-bold text-sm sm:text-base">
                        {selectedUser ? `SEGUROS - ${selectedUser.name.toUpperCase()}` : 'SEGUROS'}
                    </span>
                </div>
                <div className="mt-6 sm:mt-8 md:mt-10">
                    <ProductionChart
                        title="Produção anual · Seguros"
                        subtitle={subject}
                        hint={HINTS.insuranceYear(who)}
                        inputData={insuranceYearly}
                        selectedYear={urlParams.get('production_yearly_year') ? parseInt(urlParams.get('production_yearly_year')) : null}
                    />
                </div>
                <div className="mt-6 sm:mt-8 md:mt-10">
                    <MonthlyProductionChart
                        title="Produção mensal · Seguros"
                        hint={HINTS.insuranceMonth(who)}
                        inputData={resultados?.production?.insurance?.monthly || resultados?.production?.monthly || []}
                        selectedMonth={urlParams.get('production_monthly_month') ? parseInt(urlParams.get('production_monthly_month')) : null}
                        selectedYear={urlParams.get('production_monthly_year') ? parseInt(urlParams.get('production_monthly_year')) : null}
                    />
                </div>
            </div>
            <div className="w-full">
                <div>
                    <span className="p-2 pl-4 sm:pl-6 pr-4 sm:pr-6 rounded-tl-2xl rounded-tr-2xl bg-primary-light text-primary font-bold text-sm sm:text-base">
                        {selectedUser ? `FINANCIAMENTOS - ${selectedUser.name.toUpperCase()}` : 'FINANCIAMENTOS'}
                    </span>
                </div>
                <div className="mt-6 sm:mt-8 md:mt-10">
                    {/* unit="€": both funding charts read "API" until LF-1375,
                        the insurance default, on values that are euros. */}
                    <ProductionChart
                        title="Produção anual · Financiamentos"
                        subtitle={subject}
                        hint={HINTS.fundingYear(who)}
                        inputData={fundingYearly}
                        selectedYear={urlParams.get('production_yearly_year') ? parseInt(urlParams.get('production_yearly_year')) : null}
                        unit="€"
                    />
                </div>
                <div className="mt-6 sm:mt-8 md:mt-10">
                    <MonthlyProductionChart
                        title="Produção mensal · Financiamentos"
                        hint={HINTS.fundingMonth(who)}
                        inputData={resultados?.production?.funding?.monthly || []}
                        selectedMonth={urlParams.get('production_monthly_month') ? parseInt(urlParams.get('production_monthly_month')) : null}
                        selectedYear={urlParams.get('production_monthly_year') ? parseInt(urlParams.get('production_monthly_year')) : null}
                        unit="€"
                    />
                </div>
            </div>
        </div>
    );
}
