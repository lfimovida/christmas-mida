import React from "react";
import { Link, router } from "@inertiajs/react";
import CardSingle from "@/Components/Dashboard/CardSingle";
import InfoTip from "@/Components/InfoTip";
import MonthYearSelector from "@/Components/Dashboard/MonthYearSelector";
import { FaArrowRight } from "react-icons/fa";

/**
 * «Fecho do mês» — PROPOSTA (LF-1376), só visível com Features::experimental().
 *
 * O ecrã segue a ordem em que o fecho é feito, e não a ordem em que os dados
 * existem na base: marcar os escriturados → gerar as comissões → recolher os
 * recibos → pagar → salários internos → dívida de cancelados. Cada cartão
 * atalha para o ecrã onde o trabalho se faz, e cada um explica no ⓘ que tabela
 * conta, com que filtro e em que período.
 *
 * Definições completas (e a verificação de cada número numa amostra de dev):
 * docs/dashboards/financeira.md.
 */

const MESES = [
    "janeiro", "fevereiro", "março", "abril", "maio", "junho",
    "julho", "agosto", "setembro", "outubro", "novembro", "dezembro",
];

const euros = (value) =>
    `${Number(value ?? 0).toLocaleString("pt-PT", {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })} €`;

/** Título de secção com o seu próprio ⓘ, como no painel de Cobranças. */
const SectionTitle = ({ title, hint, children }) => (
    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-4">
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
        {children}
    </div>
);

/** Atalho para o ecrã onde o trabalho daquele bloco se faz. */
const GoTo = ({ href, children }) =>
    href ? (
        <Link
            href={href}
            className="inline-flex items-center gap-1 text-xs sm:text-sm text-primary hover:text-accent whitespace-nowrap"
        >
            {children} <FaArrowRight size={11} />
        </Link>
    ) : null;

