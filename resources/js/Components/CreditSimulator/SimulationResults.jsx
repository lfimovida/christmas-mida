import { useMemo, useState } from "react";
import {
    SIM_EXPENSE_ROWS,
    SIM_VIEWS,
    simBuildView,
    simScenarioFromBackend,
    simScenarioLabels,
} from "@/lib/simulationMap";
import { formatEuros } from "@/lib/realEstateProcess";

// LF-264 — tabelas de resultados do simulador de crédito, partilhadas entre a
// página pública e a interna. Renderiza os cenários EXATAMENTE com a
// biblioteca do Mapa de Simulações (simulationMap.js): separadores por
// cenário, vistas 1º Mês / Mensal / Anual / Até-ao-fim, totais e a ressalva
// D2 — os números são os mesmos que a GC veria num mapa.
//
// Diferenças deliberadas face ao mapa da GC:
//  - a linha "Multirriscos" é escondida (o simulador genérico não conhece o
//    imóvel; dizemo-lo em nota em vez de mostrar 0,00€);
//  - e a linha "Valor de Aquisição" também, quando não foi indicado — o caso
//    normal de uma transferência de crédito;
//  - com a cotação do seguro de vida em baixo, a linha mostra
//    "indicativo indisponível" em vez de 0,00€. O seguro é cotado POR CENÁRIO
//    (as quatro TAN são diferentes), por isso a falta é avaliada no cenário
//    ativo e não só na flag global — senão um cenário sem prémio mostrava
//    0,00€ enquanto os outros mostravam o valor.
const SEGURO_VIDA_LABEL = "Seguro de Vida";
const MULTIRRISCOS_LABEL = "Multirriscos";
const VALOR_AQUISICAO_LABEL = "Valor de Aquisição";

// LF-100280 — a linha dos impostos chama-se «Impostos de escritura (IMT + Selo)»
// na biblioteca partilhada, e nas vistas "1º Mês" e "Até fim do empréstimo" é
// isso que o cliente lê. Numa transferência não entrou IMT nenhum: o rótulo
// nomeia um imposto que não está no número ao lado dele.
//
// O rótulo é LIDO da biblioteca em vez de reescrito aqui, para que renomear a
// linha lá não faça esta substituição deixar de encontrar nada em silêncio. E a
// correção fica NESTE componente, que já reescreve e filtra linhas (esconde a
// Multirriscos e a Valor de Aquisição): o mapa da Gestora e o PDF continuam com
// o rótulo deles, onde está certo — são sempre aquisições com FINE.
const IMPOSTOS_ESCRITURA_LABEL = SIM_EXPENSE_ROWS.find((r) => r.key === "impostosEscritura")?.label ?? "";
const IMPOSTOS_ESCRITURA_SEM_COMPRA = "Impostos de escritura (Selo do crédito)";

/**
 * LF-100280 — o rótulo da linha dos impostos, para o cenário que está à frente.
 *
 * Exportada porque é a única forma de a testar: a linha dos custos únicos só
 * aparece nas vistas "1º Mês" e "Até fim do empréstimo", e trocar de vista é um
 * clique — `renderToStaticMarkup` não clica. Foi exatamente por a vista por
 * defeito não a mostrar que este terceiro sítio escapou à primeira leitura.
 *
 * O `startsWith` é preciso porque a vista "Até fim do empréstimo" acrescenta
 * « (uma vez, na escritura)» ao rótulo da biblioteca.
 */
export function simulatorExpenseRowLabel(label, acquisitionTaxesIncluded) {
    if (acquisitionTaxesIncluded || !IMPOSTOS_ESCRITURA_LABEL || typeof label !== "string") return label;

    return label.startsWith(IMPOSTOS_ESCRITURA_LABEL)
        ? label.replace(IMPOSTOS_ESCRITURA_LABEL, IMPOSTOS_ESCRITURA_SEM_COMPRA)
        : label;
}

