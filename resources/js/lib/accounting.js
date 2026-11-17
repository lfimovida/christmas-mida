// LF-1656 — «Contabilidade»: o que as páginas do pacote mensal decidem sem
// servidor (estado de leitura, campos alterados a enviar, nomes dos meses).
// Testado em tests/js/accountingPack.test.mjs.

export const MONTHS = [
    "Janeiro", "Fevereiro", "Março", "Abril", "Maio", "Junho",
    "Julho", "Agosto", "Setembro", "Outubro", "Novembro", "Dezembro",
];

/** Os campos que a IA lê e que ela pode corrigir (AccountingDocument::EXTRACTED_FIELDS). */
export const EDITABLE_FIELDS = ["doc_type", "direction", "entity_name", "entity_nif", "doc_number", "doc_date", "total", "vat"];

/** «2026-09-03» → «03/09/2026»; vazio → «—». */
export function dateLabel(iso) {
    if (!iso || !/^\d{4}-\d{2}-\d{2}$/.test(iso)) return "—";
    const [y, m, d] = iso.split("-");
    return `${d}/${m}/${y}`;
}

/**
 * LF-1657 — de onde veio um documento captado da caixa de email:
 * «Da caixa de email: remetente — «assunto» (data)».
 */
export function emailOrigin(email) {
    if (!email) return "";
    const parts = [email.from || "remetente desconhecido"];
    if (email.subject) parts.push(`«${email.subject}»`);
    const when = email.received_at ? ` (${dateLabel(email.received_at.slice(0, 10))})` : "";
    return `Da caixa de email: ${parts.join(" — ")}${when}`;
}

/**
 * Estado de leitura para mostrar: «Na fila», «A ler…», «Parado», «Por ler»,
 * «Lido», «Lido — rever». «Parado» = na fila/a ler há tempo demais (o servidor
 * diz `stale`): não conta como em curso e tem o botão «Ler outra vez».
 */
export function readStatus(doc) {
    if (doc.read_status === "pending" || doc.read_status === "processing") {
        if (doc.stale) {
            return { label: "Parado", tone: "warning", busy: false, detail: doc.read_error ?? "A leitura não avançou. Pode ler outra vez." };
        }
        return { label: doc.read_status === "processing" ? "A ler…" : "Na fila", tone: "neutral", busy: true, detail: doc.read_error ?? undefined };
    }
    if (doc.read_status === "failed") {
        return { label: "Por ler", tone: "danger", busy: false, detail: doc.read_error };
    }
    if (doc.low_confidence) {
        return { label: "Lido — rever", tone: "warning", busy: false };
    }
    return { label: "Lido", tone: "success", busy: false };
}

/** Há documentos à espera da leitura? (a página recarrega-se enquanto houver). */
export const anyBusy = (documents) => documents.some((doc) => readStatus(doc).busy);

/** O que muda entre duas recargas: o estado de leitura de cada documento. */
export const progressKey = (documents) => documents.map((doc) => `${doc.id}:${doc.read_status}:${doc.stale ? 1 : 0}`).join("|");

export const RELOAD_MIN_MS = 15000;
export const RELOAD_MAX_MS = 120000;

/**
 * A próxima recarga automática: 15 s enquanto houver progresso; sem progresso
 * desde a última, o dobro, até 2 min. Sem nada em curso, null (não recarrega).
 */
export function nextReloadDelay(documents, previousDelay, progressed) {
    if (!anyBusy(documents)) return null;
    if (progressed || !previousDelay) return RELOAD_MIN_MS;
    return Math.min(RELOAD_MAX_MS, previousDelay * 2);
}

/**
 * A recarga automática da página do mês, fora do React para ser testada.
 * `onProps` corre a CADA resposta do servidor — também quando a recarga traz os
 * mesmos estados (Vitor 10/11: o efeito dependia só do progressKey, e uma
 * recarga sem mudanças nunca agendava a seguinte: a página parava de se
 * atualizar com documentos ainda na fila). Cancela o temporizador anterior,
 * por isso nunca há dois em paralelo. Devolve o atraso agendado, ou null.
 */