export default function FinancialClose({ resultados }) {
    const close = resultados?.close ?? {};
    const year = close.year ?? new Date().getFullYear();
    const month = close.month ?? new Date().getMonth() + 1;
    const queue = close.queue ?? {};
    const commissions = close.commissions ?? {};
    const deeds = close.deeds ?? {};
    const salaries = close.salaries ?? {};
    const debt = close.debt ?? {};

    const periodo = `${MESES[month - 1] ?? month} de ${year}`;

    const handleMonthChange = (novoMes, novoAno) => {
        router.get(
            route("dashboard.close"),
            { mes: novoMes, ano: novoAno },
            { preserveState: true, preserveScroll: true, only: ["resultados"] },
        );
    };

    return (
        <div className="bg-white rounded-2xl rounded-tr-none p-4 sm:p-6 md:p-8 lg:p-10 flex flex-col gap-8 sm:gap-10">
            {/* 1. Antes de gerar — a fila que tem de estar vazia */}
            <section>
                <SectionTitle
                    title="Antes de gerar"
                    hint="A fila de /financeira/escriturados: processos de crédito que a equipa já pôs em «Escriturado» mas a que ainda falta registar a escritura (número, data, montante e produtor). Enquanto estiverem aqui, a produção deles não existe para o motor de comissões. É uma fila e não um período — uma escritura por marcar de junho continua por marcar hoje —, por isso não tem filtro de data e não muda com o mês escolhido."
                >
                    <GoTo href={queue.route}>Marcar escriturados</GoTo>
                </SectionTitle>
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4">
                    <CardSingle
                        title="Escriturados por marcar"
                        value={queue.awaiting_registration ?? 0}
                        backgroundColor={
                            (queue.awaiting_registration ?? 0) > 0 ? "bg-accent/10" : "bg-primary-light"
                        }
                        hint="Propostas de financiamento na etapa «Escriturado» sem registo de escritura (sem linha em fundings). Sem período: é o estado da fila agora. Mesma definição do ecrã /financeira/escriturados, para os dois números serem sempre iguais. Gerar as comissões com esta fila por esvaziar deixa essa produção fora do fecho — o aviso dentro do próprio ecrã de gerar comissões é trabalho à parte (LF-1400) e não faz parte deste cartão."
                    />
                </div>
                {(queue.awaiting_registration ?? 0) > 0 && (
                    <p className="text-xs text-neutral-600 mt-3">
                        Há escrituras por registar. Marcá-las antes de gerar as comissões de{" "}
                        {periodo} evita ter de repetir o fecho.{" "}
                        <GoTo href={queue.generate_route}>Gerar comissões</GoTo>
                    </p>
                )}
            </section>

            {/* 2. O fecho do mês escolhido */}
            <section>
                <SectionTitle
                    title={`Fecho de ${periodo}`}
                    hint="Comissões da tabela commissions cujo ano/mês é o mês escolhido — o mês A QUE a comissão diz respeito, não o mês em que a geração correu (a geração acontece sempre no mês seguinte). Toda a empresa: a Financeira fecha para toda a gente, não há carteira a que limitar. O mês por defeito é o último que já tem comissões geradas, e não o mês corrente, porque antes do fecho o mês corrente está legitimamente a zeros."
                >
                    <div className="flex items-center gap-2">
                        <span className="text-xs text-neutral-600 whitespace-nowrap">Mês do fecho</span>
                        <MonthYearSelector
                            initialMonth={month}
                            initialYear={year}
                            onMonthYearSelect={handleMonthChange}
                        />
                    </div>
                </SectionTitle>
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-3 sm:gap-4">
                    <CardSingle
                        title="Comissões geradas"
                        value={commissions.generated ?? 0}
                        hint="Quantas comissões a geração produziu para o mês escolhido (uma por pessoa com produção). Tabela commissions, filtrada por year/month = mês escolhido. Zero significa que o fecho desse mês ainda não correu."
                    />
                    <CardSingle
                        title="Total líquido"
                        value={euros(commissions.net_amount)}
                        hint="Soma do líquido dessas comissões (commissions.net_amount) mais os acertos manuais lançados sobre elas (commission_adjustments). É o mesmo «Total Líquido» que a lista /comissoes/financeira e o recibo em PDF mostram, para os três números nunca discordarem. Período: o mês escolhido."
                    />
                    <CardSingle
                        title="Sem recibo"
                        value={commissions.without_receipt ?? 0}
                        backgroundColor={(commissions.without_receipt ?? 0) > 0 ? "bg-accent/10" : "bg-primary-light"}
                        hint="Comissões do mês escolhido a que ainda não foi anexado recibo (sem linha em commission_receipts). É o que falta pedir às pessoas antes de pagar. Conta comissões, não linhas de apólice."
                    />
                    <CardSingle
                        title="Por pagar"
                        value={commissions.unpaid ?? 0}
                        hint="Comissões do mês escolhido cujo estado ainda não é «Paga» — inclui «Pendente de Recibo» e «Pendente de Pagamento», exatamente como o filtro «Não Pagas» da lista /comissoes/financeira. Período: o mês escolhido."
                    />
                    <CardSingle
                        title="Valor por pagar"
                        value={euros(commissions.unpaid_amount)}
                        hint="O líquido (commissions.net_amount) apenas das comissões por pagar do mês escolhido. Não inclui os acertos manuais, ao contrário do «Total líquido» — é a soma dos valores em dívida tal como estão gravados."
                    />
                    <CardSingle
                        title="Pagas"
                        value={commissions.paid ?? 0}
                        hint="Comissões do mês escolhido já marcadas como «Paga». Pagas + Por pagar = Comissões geradas, sempre. Período: o mês escolhido."
                    />
                </div>
                <div className="mt-3">
                    <GoTo href={commissions.route}>Abrir a lista de comissões</GoTo>
                </div>
            </section>

            {/* 3. A produção de crédito que entra no fecho */}
            <section>
                <SectionTitle
                    title={`Escrituras registadas em ${periodo}`}
                    hint="Escrituras que a Direção Financeira registou com data de escritura dentro do mês escolhido (fundings, por deed_date). É a mesma data que alimenta o gráfico de produção e o contador «Efetuadas» do consultor. Uma escritura ainda por marcar não conta aqui — conta na fila lá em cima."
                />
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4">
                    <CardSingle
                        title="Escrituras do mês"
                        value={deeds.count ?? 0}
                        hint="Número de escrituras com data de escritura no mês escolhido (fundings.deed_date). Pode não coincidir com o mês em que a comissão as paga: ao registar, a Financeira pode escolher outro mês de comissão."
                    />
                    <CardSingle
                        title="Valor escriturado"
                        value={euros(deeds.amount)}
                        hint="Soma dos montantes dessas escrituras (fundings.deed_amount) no mês escolhido. É capital financiado, não receita da L&F."
                    />
                </div>
            </section>

            {/* 4. Pagamentos internos e dívida */}
            <section>
                <SectionTitle
                    title="Internos e dívida"
                    hint="Os dois números que não vêm das comissões: os salários dos internos, pagos em /pagamentos/interno, e a dívida de cancelados, o saldo que cada pessoa tem em aberto por apólices canceladas."
                >
                    <GoTo href={salaries.route}>Pagamentos internos</GoTo>
                </SectionTitle>
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4">
                    <CardSingle
                        title="Salários internos"
                        value={euros(salaries.amount)}
                        hint="Soma dos salários registados para o mês escolhido (salary_payments, por year/month), independentemente de já estarem marcados como pagos. Conta só os internos, que são os únicos com salário no sistema."
                    />
                    <CardSingle
                        title="Salários lançados"
                        value={salaries.count ?? 0}
                        hint="Quantos lançamentos de salário existem para o mês escolhido (salary_payments). Zero significa que ainda não foram lançados nesse mês — não que ninguém receba."
                    />
                    <CardSingle
                        title="Dívida de cancelados"
                        value={euros(debt.amount)}
                        hint="Soma dos saldos em aberto do livro de dívida de cancelados: por pessoa, o balance_after do último lançamento, contado só quando é positivo — a mesma regra do ecrã /comissoes/divida-cancelados. Não é a soma dos lançamentos e não tem período: um saldo é um valor a esta data."
                    />
                    <CardSingle
                        title="Pessoas com dívida"
                        value={debt.people ?? 0}
                        hint="Quantas pessoas têm saldo de dívida de cancelados acima de zero neste momento. Sem período, pela mesma razão do cartão ao lado."
                    />
                </div>
            </section>
        </div>
    );
}
