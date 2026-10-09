import React from "react";
import {
    IoAtCircle,
    IoCaretUpOutline,
    IoFastFoodOutline,
    IoFlashlight,
    IoStatsChart,
    IoWifi,
} from "react-icons/io5";
import { ChartDuoLine } from "./ChartDuoLine";
import { FaLightbulb } from "react-icons/fa";
import { IoIosPhonePortrait, IoIosWater } from "react-icons/io";
import { FaHouseChimney } from "react-icons/fa6";
import { TbSteeringWheel } from "react-icons/tb";
import { GiGearHammer } from "react-icons/gi";
import { MdCleaningServices, MdMonitor } from "react-icons/md";
import { BsFillJournalBookmarkFill } from "react-icons/bs";
import IconLFAgua from "../IconLF/IconLFAgua";
import IconLFSalario from "../IconLF/IconLFSalario";
import IconLFInternet from "../IconLF/IconLFInternet";
import IconLFRenda from "../IconLF/IconLFRenda";
import IconLFLuz from "../IconLF/IconLFLuz";
import IconLFComida from "../IconLF/IconLFComida";
import IconLFViagens from "../IconLF/IconLFVIagens";
import IconLFManutencao from "../IconLF/IconLFManutencao";
import IconLFMateriais from "../IconLF/IconLFMateriais";
import IconLFLimpeza from "../IconLF/IconLFLimpeza";
import IconLFTarifarios from "../IconLF/IconLFTarifarios";
import IconLFContabilidade from "../IconLF/IconLFContabilidade";
import IconLFEstadias from "../IconLF/IconLFEstadias";
import IconLFSegurancaSocial from "../IconLF/IconLFSegurancaSocial";
import IconLFIRC from "../IconLF/IconLFIRC";
import IconLFIVA from "../IconLF/IconLFIVA";
import IconLFAutarquicas from "../IconLF/IconLFAutarquicas";
import IconLFCredito from "../IconLF/IconLFCredito";
import IconLFMeta from "../IconLF/IconLFMeta";
import IconLFComissoesConsultores from "../IconLF/IconLFComissoesConsultores";
import IconLFComissoesDiretores from "../IconLF/IconLFComissoesDiretores";
import IconLFAdvogada from "../IconLF/IconLFAdvogada";
import IconLFSeguros from "../IconLF/IconLFSeguros";
import IconLFDiversos from "../IconLF/IconLFDiversos";
import InfoTip from "@/Components/InfoTip";
import { formatMoneyPt } from "@/lib/formatPt";

/**
 * LF-1376 — o que cada número deste separador conta, lido em
 * DashboardController::expenses(). Definições e verificação em
 * docs/dashboards/financeira.md.
 *
 * Nota de leitura: «Despesas» aqui são só comissões e salários internos. Os
 * ícones importados neste ficheiro (água, luz, renda, comida, contabilidade,
 * IVA, IRC…) vêm do desenho original, que previa as despesas de funcionamento
 * da empresa; essas não existem em tabela nenhuma da aplicação e, por isso,
 * nunca aparecem. Está registado nas perguntas de produto.
 */
const HINTS = {
    chart:
        "Duas linhas do ano civil em curso, mês a mês. «Despesas» é a soma das comissões de cada mês (pelo mês A QUE a comissão diz respeito). «Entradas» é a soma do prémio total dos recibos de cliente pagos na Real Vida nesse mês — prémio do cliente, não receita da L&F, que recebe a comissão sobre ele. Os salários internos não entram na linha de despesas, mas entram no cartão «Total de Gastos deste Mês».",
    totalGastos:
        "Comissões com ano/mês iguais ao mês corrente mais os salários internos lançados para o mês corrente. A percentagem compara com o mês anterior. Antes de o fecho correr, o mês corrente está legitimamente a zeros.",
    totalEntradas:
        "Soma do prémio total dos recibos de cliente pagos na Real Vida com data de pagamento no mês corrente (policy_payments.premium_total). É o que o cliente pagou à seguradora, não o que a L&F recebeu — a parte da L&F é a comissão sobre esse prémio.",
    items:
        "Os gastos do mês corrente repartidos por tipo de linha de comissão — Comissões Pessoais (P), Comissões Equipa (T), Carteira Pessoal (WP) e Carteira Equipa (WT) — mais uma entrada «Salários Internos» quando há salários lançados no mês. Máximo de oito, do maior para o menor.",
    maisCaras:
        "Os quatro maiores gastos individuais do mês corrente: cada um é UMA linha de comissão (uma apólice de uma pessoa) ou o total de salário de uma pessoa, e o nome mostrado é o da pessoa, não o de uma rubrica de despesa. Período: mês corrente.",
};

/** Título de bloco com o seu ⓘ. */
const BlockTitle = ({ title, hint }) => (
    <span className="font-black text-lg sm:text-xl text-primary">
        {title}
        <InfoTip
            label={`Como funciona "${title}"`}
            className="ml-1 align-middle text-gray-400 hover:text-accent transition-colors"
            contentClassName="text-left font-normal"
        >
            {hint}
        </InfoTip>
    </span>
);

/** Cartão de número com ⓘ e marcador para o teste de cobertura. */
const NumberCard = ({ title, hint, children }) => (
    <div className="p-2 sm:p-4" data-dashboard-card={title}>
        <p className="font-black text-lg sm:text-xl pb-2 text-primary">
            {title}
            <InfoTip
                label={`O que conta em "${title}"`}
                className="ml-1 align-middle text-gray-400 hover:text-accent transition-colors"
                contentClassName="text-left font-normal"
            >
                {hint}
            </InfoTip>
        </p>
        {children}
    </div>
);