// LF-100420 — os totais que esta página PODE mostrar, e o que lhes falta.
//
// O Multirriscos nunca é pedido nem cotado aqui (o simulador não conhece o
// imóvel), e pela regra do Mapa «branco ≠ 0» qualquer total que o inclua sai
// suprimido: «Despesas Totais», «Despesas recorrentes» e «Custo total da
// operação» ficavam SEMPRE vazios, e com o custo total ligado no backoffice
// aparecia uma linha escura sem valor em todas as simulações.
//
// Pôr o Multirriscos a 0 resolvia o vazio subestimando o custo em silêncio.
// Em vez disso o total passa a ser calculado SEM essas linhas e o rótulo diz
// quais ficaram de fora («Custo total da operação (sem multirriscos)») — a
// nota do rodapé já diz porquê. O mesmo para o Seguro de Vida quando a cotação
// falha: a nota abaixo da tabela sempre prometeu «os totais apresentados não
// incluem o seguro de vida», e agora é verdade em vez de o total desaparecer.
//
// Se mesmo assim um total não for calculável (ex.: sem prazo), a linha não se
// desenha: um total vazio lê-se como uma avaria, nunca como «não se sabe».
const EXCLUDED_TOTAL_NAMES = { multirriscos: "multirriscos", seguroVida: "seguro de vida" };

// Aquisição sem valor de aquisição (o campo é opcional): os impostos de
// escritura são só o Selo do crédito, e o IMT e o Selo da compra — devidos —
// não estão em total nenhum. O total que os inclui di-lo também no rótulo.
export const SEM_IMPOSTOS_DA_COMPRA = "IMT e Imposto do Selo da compra";

export function simulatorTotalsExclusions(lifeMissing) {
    return lifeMissing ? ["seguroVida", "multirriscos"] : ["multirriscos"];
}

/**
 * «Custo total da operação» → «Custo total da operação (sem multirriscos)».
 * `extraMissing` — o que falta ao total por outra via que não uma linha
 * excluída (ex.: SEM_IMPOSTOS_DA_COMPRA).
 */
export function simulatorTotalRowLabel(label, excludedLabels = [], extraMissing = []) {
    const names = [
        ...SIM_EXPENSE_ROWS.filter((r) => excludedLabels.includes(r.label)).map(
            (r) => EXCLUDED_TOTAL_NAMES[r.key] ?? r.label.toLowerCase()
        ),
        ...extraMissing,
    ];
    if (names.length === 0) return label;
    const sem = `sem ${names.join(" nem ")}`;
    // «Despesas recorrentes (período completo)» não leva um segundo parêntese.
    return label.endsWith(")") ? `${label.slice(0, -1)}, ${sem})` : `${label} (${sem})`;
}

// LF-100420 — a linha da prestação chama-se «Mensalidade (período inicial)»,
// e nas vistas Anual e Até fim o número ao lado dela é a mensalidade × 12 e
// × 12 × prazo (296 434,80 € num crédito de 180 000 €). O rótulo tem de
// nomear o número que está ao lado. Fica NESTE componente, como o rótulo dos
// impostos acima: o Mapa da GC, o PDF e a Escolha do Banco não mudam.
const PRESTACAO_LABEL = SIM_EXPENSE_ROWS.find((r) => r.key === "prestacao")?.label ?? "";
const PRESTACAO_VIEW_LABELS = {
    anual: "Soma das mensalidades de um ano (ao valor do período inicial)",
    final: "Soma das mensalidades até ao fim do prazo (ao valor do período inicial)",
};

export function simulatorPrestacaoRowLabel(label, viewKey) {
    return label === PRESTACAO_LABEL && PRESTACAO_VIEW_LABELS[viewKey] ? PRESTACAO_VIEW_LABELS[viewKey] : label;
}

// LF-100420 — o dinheiro da tabela com a MESMA grafia do resumo da página
// («200 000,00 €»), e não «200000,00€» do formatador do Mapa (esse texto é o
// que o editor da GC grava nas células, por isso não muda lá).
const fmtMoneyPt = (n) => formatEuros(n, "");