export function createAutoReload({ schedule, cancel, reload }) {
    let state = { key: null, delay: null };
    let timer = null;
    const clear = () => {
        if (timer !== null) cancel(timer);
        timer = null;
    };
    return {
        onProps(documents, aiConfigured) {
            clear();
            const key = progressKey(documents);
            const progressed = state.key !== null && state.key !== key;
            const delay = aiConfigured ? nextReloadDelay(documents, state.delay, progressed) : null;
            state = { key, delay };
            if (delay !== null) timer = schedule(reload, delay);
            return delay;
        },
        stop: clear,
    };
}

/** Documentos que «Ler outra vez» do mês apanha: por ler (menos os que não mudam) ou parados. */
export const retryable = (documents) => documents.filter((doc) => !doc.excluded && (
    (doc.read_status === "failed" && !doc.not_retryable) || (readStatus(doc).label === "Parado")
));

/**
 * LF-1781 — o que o «Descarregar ZIP» leva, contado como o servidor
 * (AccountingDocument::scopeIncluded): não excluído e, se veio do email,
 * já confirmado. `unread` = desses, os que ainda não foram lidos (saem com o
 * nome original e sem valores no Excel).
 */
// Espelha AccountingDocument::scopeIncluded (o que AccountingExport::zip mete na pasta «documentos»).
export function zipSummary(documents) {
    const included = documents.filter((doc) => !doc.excluded && (!doc.email?.status || doc.email.status === "confirmed"));
    return { included: included.length, unread: included.filter((doc) => doc.read_status !== "read").length };
}

/** As frases debaixo dos botões de exportação (LF-1781). */
export function zipSummaryText({ included, unread }) {
    const contents = included === 0
        ? "O ZIP leva só o Excel do mês: ainda não há documentos incluídos."
        : `O ZIP leva o Excel do mês e ${included === 1 ? "o documento incluído" : `os ${included} documentos incluídos`} (pasta «documentos», com nomes por data e entidade). Excluídos e por confirmar ficam de fora.`;
    const warning = unread === 0
        ? null
        : `${unread === 1 ? "1 ainda por ler: sai" : `${unread} ainda por ler: saem`} com o nome original e sem valores no Excel.`;
    return { contents, warning };
}

/** O valor de um campo como fica no formulário (texto; null → ""). */
export const formValue = (value) => (value === null || value === undefined ? "" : String(value));

/**
 * Só os campos que ela mudou, com "" → null — cada campo enviado fica «revisto»
 * no servidor e nenhuma releitura o volta a escrever, por isso nunca se envia
 * um campo em que ela não tocou.
 */
export function changedFields(doc, form) {
    const out = {};
    for (const field of EDITABLE_FIELDS) {
        if (!(field in form)) continue;
        const before = formValue(doc[field]);
        const after = formValue(form[field]).trim();
        const same = (field === "total" || field === "vat") && before !== "" && after !== ""
            ? Number(before) === Number(after.replace(",", "."))
            : before === after;
        if (!same) {
            out[field] = after === "" ? null : (field === "total" || field === "vat" ? after.replace(",", ".") : after);
        }
    }
    return out;
}

/** «2026-09» (input type=month) → {year, month}; inválido → null. */
export function parseMonthInput(value) {
    const match = /^(\d{4})-(\d{2})$/.exec(value ?? "");
    if (!match) return null;
    const month = Number(match[2]);
    return month >= 1 && month <= 12 ? { year: Number(match[1]), month } : null;
}

/** {year, month} → «2026-09». */
export const monthInputValue = (year, month) => `${year}-${String(month).padStart(2, "0")}`;

/** «850 KB», «1,5 MB», «vazio». */
export function sizeLabel(bytes) {
    if (!bytes) return "vazio";
    if (bytes < 1024 * 1024) return `${Math.max(1, Math.round(bytes / 1024))} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1).replace(".", ",")} MB`;
}
