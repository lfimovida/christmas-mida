// Helpers puros dos Processos de Imobiliário (LF-1166) — sem React, para
// poderem ser testados com `node --test tests/js/realEstateProcess.test.mjs`.
//
// As etapas, prioridades e o mapa de pendências vêm do servidor
// (RealEstateProcess::* via a prop `constants`); aqui só vive o que é
// apresentação: cores, rótulos, agrupamento por mês e formatação.

/** Cores das prioridades, como no XD (ecrã 47/48): vermelho, laranja, amarelo, verde. */
export const PRIORITY_META = {
    muito_alta: { label: "Muito Alta", bg: "bg-red-600", text: "text-red-600", ring: "ring-red-600" },
    alta: { label: "Alta", bg: "bg-orange-500", text: "text-orange-500", ring: "ring-orange-500" },
    media: { label: "Média", bg: "bg-yellow-400", text: "text-yellow-500", ring: "ring-yellow-400" },
    baixa: { label: "Baixa", bg: "bg-green-600", text: "text-green-600", ring: "ring-green-600" },
};

export const PRIORITY_ORDER = ["muito_alta", "alta", "media", "baixa"];

/** Lados da pendência (RealEstateProcess::PENDING_SIDES) como se leem no cartão. */
export const PENDING_SIDE_LABELS = { LF: "L&F", C: "Consultor", "Proprietário": "Proprietário" };

/** Os três alvos de estado do arrastar (XD: estrela, X, triângulo). */
export const COMPLETED_TARGETS = [
    { type: "escriturado", stage: "Escriturado", label: "Escriturado" },
    { type: "recusado", stage: "Recusado", label: "Recusado" },
    { type: "nao-qualificado", stage: "Não Qualificado", label: "Não Qualificado" },
];

export const COMPLETED_MENU = [
    { slug: "escriturados", label: "Escriturados" },
    { slug: "nao-qualificados", label: "Não Qualificadas" },
    { slug: "recusados", label: "Recusadas" },
    { slug: "expirados", label: "Expiradas" },
];

const MONTHS_PT = [
    "Janeiro", "Fevereiro", "Março", "Abril", "Maio", "Junho",
    "Julho", "Agosto", "Setembro", "Outubro", "Novembro", "Dezembro",
];

/** "2026-08" → "Agosto 2026". */
export function monthLabel(key) {
    if (!key || !/^\d{4}-\d{2}$/.test(key)) return "Sem data";
    const [year, month] = key.split("-").map(Number);
    return `${MONTHS_PT[month - 1] ?? "?"} ${year}`;
}

