import React from "react";
import { IoCaretDownOutline, IoCaretUpOutline } from "react-icons/io5";
import RankingTeam from "./RankingTeam";
import CampanhaSelect from "./CampanhaSelect";
import PolicyStatusCounter from "./PolicyStatusCounter";
import { IoIosCheckmarkCircle } from "react-icons/io";
import { MdCancel } from "react-icons/md";
import { TbClockHour9Filled } from "react-icons/tb";
import WeeklyDoughnutChart from "../WeeklyDoughnutChart";
import { Doughnut } from "react-chartjs-2";
import InfoTip from "@/Components/InfoTip";

/**
 * LF-1376 — o que cada número deste separador conta, lido no código
 * (DashboardController::payments). Vários não contam o que o título sugere;
 * o ⓘ diz o que contam mesmo. As definições e a verificação numa amostra de
 * dev estão em docs/dashboards/financeira.md.
 *
 * Todo o separador é da empresa inteira e do MÊS CORRENTE, sem seletor de
 * data — o que significa que, antes de o fecho do mês correr (a geração de um
 * mês acontece no mês seguinte), a coluna da esquerda está legitimamente a
 * zeros.
 */
const HINTS = {
    totalGastos:
        "Comissões do mês corrente (soma de commission_policies.total_commission das comissões com ano/mês = este mês) mais os salários internos lançados para o mês corrente. Não inclui despesas de funcionamento — renda, luz, água, contabilidade e afins não existem no sistema. A percentagem compara com o mês passado.",
    ultimoMes:
        "O mesmo total — comissões mais salários internos — para o mês anterior. A percentagem por baixo compara o mês anterior com o mês antes desse.",
    objetivoMensal:
        "ATENÇÃO: não é uma meta definida pela L&F. É o total do mês passado somado de 10%, um valor de exemplo deixado no código quando o ecrã foi feito. Não existe nenhuma meta de gastos configurável na aplicação (as metas de commission_settings são de produção, não de custo). A percentagem compara o mês corrente com esse valor calculado.",
    grupoInterno:
        "Apesar do título e do atalho «Mais >>» apontarem para os pagamentos internos, estes três contadores contam RECIBOS DE CLIENTE importados da Real Vida (policy_payments), no mês corrente: pagos pela data de pagamento, em falta e em processo de anulação pela data de vencimento. Não têm relação com os salários dos internos. Ver perguntas de produto em docs/dashboards/financeira.md.",
    comissoes:
        "Linhas de comissão (commission_policies) das comissões do mês corrente, por estado da comissão a que pertencem: «Paga», «Pendente de Pagamento» e «Pendente de Recibo». Conta linhas de apólice, não pessoas — uma pessoa com 60 apólices conta 60 vezes. O «Mais >>» abre a lista de comissões, que conta pessoas.",
    carteiras:
        "O mesmo que o bloco acima, limitado às linhas de carteira (tipos WP, carteira pessoal, e WT, carteira de equipa). Mês corrente, por estado da comissão. Na base de dev não existe nenhuma linha WT.",
    vouchers:
        "Não são vouchers: é o ranking das pessoas por valor de comissão paga no mês corrente (soma de total_commission das linhas das comissões já marcadas como pagas). O seletor de campanha ao lado não filtra nada — não há campanhas no sistema.",
    lucros:
        "Três valores do mês corrente: «Receitas» é a soma do prémio total dos recibos de cliente pagos na Real Vida (policy_payments.premium_total), «Despesas» é o total de gastos do cartão da esquerda e «Lucro Líquido» é a diferença. O prémio do cliente não é receita da L&F — a L&F recebe a comissão sobre ele (policy_payments.commission_amount, cerca de um quarto do prémio na base de dev), pelo que o lucro assim calculado está muito acima do real. Ver perguntas de produto.",
};

/** Título de bloco com o seu ⓘ. */
const BlockTitle = ({ title, hint }) => (
    <span className="text-primary font-black text-lg sm:text-xl">
        {title}
        <InfoTip
            label={`Como funciona "${title}"`}
            className="ml-1 align-middle text-neutral-400 hover:text-accent transition-colors"
            contentClassName="text-left font-normal"
        >
            {hint}
        </InfoTip>
    </span>
);

