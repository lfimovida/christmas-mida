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

/** Estado de leitura para mostrar: «A ler…», «Por ler», «Lido», «Lido — rever». */
export function readStatus(doc) {
    if (doc.read_status === "pending" || doc.read_status === "processing") {
        return { label: doc.read_status === "processing" ? "A ler…" : "Na fila", tone: "neutral", busy: true };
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