/**
 * Uma linha rótulo/valor. No telemóvel empilha (rótulo por cima, valor por
 * baixo, os dois à largura toda); a partir de `sm` fica lado a lado, 2/3 + 1/3.
 * Era uma <table> com `min-w-[420px]` dentro de um `overflow-x-auto`: a 390 px
 * a coluna dos valores ficava fora do ecrã e o cliente via rótulos ao lado de
 * caixas vazias, sem nada que dissesse que a tabela deslizava (LF-100420).
 */
function ResultRow({ label, value, labelClassName, valueClassName, valueTestId }) {
    return (
        <div data-testid="sim-row" className="grid grid-cols-1 sm:grid-cols-3 gap-1 sm:gap-1.5">
            <dt className={`sm:col-span-2 rounded-lg px-4 py-2 text-sm break-words ${labelClassName}`}>{label}</dt>
            <dd
                data-testid={valueTestId}
                className={`rounded-lg px-4 py-2 text-sm text-left sm:text-right break-words ${valueClassName}`}
            >
                {value}
            </dd>
        </div>
    );
}

const LABEL_PLAIN = "bg-secondary font-medium text-neutral-900";
const LABEL_BOLD = "bg-secondary font-bold text-neutral-900";
const VALUE_PLAIN = "bg-white border border-neutral-200 text-neutral-900";

// LF-264 (A3) — a vista "Até fim do empréstimo" é a que traz a linha "Custo
// total da operação". Escondê-la na página pública é uma decisão de produto
// (Francisco, 29/08), configurável no backoffice; o simulador interno mostra-a
// sempre.
const TOTAL_COST_VIEW = "final";

// TAEG em percentagem PT. O valor JÁ vem arredondado à décima do servidor,
// como manda o Anexo I do DL 74-A/2017 — isto só o formata (o `toFixed(1)`
// garante "4,0%" e não "4%"). M-C: o servidor arredondava a duas casas e este
// `toFixed(1)` arredondava outra vez, e o arredondamento duplo divergia da lei
// (4,1466% → a lei diz 4,1%, saía 4,2%). Agora arredonda-se uma só vez, no
// cálculo; não voltar a mexer numa das duas pontas sem olhar para a outra.
const fmtTaeg = (value) =>
    typeof value === "number" && isFinite(value)
        ? `${value.toFixed(1).replace(".", ",")}%`
        : null;