export default function ExpensesDashboard({ resultados }) {
    const canceladosData = resultados?.dash?.cancelados || [];
    const recuperadosData = resultados?.dash?.recuperados || [];
    const labels = resultados?.dash?.labels || [];
    
    // Get expense items from resultados or use empty array (will need backend support)
    const expenseItems = resultados?.expenses?.items || [];
    
    // Get financial totals
    const totalGastos = resultados?.financial?.totalGastos ?? 0;
    const totalEntradas = resultados?.financial?.totalEntradas ?? 0;
    const variacaoGastos = resultados?.financial?.variacaoGastos ?? 0;
    const variacaoEntradas = resultados?.financial?.variacaoEntradas ?? 0;
    
    // Get most expensive expenses
    const despesasMaisCaras = resultados?.expenses?.maisCaras || [];

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20">
            <section className="py-4 sm:py-6 md:py-8 px-4 sm:px-6 md:px-10 pt-6 sm:pt-8 md:pt-10 mb-4 sm:mb-6 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8">
                <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                    <BlockTitle title="Total de Despesas e Entradas deste Mês" hint={HINTS.chart} />
                    <div className="w-full sm:w-40 flex justify-start sm:justify-end gap-2 sm:gap-0">
                        <span className="flex text-xs mr-1 text-primary whitespace-nowrap">
                            <IoAtCircle className="mr-1 p-0.5" /> Entradas
                        </span>
                        <span className="flex text-xs mr-1 text-accent whitespace-nowrap">
                            <IoAtCircle className="mr-1 p-0.5" /> Despesas
                        </span>
                    </div>
                </div>
                <div className="w-full min-w-0 overflow-hidden">
                    <ChartDuoLine resultados={resultados}></ChartDuoLine>
                </div>
            </section>
            <div className="flex flex-col xl:flex-row gap-4 sm:gap-6">
                <div className={"w-full xl:w-1/2"}>
                    {/* O grelhado nunca disse o que estava a repartir; o ⓘ do
                        título diz por que tipos de linha de comissão é que o
                        total do mês está dividido (LF-1376). */}
                    <div className="p-2 sm:p-4 pb-0">
                        <BlockTitle title="Gastos deste Mês por Tipo" hint={HINTS.items} />
                    </div>
                    <div
                        className={
                            "grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3 sm:gap-4 content-start fill-accent"
                        }
                    >
                    {(expenseItems.length > 0 ? expenseItems : []).map((item, index) => {
                        return (
                            <div key={index + 1} className="pt-0 pl-0 p-2 sm:p-4">
                                <div className="bg-white text-center shadow-md p-2 sm:p-3">
                                    <p className="flex justify-center">
                                        {item.icon}
                                    </p>
                                    <p className="text-xs pt-2 break-words">{item.text}</p>
                                    <p className="font-black text-lg sm:text-xl md:text-2xl pb-2 text-primary break-words">
                                        {formatMoneyPt(item.value, { decimals: "auto" })}
                                    </p>
                                </div>
                            </div>
                        );
                    })}
                    </div>
                </div>
                <div className={"w-full xl:w-1/2 p-4 sm:p-6 bg-white rounded-2xl"}>
                    <NumberCard title="Total de Gastos deste Mês" hint={HINTS.totalGastos}>
                        <p className="font-black text-2xl sm:text-3xl md:text-4xl pb-2 text-accent break-words">
                            {formatMoneyPt(totalGastos, { decimals: "auto" })}
                        </p>
                        {variacaoGastos !== 0 && (
                            <p className={`${variacaoGastos > 0 ? 'text-green-600' : 'text-red-600'} pb-2 text-xs pl-4 relative`}>
                                <IoCaretUpOutline className="absolute left-0" /> {Math.abs(variacaoGastos)}%
                                vs mês passado
                            </p>
                        )}
                    </NumberCard>
                    <NumberCard title="Total de Entradas deste Mês" hint={HINTS.totalEntradas}>
                        <p className="font-black text-2xl sm:text-3xl md:text-4xl pb-2 text-accent break-words">
                            {formatMoneyPt(totalEntradas, { decimals: "auto" })}
                        </p>
                        {variacaoEntradas !== 0 && (
                            <p className={`${variacaoEntradas > 0 ? 'text-green-600' : 'text-red-600'} pb-2 text-xs pl-4 relative`}>
                                <IoCaretUpOutline className="absolute left-0" /> {Math.abs(variacaoEntradas)}%
                                vs mês passado
                            </p>
                        )}
                    </NumberCard>
                    <NumberCard title="Despesas Mais Caras deste Mês" hint={HINTS.maisCaras}>
                        <div className={"grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-2 sm:gap-4"}>
                            {(despesasMaisCaras.length > 0 ? despesasMaisCaras : []).map((item, index) => {
                                return (
                                    <div
                                        key={index + 1}
                                        className="pt-0 pl-0 p-2 sm:p-4 fill-white"
                                    >
                                        <div className="bg-accent text-center text-white shadow-md p-2 sm:p-3">
                                            <p className="flex justify-center">
                                                {item.icon}
                                            </p>
                                            <p className="text-xs pt-2 break-words">
                                                {item.text}
                                            </p>
                                            <p className="font-black text-base sm:text-lg pb-2 break-words">
                                                {formatMoneyPt(item.value, { decimals: "auto" })}
                                            </p>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </NumberCard>

                    {/* "Navegar por objetivo" was a commented-out copy here (cards
    pointing at /em-breve). It is now the shared
    <NavigatePerObjective fixed={...} defaults={...} /> — one line
    to bring back if this dashboard ever wants it. */}

                </div>
            </div>
        </div>
    );
}
