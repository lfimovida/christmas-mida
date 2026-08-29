import { useMemo, useState } from "react";
import {
    SIM_VIEWS,
    simBuildView,
    simScenarioFromBackend,
    simScenarioLabels,
} from "@/lib/simulationMap";

// LF-264 — tabelas de resultados do simulador de crédito, partilhadas entre a
// página pública e a interna. Renderiza os cenários EXATAMENTE com a
// biblioteca do Mapa de Simulações (simulationMap.js): separadores por
// cenário, vistas 1º Mês / Mensal / Anual / Até-ao-fim, totais e a ressalva
// D2 — os números são os mesmos que a GC veria num mapa.
//
// Diferenças deliberadas face ao mapa da GC:
//  - a linha "Multirriscos" é escondida (o simulador genérico não conhece o
//    imóvel; dizemo-lo em nota em vez de mostrar 0,00€);
//  - com a cotação do seguro de vida em baixo, a linha mostra
//    "indicativo indisponível" em vez de 0,00€. O seguro é cotado POR CENÁRIO
//    (as quatro TAN são diferentes), por isso a falta é avaliada no cenário
//    ativo e não só na flag global — senão um cenário sem prémio mostrava
//    0,00€ enquanto os outros mostravam o valor.
const SEGURO_VIDA_LABEL = "Seguro de Vida";
const MULTIRRISCOS_LABEL = "Multirriscos";

export default function SimulationResults({ scenarios = [], insuranceUnavailable = false, copyButton = false }) {
    const [scenarioIdx, setScenarioIdx] = useState(0);
    const [view, setView] = useState("mensal");
    const [copied, setCopied] = useState(false);

    const mapped = useMemo(
        () => scenarios.map((sc) => simScenarioFromBackend(sc, sc.banks?.[0]?.loan_amount || "")),
        [scenarios]
    );
    const labels = useMemo(() => simScenarioLabels(mapped), [mapped]);

    const scenario = mapped[scenarioIdx];
    const table = useMemo(() => (scenario ? simBuildView(scenario, view) : null), [scenario, view]);

    if (!table) return null;

    const lifeMissing =
        insuranceUnavailable || !String(scenarios[scenarioIdx]?.banks?.[0]?.seguro_vida ?? "").trim();

    const displayValue = (row, value) => {
        if (lifeMissing && row.label === SEGURO_VIDA_LABEL) {
            return "indicativo indisponível";
        }
        return value;
    };
    const expenseRows = table.expenseRows.filter((row) => row.label !== MULTIRRISCOS_LABEL);

    const copyValues = async () => {
        const lines = [
            `Simulação de crédito — ${labels[scenarioIdx]} (${table.title})`,
            ...expenseRows.map((row) => `${row.label}: ${displayValue(row, row.values[0])}`),
            ...table.totalRows.map((row) => `${row.label}: ${row.values[0]}`),
            ...table.rateRows.map((row) => `${row.label}: ${row.values[0]}`),
        ];
        try {
            await navigator.clipboard.writeText(lines.join("\n"));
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
                {SIM_VIEWS.map((v) => (
                    <button
                        key={v.key}
                        type="button"
                        onClick={() => setView(v.key)}
                        className={`px-3 py-1.5 rounded-lg text-xs sm:text-sm font-medium transition-colors ${
                            v.key === view
                                ? "bg-accent text-white"
                                : "bg-neutral-100 text-neutral-600 hover:bg-neutral-200"
                        }`}
                    >
                        {v.label}
                    </button>
                ))}
            </div>

            {table.title && <p className="text-sm font-bold text-neutral-700">{table.title}</p>}

            <div className="overflow-x-auto">
                <table className="w-full border-separate min-w-[420px]" style={{ borderSpacing: "6px 6px" }}>
                    <tbody>
                        {expenseRows.map((row, i) => (
                            <tr key={`e-${i}`}>
                                <td className="bg-secondary rounded-lg px-4 py-2 text-sm font-medium text-neutral-900 w-2/3">
                                    {row.label}
                                </td>
                                <td className="bg-white border border-neutral-200 rounded-lg px-4 py-2 text-sm text-right text-neutral-900">
                                    {displayValue(row, row.values[0])}
                                </td>
                            </tr>
                        ))}
                        {table.totalRows.map((row, i) => (
                            <tr key={`t-${i}`}>
                                <td
                                    className={`rounded-lg px-4 py-2 text-sm font-bold ${
                                        row.highlight ? "bg-primary text-white" : "bg-secondary text-neutral-900"
                                    }`}
                                >
                                    {row.label}
                                </td>
                                <td
                                    className={`rounded-lg px-4 py-2 text-sm text-right font-bold ${
                                        row.highlight
                                            ? "bg-primary text-white"
                                            : "bg-white border border-neutral-200 text-neutral-900"
                                    }`}
                                >
                                    {row.values[0]}
                                </td>
                            </tr>
                        ))}
                        {table.rateRows.map((row, i) => (
                            <tr key={`r-${i}`}>
                                <td className="bg-secondary rounded-lg px-4 py-2 text-sm font-medium text-neutral-900">
                                    {row.label}
                                </td>
                                <td className="bg-white border border-neutral-200 rounded-lg px-4 py-2 text-sm text-right text-neutral-900">
                                    {row.values[0]}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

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

            {/* Os impostos são o número que mais parece "oficial" numa página
                destas, e a tabela de IMT usada ainda aguarda confirmação da
                L&F. O aviso é dito por extenso e em destaque, não em cinzento
                de 11px no fim da página. */}
            <p className="text-sm text-neutral-800 bg-amber-50 border border-amber-200 rounded-lg p-3 leading-relaxed">
                <span className="font-bold">IMT e Imposto do Selo são ESTIMATIVAS, ainda por confirmar.</span> São
                calculados com a tabela de habitação própria e permanente no Continente e não contemplam outros
                regimes (2.ª habitação, IMT Jovem, Açores e Madeira). Confirme sempre os valores devidos junto da
                Autoridade Tributária ou do seu notário antes de contar com eles.
            </p>

            <p className="text-xs text-neutral-500 leading-relaxed">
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