export default function SimulationResults({
    scenarios = [],
    insuranceUnavailable = false,
    copyButton = false,
    display = {},
    // Vista aberta ao entrar. As páginas não o passam; existe para os testes
    // poderem desenhar as vistas que só se abrem com um clique.
    initialView = "mensal",
}) {
    const {
        taegEnabled = true,
        taegIncludes = [],
        exemploRepresentativo = "",
        showTotalCost = true,
        imtConfirmed = false,
        imtConfirmedAt = null,
    } = display || {};

    const views = useMemo(
        () => (showTotalCost ? SIM_VIEWS : SIM_VIEWS.filter((v) => v.key !== TOTAL_COST_VIEW)),
        [showTotalCost]
    );

    const [scenarioIdx, setScenarioIdx] = useState(0);
    const [view, setView] = useState(initialView);
    const [copied, setCopied] = useState(false);

    const mapped = useMemo(
        () => scenarios.map((sc) => simScenarioFromBackend(sc, sc.banks?.[0]?.loan_amount || "")),
        [scenarios]
    );
    const labels = useMemo(() => simScenarioLabels(mapped), [mapped]);

    const scenario = mapped[scenarioIdx];
    // Com a vista escondida, nunca a construímos — nem que o estado a tenha
    // guardada de antes de a definição mudar.
    const safeView = views.some((v) => v.key === view) ? view : "mensal";

    const lifeMissing =
        insuranceUnavailable || !String(scenarios[scenarioIdx]?.banks?.[0]?.seguro_vida ?? "").trim();

    const table = useMemo(
        () =>
            scenario
                ? simBuildView(scenario, safeView, {
                      excludeFromTotals: simulatorTotalsExclusions(lifeMissing),
                      formatMoney: fmtMoneyPt,
                  })
                : null,
        [scenario, safeView, lifeMissing]
    );

    // LF-14 — taxa de esforço deste cenário (só existe no simulador interno,
    // onde se pede rendimento). Acima do limite mostra-se na mesma, a vermelho.
    const effortRate = scenarios[scenarioIdx]?.taxa_esforco ?? null;
    const effortExceeds = scenarios[scenarioIdx]?.taxa_esforco_excede === true;
    const effortLimit = scenarios[scenarioIdx]?.taxa_esforco_limite ?? 45;
    // LF-100235 — o texto da percentagem vem JÁ ESCRITO do servidor
    // (CreditSimulatorService::effortRateLabel): é lá que está o corte acima de
    // 1 000%, sem o qual um rendimento de 0,01 € produzia «9156700,0%», que só
    // se lê como uma avaria. O fallback mantém o comportamento antigo se a
    // chave faltar (sessão aberta antes do deploy).
    const effortLabel =
        scenarios[scenarioIdx]?.taxa_esforco_label ??
        (effortRate !== null ? `${Number(effortRate).toFixed(1).replace(".", ",")}%` : null);
    // Rendimento escrito a 0: sem taxa de esforço, mas com a razão à vista
    // (antes a linha desaparecia em silêncio).
    const effortNote = scenarios[scenarioIdx]?.taxa_esforco_nota ?? null;

    // LF-100280 — o IMT e o Selo da aquisição entraram MESMO nos impostos de
    // escritura deste cenário? Numa transferência ou medida 100% não há compra
    // a tributar e sobra só o Selo do crédito. É por cenário, como o prémio do
    // seguro e a taxa de esforço, e vem do servidor: a página não deduz nada do
    // tipo de financiamento, lê o que entrou na conta.
    //
    // O default é `true` porque é assim que a página se comportou sempre, e
    // porque avisar a mais sobre um imposto que existe é inofensivo enquanto
    // avisar sobre um que não existe é o defeito. Na prática a chave está
    // sempre lá: os dois simuladores recalculam os cenários a cada pedido.
    const acquisitionTaxesIncluded = scenarios[scenarioIdx]?.impostos_aquisicao_incluidos !== false;

    // LF-100280 (revisão do #349) — e PORQUÊ não entraram, quando não entraram.
    //
    // Sem o motivo, a página dizia «não há compra de imóvel a tributar» a duas
    // situações opostas: a transferência (onde é verdade) e a AQUISIÇÃO sem
    // valor de aquisição, onde é falso — o campo é opcional, a compra existe e o
    // imposto é devido. Esse cliente perdia a ressalva do IMT e ainda ouvia uma
    // negação da obrigação fiscal dele, um ecrã depois de o formulário lhe dizer
    // «Aquisição: inclui IMT e Imposto do Selo da compra».
    //
    // O motivo TEM de vir do servidor: aqui, uma transferência e uma aquisição
    // sem valor são indistinguíveis — as duas deixam o campo vazio, e é por isso
    // que o `acquisitionMissing` que já existe neste ficheiro não serve.
    const noAcquisitionTaxesReason = scenarios[scenarioIdx]?.impostos_aquisicao_motivo ?? null;

    // Sem motivo declarado não se afirma nada sobre a compra: fica a ressalva
    // completa do IMT, que é sempre verdadeira para quem compra. Avisar a mais
    // sobre um imposto que existe é inofensivo; negar um que existe não é.
    const noPurchaseToTax = !acquisitionTaxesIncluded && noAcquisitionTaxesReason === "sem_compra";
    const acquisitionValueMissing = !acquisitionTaxesIncluded && noAcquisitionTaxesReason === "sem_valor";
    const fullPurchaseTaxCaveat = !noPurchaseToTax && !acquisitionValueMissing;

    const taeg = fmtTaeg(scenarios[scenarioIdx]?.taeg);
    // M-D — quando não há TAEG, o servidor explica porquê; a linha deixa de
    // desaparecer em silêncio.
    const taegNote = scenarios[scenarioIdx]?.taeg_note || null;
    // M-A — a frase "a TAEG inclui …" descreve o que entrou no cálculo DESTE
    // cenário (o seguro de vida é cotado por cenário e pode faltar em uns e não
    // noutros). `taegIncludes` da configuração é só o recurso para cenários
    // antigos que não tragam a lista.
    const scenarioIncludes = scenarios[scenarioIdx]?.taeg_includes || taegIncludes;

    if (!table) return null;

    const displayValue = (row, value) => {
        if (lifeMissing && row.label === SEGURO_VIDA_LABEL) {
            return "indicativo indisponível";
        }
        return value;
    };
    // Numa transferência de crédito não se pede valor de aquisição — a própria
    // página convida a deixá-lo vazio ("deixe vazio numa transferência"). O
    // servidor manda "" como deve, mas o formatador do Mapa transforma "" em
    // "0,00€", e uma linha a dizer que o imóvel vale zero euros é pior do que
    // linha nenhuma. Mesmo tratamento do Multirriscos: sem valor, sem linha.
    // (Corrige-se aqui e não em simulationMap.js de propósito: esse ficheiro é
    // partilhado com o Mapa de Simulações da GC, onde a célula é editável e o
    // "0,00€" é o ponto de partida esperado.)
    const acquisitionMissing = !String(scenarios[scenarioIdx]?.banks?.[0]?.valor_aquisicao ?? "").trim();
    const expenseRows = table.expenseRows
        .filter(
            (row) =>
                row.label !== MULTIRRISCOS_LABEL &&
                !(acquisitionMissing && row.label === VALOR_AQUISICAO_LABEL)
        )
        // LF-100280 — sem impostos da compra, a linha não os pode nomear.
        .map((row) => ({
            ...row,
            label: simulatorPrestacaoRowLabel(simulatorExpenseRowLabel(row.label, acquisitionTaxesIncluded), safeView),
        }));

    // LF-100420 — cada total diz o que lhe ficou de fora; o que não é
    // calculável nem assim não se desenha (nunca uma linha vazia).
    const totalRows = table.totalRows
        .filter((row) => String(row.values[0] ?? "").trim() !== "")
        .map((row) => ({
            ...row,
            label: simulatorTotalRowLabel(
                row.label,
                row.excluded,
                acquisitionValueMissing && row.keys?.includes("impostosEscritura") ? [SEM_IMPOSTOS_DA_COMPRA] : []
            ),
        }));

    const copyValues = async () => {
        const lines = [
            `Simulação de crédito — ${labels[scenarioIdx]} (${table.title})`,
            ...expenseRows.map((row) => `${row.label}: ${displayValue(row, row.values[0])}`),
            ...totalRows.map((row) => `${row.label}: ${row.values[0]}`),
            ...table.rateRows.map((row) => `${row.label}: ${row.values[0]}`),
            ...(taegEnabled && taeg ? [`TAEG: ${taeg}`] : []),
        ];
        try {
            // O espaço inquebrável dos valores vira espaço normal: colado numa
            // folha de cálculo, "200 000,00 €" com U+00A0 não se lê como número.
            await navigator.clipboard.writeText(lines.join("\n").replace(/\u00a0/g, " "));
            setCopied(true);
            setTimeout(() => setCopied(false), 2000);
        } catch {
            // clipboard indisponível (http, permissões) — sem drama
        }
    };

    return (
        <div className="space-y-4">
            {/* Separadores de cenário (tipo de taxa) */}
            <div className="flex flex-wrap gap-2">
                {labels.map((label, i) => (
                    <button
                        key={i}
                        type="button"
                        onClick={() => setScenarioIdx(i)}
                        className={`px-4 py-2 rounded-full text-sm font-semibold transition-colors ${
                            i === scenarioIdx
                                ? "bg-primary text-white"
                                : "bg-neutral-100 text-neutral-700 hover:bg-neutral-200"
                        }`}
                    >
                        {label}
                    </button>
                ))}
            </div>

            {/* Vistas */}
            <div className="flex flex-wrap gap-2">
                {views.map((v) => (
                    <button
                        key={v.key}
                        type="button"
                        onClick={() => setView(v.key)}
                        className={`px-3 py-1.5 rounded-lg text-xs sm:text-sm font-medium transition-colors ${
                            v.key === safeView
                                ? "bg-accent text-accent-foreground"
                                : "bg-neutral-100 text-neutral-600 hover:bg-neutral-200"
                        }`}
                    >
                        {v.label}
                    </button>
                ))}
            </div>

            {table.title && <p className="text-sm font-bold text-neutral-700">{table.title}</p>}

            <dl className="space-y-3 sm:space-y-1.5">
                {expenseRows.map((row, i) => (
                    <ResultRow
                        key={`e-${i}`}
                        label={row.label}
                        value={displayValue(row, row.values[0])}
                        labelClassName={LABEL_PLAIN}
                        valueClassName={VALUE_PLAIN}
                    />
                ))}
                {totalRows.map((row, i) => (
                    <ResultRow
                        key={`t-${i}`}
                        label={row.label}
                        value={row.values[0]}
                        labelClassName={`font-bold ${row.highlight ? "bg-primary text-white" : "bg-secondary text-neutral-900"}`}
                        valueClassName={`font-bold ${row.highlight ? "bg-primary text-white" : VALUE_PLAIN}`}
                        valueTestId="sim-total"
                    />
                ))}
                {table.rateRows.map((row, i) => (
                    <ResultRow
                        key={`r-${i}`}
                        label={row.label}
                        value={row.values[0]}
                        labelClassName={LABEL_PLAIN}
                        valueClassName={VALUE_PLAIN}
                    />
                ))}
                {/* LF-264 (A3) — a TAEG é CALCULADA no servidor (taxa
                    interna de rendibilidade dos fluxos deste cenário),
                    nunca escrita à mão. Sem valor calculável a linha
                    não aparece, em vez de mostrar 0%. */}
                {taegEnabled && taeg && (
                    <ResultRow label="TAEG" value={taeg} labelClassName={LABEL_BOLD} valueClassName={`font-bold ${VALUE_PLAIN}`} />
                )}
                {/* M-D — sem TAEG calculável, a explicação ocupa o
                    lugar da linha. Antes a linha simplesmente não
                    aparecia, e o leitor não tinha como saber se a TAEG
                    estava escondida, era zero, ou tinha falhado. */}
                {taegEnabled && !taeg && taegNote && (
                    <ResultRow
                        label="TAEG"
                        value="não aplicável"
                        labelClassName={LABEL_BOLD}
                        valueClassName="bg-white border border-neutral-200 text-neutral-600"
                    />
                )}
                {/* LF-100235 — rendimento escrito a 0: sem taxa de
                    esforço, mas com a razão à vista. Antes a linha
                    desaparecia em silêncio. */}
                {effortLabel === null && effortNote !== null && (
                    <ResultRow
                        label="Taxa de esforço"
                        value={effortNote}
                        labelClassName={LABEL_BOLD}
                        valueClassName="bg-white border border-neutral-200 text-neutral-600"
                        valueTestId="effort-note"
                    />
                )}
                {/* LF-14 — taxa de esforço (só no interno, quando há
                    rendimento). Acima do limite fica a vermelho, mas
                    aparece na mesma: é uma estimativa, não um bloqueio. */}
                {effortLabel !== null && (
                    <ResultRow
                        label="Taxa de esforço"
                        value={effortLabel}
                        labelClassName={`font-bold ${effortExceeds ? "bg-red-600 text-white" : "bg-secondary text-neutral-900"}`}
                        valueClassName={`font-bold ${effortExceeds ? "bg-red-600 text-white" : VALUE_PLAIN}`}
                    />
                )}
            </dl>

            {/* Regra D2: a ressalva da vista "Até fim do empréstimo" vem da
                biblioteca partilhada — nunca projetamos prestação futura de
                taxa variável, comunicamos a estrutura. */}
            {table.caveat && (
                <p className="text-xs text-neutral-600 bg-amber-50 border border-amber-200 rounded-lg p-3 leading-relaxed">
                    {table.caveat}
                </p>
            )}

            {lifeMissing && (
                <p className="text-xs text-neutral-600 leading-relaxed">
                    Não foi possível obter agora o indicativo do seguro de vida — a linha ficará disponível assim que o
                    nosso simulador responder. Os totais apresentados não incluem o seguro de vida.
                </p>
            )}

            {/* LF-14 — a taxa de esforço passa o limite dos bancos. Não bloqueia
                a simulação (decisão LF): assinala-se, para a Gestora ver o quão
                acima ficou e ajustar prazo/capital. */}
            {effortExceeds && (
                <p className="text-sm text-red-700 bg-red-50 border border-red-200 rounded-lg p-3 leading-relaxed">
                    <span className="font-bold">Taxa de esforço acima de {effortLimit}%.</span> A prestação deste
                    cenário representa {effortLabel} do rendimento indicado — acima do limite que os bancos costumam
                    aceitar. Ajuste o prazo, o capital ou o rendimento considerado. Calculada sobre a prestação do
                    crédito; não inclui outros encargos (seguros, outros créditos).
                </p>
            )}

            {/* Que encargos entraram na TAEG — dito por extenso, para que quem
                confere possa confirmar sem abrir o código. */}
            {taegEnabled && taeg && scenarioIncludes.length > 0 && (
                <p className="text-xs text-neutral-600 leading-relaxed">
                    A TAEG inclui {scenarioIncludes.join(", ")}. Não inclui seguro multirriscos, comissões de
                    processamento da prestação nem manutenção de conta, que dependem do banco e do imóvel.
                </p>
            )}

            {/* M-D — a razão por que não há TAEG neste cenário. */}
            {taegEnabled && !taeg && taegNote && (
                <p className="text-xs text-neutral-600 bg-amber-50 border border-amber-200 rounded-lg p-3 leading-relaxed">
                    {taegNote}
                </p>
            )}

            {/* LF-264 (A3) — o exemplo representativo é texto livre escrito no
                backoffice por quem responde pelo compliance. Vazio = não
                aparece: um exemplo errado é pior do que exemplo nenhum. */}
            {taegEnabled && exemploRepresentativo.trim() !== "" && (
                <div className="text-sm text-neutral-800 bg-neutral-50 border border-neutral-200 rounded-lg p-3 leading-relaxed">
                    <p className="font-bold mb-1">Exemplo representativo</p>
                    <p className="whitespace-pre-line">{exemploRepresentativo}</p>
                </div>
            )}

            {/* Os impostos são o número que mais parece "oficial" numa página
                destas. Enquanto a tabela de IMT não for confirmada pela L&F no
                backoffice, o aviso é dito por extenso e em destaque — não em
                cinzento de 11px no fim da página. Assim que for confirmada, o
                aviso de "estimativa" cai sozinho: fica só a ressalva que
                continua verdadeira (outros regimes não são contemplados).

                LF-100280 — e as DUAS versões dependem agora de o IMT ter mesmo
                entrado na conta. Numa transferência os impostos de escritura são
                só o Selo do crédito, e a página mandava na mesma o cliente
                confirmar junto da Autoridade Tributária um IMT que nunca lhe foi
                cobrado — contradizendo o ecrã anterior, onde o próprio formulário
                diz «Sem IMT nem Imposto do Selo da aquisição». O aviso não
                desaparece: passa a descrever o imposto que existe. É o mesmo
                defeito que o M-A corrigiu na nota da TAEG, num segundo sítio que
                aquela correção não conseguia alcançar, por ser JSX estático
                preso a um único booleano global. */}
            {imtConfirmed ? (
                <p className="text-xs text-neutral-600 leading-relaxed">
                    {fullPurchaseTaxCaveat ? (
                        <>
                            Tabela de IMT e taxas de Imposto do Selo confirmadas pela L&F
                            {imtConfirmedAt ? ` em ${imtConfirmedAt}` : ""}. São as da habitação própria e permanente no
                            Continente e não contemplam outros regimes (2.ª habitação, IMT Jovem, Açores e Madeira).
                        </>
                    ) : noPurchaseToTax ? (
                        <>
                            Taxas de Imposto do Selo confirmadas pela L&F
                            {imtConfirmedAt ? ` em ${imtConfirmedAt}` : ""}. Nesta simulação não há IMT nem Imposto do
                            Selo da aquisição — não há compra de imóvel a tributar; os impostos de escritura
                            apresentados são apenas o Imposto do Selo do crédito, sobre o capital.
                        </>
                    ) : (
                        <>
                            Taxas de Imposto do Selo confirmadas pela L&F
                            {imtConfirmedAt ? ` em ${imtConfirmedAt}` : ""}. Como não indicou o valor de aquisição, o
                            IMT e o Imposto do Selo da compra NÃO estão estimados: os impostos de escritura
                            apresentados são apenas o Imposto do Selo do crédito. Havendo compra, esses impostos são
                            devidos e acrescem a estes valores.
                        </>
                    )}
                </p>
            ) : fullPurchaseTaxCaveat ? (
                <p className="text-sm text-neutral-800 bg-amber-50 border border-amber-200 rounded-lg p-3 leading-relaxed">
                    <span className="font-bold">IMT e Imposto do Selo são ESTIMATIVAS, ainda por confirmar.</span> São
                    calculados com a tabela de habitação própria e permanente no Continente e não contemplam outros
                    regimes (2.ª habitação, IMT Jovem, Açores e Madeira). Confirme sempre os valores devidos junto da
                    Autoridade Tributária ou do seu notário antes de contar com eles.
                </p>
            ) : noPurchaseToTax ? (
                <p className="text-sm text-neutral-800 bg-amber-50 border border-amber-200 rounded-lg p-3 leading-relaxed">
                    <span className="font-bold">O Imposto do Selo é uma ESTIMATIVA, ainda por confirmar.</span> Nesta
                    simulação não há IMT nem Imposto do Selo da aquisição — não há compra de imóvel a tributar; os
                    impostos de escritura apresentados são apenas o Imposto do Selo do crédito, calculado sobre o
                    capital. Confirme sempre os valores devidos junto do seu notário antes de contar com eles.
                </p>
            ) : (
                <p className="text-sm text-neutral-800 bg-amber-50 border border-amber-200 rounded-lg p-3 leading-relaxed">
                    <span className="font-bold">
                        O IMT e o Imposto do Selo da compra NÃO estão estimados nesta simulação.
                    </span>{" "}
                    Não indicou o valor de aquisição, e é dele que esses impostos dependem — os impostos de escritura
                    apresentados são apenas o Imposto do Selo do crédito. Havendo compra de imóvel, o IMT e o Imposto
                    do Selo da aquisição são devidos e acrescem a estes valores: indique o valor de aquisição para os
                    estimar, ou confirme-os junto da Autoridade Tributária ou do seu notário.
                </p>
            )}

            <p className="text-xs text-neutral-600 leading-relaxed">
                Valores indicativos, calculados com pressupostos de taxa da L&F. Não incluem seguro multirriscos, que
                depende do imóvel. Não constituem uma proposta de crédito — as condições finais dependem sempre da
                análise dos bancos.
            </p>

            {copyButton && (
                <button
                    type="button"
                    onClick={copyValues}
                    className="inline-flex items-center gap-2 px-4 py-2 rounded-full font-semibold text-sm border-2 border-primary text-primary hover:bg-primary hover:text-white transition-colors"
                >
                    {copied ? "Copiado!" : "Copiar valores"}
                </button>
            )}
        </div>
    );
}