/** Chave "AAAA-MM" de uma data ISO (ou null). Usa a data local do browser. */
export function monthKey(iso) {
    if (!iso) return null;
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return null;
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}`;
}

/**
 * Agrupa por mês (mais recente primeiro), como o XD «Agosto 2026 — 8 Processos».
 * `dateOf` escolhe a data: criação nas listas normais, escritura nos Escriturados.
 * Sem data válida caem num grupo final «Sem data», nunca desaparecem.
 */
export function groupByMonth(processes, dateOf = (p) => p.createdAt) {
    const groups = new Map();
    for (const p of processes || []) {
        const key = monthKey(dateOf(p)) ?? "none";
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push(p);
    }
    return [...groups.entries()]
        .sort(([a], [b]) => {
            if (a === "none") return 1;
            if (b === "none") return -1;
            return b.localeCompare(a);
        })
        .map(([key, items]) => ({ key, label: key === "none" ? "Sem data" : monthLabel(key), items }));
}

/** "8 Processos" / "1 Processo". */
export function processCountLabel(n) {
    return `${n} ${n === 1 ? "Processo" : "Processos"}`;
}

/**
 * 240000 → "240.000€"; sem preço → "—".
 *
 * **Zero conta como «não há»**, pela mesma razão que já leva
 * `RealEstateFlyer::formatPrice()` a devolver null: `houses.price` é NOT NULL
 * e a validação aceita `min:0`, por isso 0 é a única forma que a ausência tem
 * de ser guardada — não há um «zero genuíno» de que isto se distinga. O ramo
 * do null que aqui estava nunca chegava a correr num imóvel real, e um terreno
 * por orçamentar saía com **«0€» como preço em destaque no cartão do
 * processo**.
 */
export function formatPrice(value) {
    if (!hasPrice(value)) return "—";
    const n = Math.round(Number(value));
    return `${n.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ".")}€`;
}

/**
 * O imóvel tem preço? A regra do `formatPrice` acima (0 = não há), num sítio
 * só, para os ecrãs de propostas da F5 (LF-100244) não a reescreverem cada um
 * à sua maneira. null, "", "0.00" e lixo → false.
 */
export function hasPrice(value) {
    return Math.round(Number(value)) > 0;
}

/**
 * O preço pedido no formato do `formatEuros` ("250 000,00 €"), ou `fallback`
 * quando o imóvel não tem preço — **incluindo o 0**. O `formatEuros` sozinho
 * escreve «0,00 €», e foi assim que a proposta pública, a página de escolha do
 * proprietário e o cartão do consultor mostravam «Preço pedido: 0,00 €» de uma
 * casa que o site anuncia como «Sob consulta».
 */
export function formatAskingPrice(value, fallback = "—") {
    return hasPrice(value) ? formatEuros(value, fallback) : fallback;
}

/**
 * 232000 → "232 000,00 €" — o mesmo número que o servidor mostra.
 *
 * Escrito à mão e **não** com `Intl.NumberFormat("pt-PT", { currency })`, por
 * duas razões, ambas medidas:
 *
 *  1. o pt-PT tem `minimumGroupingDigits: 2`, por isso o Intl **não agrupa
 *     milhares de quatro dígitos**. Na página do proprietário saía
 *     «−8000,00 €» na linha imediatamente abaixo de «232 000,00 €» — duas
 *     grafias do mesmo tipo de número, lado a lado. E o mesmo valor saía
 *     «8 000,00 €» no ecrã do consultor, onde quem formata é o
 *     `number_format($v, 2, ',', ' ')` do PHP, que agrupa sempre;
 *  2. assim o formato deixa de depender dos dados de locale do browser, que
 *     podem mudar por baixo de nós sem ninguém dar por isso — e este número
 *     aparece ao lado de um formatado pelo servidor.
 *
 * O separador de milhares é um espaço **inquebrável**: o servidor usa um espaço
 * normal e vê-se igual, mas aqui evita que «232 000,00 €» parta a meio num
 * telemóvel.
 *
 * O `fallback` é parâmetro porque nem todos os sítios querem «—»: a página
 * pública do comprador precisa de `null` para poder esconder a linha inteira.
 */
export function formatEuros(value, fallback = "—") {
    if (value === null || value === undefined || value === "" || !Number.isFinite(Number(value))) return fallback;
    const n = Number(value);
    const [int, dec] = roundCents(Math.abs(n)).split(".");
    const grouped = int.replace(/\B(?=(\d{3})+(?!\d))/g, "\u00a0");
    // O sinal decide-se DEPOIS de arredondar: -0.004 é «0,00 €», não «−0,00 €».
    const negative = n < 0 && /[1-9]/.test(int + dec);

    return `${negative ? "−" : ""}${grouped},${dec}\u00a0€`;
}

/**
 * Arredonda a 2 casas como o PHP (`number_format`) e o Intl: metade para
 * cima, sobre o número DECIMAL que se lê (1.005 → «1.01», 2.675 → «2.68»).
 * O `toFixed(2)` sozinho arredonda o valor BINÁRIO exato (1.005 é
 * 1.00499999…) e dava «1.00» — um cêntimo abaixo do servidor em ~1 % dos
 * produtos `API × taxa` que o PDF de comissões calcula (LF-100430). O truque
 * do expoente (`"1.005e2"` → 100.5) desloca a vírgula na representação
 * decimal, sem multiplicar em binário. Quando o número já se escreve em
 * notação científica (abaixo de 1e-6 ou a partir de 1e21) o truque não se
 * aplica e fica o `toFixed`.
 */
function roundCents(abs) {
    const text = String(abs);
    if (text.includes("e")) return abs.toFixed(2);
    return (Math.round(Number(`${text}e2`)) / 100).toFixed(2);
}

/**
 * Commission as pt-PT reads it: "5.00" → "5%", 5.5 → "5,5%", "4.25" → "4,25%".
 * The value arrives as the decimal column's string ("5.00"), so printing it
 * raw showed the owner «5.00%» — a dot and two trailing zeros.
 */
export function formatPercent(value) {
    if (value === null || value === undefined || value === "" || Number.isNaN(Number(value))) return "—";
    const n = Math.round(Number(value) * 100) / 100;
    return `${String(n).replace(".", ",")}%`;
}

/** 108 → "108 m²", ou "—" quando não há área. Mesma razão do preço. */
export function formatArea(value) {
    const n = Math.round(Number(value));
    if (!(n > 0)) return "—";
    return `${n} m²`;
}

/**
 * Quartos / casas de banho: 3 → "3", sem valor → "—".
 *
 * `bedrooms` e `bathrooms` também são NOT NULL e o controlador escreve 0
 * quando o campo vem vazio, por isso o `?? "—"` que estava no cartão era o
 * mesmo ramo morto do preço: mostrava «0» como se fosse um facto sobre a casa
 * em vez de uma lacuna nos dados.
 */
export function formatRoomCount(value) {
    const n = Math.round(Number(value));
    if (!(n > 0)) return "—";
    return String(n);
}

/** ISO → "14/02/2026". */
export function formatShortDate(iso) {
    if (!iso) return "";
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return "";
    return `${String(d.getDate()).padStart(2, "0")}/${String(d.getMonth() + 1).padStart(2, "0")}/${d.getFullYear()}`;
}

/** Filtro de pesquisa local (nome, número, email, morada). */
export function matchesProcessQuery(process, query) {
    const q = (query || "").trim().toLowerCase();
    if (!q) return true;
    const compact = q.replace(/\s/g, "");
    const fields = [
        process.ownerName,
        process.ownerEmail,
        process.number,
        process.house?.location,
        process.house?.city,
    ];
    return fields.some((f) => {
        const v = (f || "").toLowerCase();
        return v.includes(q) || v.replace(/\s/g, "").includes(compact);
    });
}

/**
 * Pode escolher-se esta etapa no cartão «Em que etapa se encontra…»?
 * Devolve { enabled, reason } — a razão é o tooltip da opção desativada.
 */
export function stageOptionState(stage, { constants, canEdit, canClose, gateBlockReason }) {
    const isCompleted = (constants.completedStages || []).includes(stage);
    if (!canEdit) {
        return { enabled: false, reason: "Sem permissão para alterar a etapa." };
    }
    if (isCompleted && !canClose) {
        return { enabled: false, reason: "Apenas o Gestor(a) de Imobiliário e o CEO podem fechar um processo." };
    }
    if ((constants.stagesBehindGate || []).includes(stage) && gateBlockReason) {
        return { enabled: false, reason: gateBlockReason };
    }
    return { enabled: true, reason: null };
}

/**
 * O processo já chegou (ou passou) a esta etapa?
 *
 * Serve a divulgação progressiva do detalhe: os blocos de uma etapa nascem
 * recolhidos enquanto o processo não lá chegar, e abrem-se sozinhos quando
 * chega. Nada fica escondido — o título continua visível e um clique abre —
 * porque ver o caminho todo é como quem é novo aprende o funil, e adiantar
 * trabalho (documentos, por exemplo) continua a ser legítimo.
 *
 * `stages` vem do servidor (RealEstateProcess::STAGES): a ordem é a do modelo,
 * não uma cópia aqui, senão acrescentar uma etapa partia isto em silêncio.
 * Uma etapa terminal («Recusado», «Expirado») não está na lista — devolve
 * false, e nesse caso o processo está fechado e não há nada a adiantar.
 */
export function hasReachedStage(currentStage, targetStage, stages = []) {
    const current = stages.indexOf(currentStage);
    const target = stages.indexOf(targetStage);

    if (current === -1 || target === -1) {
        return false;
    }

    return current >= target;
}