/** Cartão grande da coluna da esquerda, com ⓘ e marcador para o teste. */
const BigCard = ({ title, hint, children }) => (
    <div className={"bg-white p-4 sm:p-6"} data-dashboard-card={title}>
        <p className="text-primary text-base sm:text-lg font-bold">
            <b>{title}</b>
            <InfoTip
                label={`O que conta em "${title}"`}
                className="ml-1 align-middle text-neutral-400 hover:text-accent transition-colors"
                contentClassName="text-left font-normal"
            >
                {hint}
            </InfoTip>
        </p>
        {children}
    </div>
);

export default function PaymentsDashboard({ resultados }) {
    // Get payment totals
    const totalGastos = resultados?.payments?.totalGastos ?? 0;
    const ultimoMes = resultados?.payments?.ultimoMes ?? 0;
    const objetivoMensal = resultados?.payments?.objetivoMensal ?? 0;
    const variacaoGastos = resultados?.payments?.variacaoGastos ?? 0;
    const variacaoUltimoMes = resultados?.payments?.variacaoUltimoMes ?? 0;
    const variacaoObjetivo = resultados?.payments?.variacaoObjetivo ?? 0;
    
    // Get policy counts
    const pagamentosGrupoInterno = resultados?.payments?.grupoInterno || {};
    const pagamentosComissoes = resultados?.payments?.comissoes || {};
    const pagamentosCarteiras = resultados?.payments?.carteiras || {};
    
    // Get profit/loss data
    const lucros = resultados?.payments?.lucros || {
        labels: [],
        values: [],
        valueMax: 0,
        colors: {
            titleColor: "#222",
            primary: "#00a4df",
            secondary: "#F9F9F9",
            red: "#B91C1C",
        },
    };
    
    // Get ranking data
    const vouchersEntregues = resultados?.payments?.vouchersEntregues || [];

    return (
        <section className="flex flex-col xl:flex-row gap-4 sm:gap-6">
            <div
                className={
                    "w-full xl:w-1/4 justify-between flex flex-col text-center xl:pr-4 gap-4 sm:gap-6"
                }
            >
                <BigCard title="Total de Gastos" hint={HINTS.totalGastos}>
                    <p className="text-black text-base sm:text-lg m-2 break-words">{totalGastos.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}€</p>
                    {variacaoGastos !== 0 && (
                        <p className={`${variacaoGastos > 0 ? 'text-green-600' : 'text-red-600'} text-xs`}>
                            {/* LF-1376 — a seta era sempre para cima, mesmo
                                com a cor a dizer «desceu». Segue a variação,
                                como o cartão do meio já fazia. */}
                            {variacaoGastos > 0 ? <IoCaretUpOutline className="inline" /> : <IoCaretDownOutline className="inline" />} {Math.abs(variacaoGastos)}% vs mês
                            passado
                        </p>
                    )}
                </BigCard>
                <BigCard title="Último mês" hint={HINTS.ultimoMes}>
                    <p className="text-black text-base sm:text-lg m-2 break-words">{ultimoMes.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}€</p>
                    {variacaoUltimoMes !== 0 && (
                        <p className={`${variacaoUltimoMes > 0 ? 'text-green-600' : 'text-red-600'} text-xs`}>
                            {variacaoUltimoMes > 0 ? <IoCaretUpOutline className="inline" /> : <IoCaretDownOutline className="inline" />} {Math.abs(variacaoUltimoMes)}% vs o mês
                            anterior a esse
                        </p>
                    )}
                </BigCard>
                <BigCard title="Objetivo Mensal" hint={HINTS.objetivoMensal}>
                    <p className="text-black text-base sm:text-lg m-2 break-words">{objetivoMensal.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}€</p>
                    {variacaoObjetivo !== 0 && (
                        <p className={`${variacaoObjetivo > 0 ? 'text-green-600' : 'text-red-600'} text-xs`}>
                            {variacaoObjetivo > 0 ? <IoCaretUpOutline className="inline" /> : <IoCaretDownOutline className="inline" />} {Math.abs(variacaoObjetivo)}% vs o
                            valor calculado
                        </p>
                    )}
                </BigCard>
            </div>
            <div className={"w-full xl:w-3/4 bg-white p-4 sm:p-6"}>
                <div className="flex flex-col xl:flex-row gap-6 sm:gap-8">
                    <div className={"w-full xl:w-1/2 xl:pr-4"}>
                        <div>
                            <BlockTitle title="Pagamentos Grupo Interno" hint={HINTS.grupoInterno} />
                        </div>
                        <div className="mt-5 mb-6 sm:mb-8 grid grid-cols-1 sm:grid-cols-3 gap-3 sm:gap-x-5">
                            <PolicyStatusCounter
                                status="Aprovadas"
                                numberOfPolicies={pagamentosGrupoInterno.aprovadas ?? 0}
                                hint={HINTS.grupoInterno}
                                plusHyperLinkRoute={route("payments.internal")}
                                Icon={
                                    <IoIosCheckmarkCircle
                                        size="20"
                                        color="#39B54A"
                                    />
                                }
                            />
                            <PolicyStatusCounter
                                status="Em falta"
                                numberOfPolicies={pagamentosGrupoInterno.emFalta ?? 0}
                                hint={HINTS.grupoInterno}
                                plusHyperLinkRoute={route("payments.internal")}
                                Icon={<MdCancel size="20" color="#B91C1C" />}
                            />
                            <PolicyStatusCounter
                                status="Pendentes"
                                numberOfPolicies={pagamentosGrupoInterno.pendentes ?? 0}
                                hint={HINTS.grupoInterno}
                                plusHyperLinkRoute={route("payments.internal")}
                                Icon={
                                    <TbClockHour9Filled
                                        size="20"
                                        color="#FCEE21"
                                    />
                                }
                            />
                        </div>
                        <div>
                            <BlockTitle title="Pagamentos de Comissões" hint={HINTS.comissoes} />
                        </div>
                        <div className="mt-5 mb-6 sm:mb-8 grid grid-cols-1 sm:grid-cols-3 gap-3 sm:gap-x-5">
                            <PolicyStatusCounter
                                status="Aprovadas"
                                numberOfPolicies={pagamentosComissoes.aprovadas ?? 0}
                                hint={HINTS.comissoes}
                                plusHyperLinkRoute={route("commissions.financial")}
                                Icon={
                                    <IoIosCheckmarkCircle
                                        size="20"
                                        color="#39B54A"
                                    />
                                }
                            />
                            <PolicyStatusCounter
                                status="Em falta"
                                numberOfPolicies={pagamentosComissoes.emFalta ?? 0}
                                hint={HINTS.comissoes}
                                plusHyperLinkRoute={route("commissions.financial")}
                                Icon={<MdCancel size="20" color="#B91C1C" />}
                            />
                            <PolicyStatusCounter
                                status="Pendentes"
                                numberOfPolicies={pagamentosComissoes.pendentes ?? 0}
                                hint={HINTS.comissoes}
                                plusHyperLinkRoute={route("commissions.financial")}
                                Icon={
                                    <TbClockHour9Filled
                                        size="20"
                                        color="#FCEE21"
                                    />
                                }
                            />
                        </div>
                        <div>
                            <BlockTitle title="Pagamentos de Carteiras" hint={HINTS.carteiras} />
                        </div>
                        <div className="mt-5 mb-6 sm:mb-8 grid grid-cols-1 sm:grid-cols-3 gap-3 sm:gap-x-5">
                            <PolicyStatusCounter
                                status="Aprovadas"
                                numberOfPolicies={pagamentosCarteiras.aprovadas ?? 0}
                                hint={HINTS.carteiras}
                                plusHyperLinkRoute={route("policies")}
                                Icon={
                                    <IoIosCheckmarkCircle
                                        size="20"
                                        color="#39B54A"
                                    />
                                }
                            />
                            <PolicyStatusCounter
                                status="Em falta"
                                numberOfPolicies={pagamentosCarteiras.emFalta ?? 0}
                                hint={HINTS.carteiras}
                                plusHyperLinkRoute={route("policies")}
                                Icon={<MdCancel size="20" color="#B91C1C" />}
                            />
                            <PolicyStatusCounter
                                status="Pendentes"
                                numberOfPolicies={pagamentosCarteiras.pendentes ?? 0}
                                hint={HINTS.carteiras}
                                plusHyperLinkRoute={route("policies")}
                                Icon={
                                    <TbClockHour9Filled
                                        size="20"
                                        color="#FCEE21"
                                    />
                                }
                            />
                        </div>
                    </div>
                    <div className={"w-full xl:w-1/2 xl:pl-4"}>
                        <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                            <BlockTitle title="Vouchers Entregues" hint={HINTS.vouchers} />
                            <CampanhaSelect />
                        </div>
                        <div
                            className="h-56 sm:h-64 mt-4 pr-2 overflow-y-scroll"
                            style={{
                                scrollbarColor: "rgb(0 164 223) #FFF",
                                scrollbarWidth: "thin",
                            }}
                        >
                            <RankingTeam
                                itens={vouchersEntregues.length > 0 ? vouchersEntregues : []}
                            />
                        </div>

                        <div className="mb-4 mt-4">
                            <BlockTitle title="Lucros e Prejuízos" hint={HINTS.lucros} />
                        </div>
                        <div className="flex flex-wrap sm:flex-nowrap justify-center sm:justify-around gap-4 sm:gap-2">
                            {lucros.values && lucros.values.length > 0 ? lucros.values.map((value, index) => (
                                <div
                                    key={index}
                                    className="text-center flex-shrink-0 min-w-[70px] sm:min-w-[80px] max-w-[90px] sm:max-w-[100px]"
                                >
                                    <p className="mb-2 text-xs whitespace-nowrap">
                                        {lucros.labels[index]}
                                    </p>
                                    <div className="relative w-full aspect-square max-w-[80px] sm:max-w-[90px] mx-auto">
                                        <Doughnut
                                            data={{
                                                datasets: [
                                                    {
                                                        // Math.abs nos dois
                                                        // segmentos: um valor
                                                        // negativo (prejuízo)
                                                        // dava um arco com
                                                        // comprimento negativo
                                                        // e o donut desenhava
                                                        // ao contrário.
                                                        data: [
                                                            Math.abs(value),
                                                            Math.max(
                                                                Math.abs(lucros.valueMax) -
                                                                    Math.abs(value),
                                                                0,
                                                            ),
                                                        ],
                                                        backgroundColor: [
                                                            value > 0
                                                                ? lucros.colors
                                                                      .primary
                                                                : lucros.colors.red,
                                                            lucros.colors.secondary,
                                                        ],
                                                        borderWidth: 0,
                                                    },
                                                ],
                                            }}
                                            options={{
                                                cutout: "80%",
                                                plugins: {
                                                    tooltip: { enabled: false },
                                                    legend: { display: false },
                                                },
                                                maintainAspectRatio: true,
                                                responsive: true,
                                            }}
                                        />
                                        <div className="absolute inset-0 flex items-center justify-center">
                                            <span className="text-xs sm:text-sm font-bold" style={{
                                                color:
                                                    value > 0
                                                        ? lucros.colors.primary
                                                        : lucros.colors.red,
                                            }}>
                                                {/* LF-1376 — era
                                                    `(value > 9 ? "+" : "-") + value`:
                                                    um sinal decidido por o
                                                    valor passar de 9, sem
                                                    separador de milhares nem
                                                    €, e um negativo saía com
                                                    dois sinais ("--123"). */}
                                                {`${value < 0 ? "−" : "+"}${Math.abs(value).toLocaleString("pt-PT", { maximumFractionDigits: 0 })} €`}
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            )) : null}
                        </div>
                    </div>
                </div>
                {/* Navegar por Objetivo */}
                {/* "Navegar por objetivo" was a commented-out copy here (cards
    pointing at /em-breve). It is now the shared
    <NavigatePerObjective fixed={...} defaults={...} /> — one line
    to bring back if this dashboard ever wants it. */}

            </div>
        </section>
    );
}
