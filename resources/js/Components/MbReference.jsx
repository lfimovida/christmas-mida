// LF-1140 — a referência Multibanco de um recibo, tal como a Real Vida a emitiu.
//
// O importador (RvsSnapshotImporter::mbPair) só guarda o PAR completo — entidade
// de 5 dígitos + referência de 9 — e grava null nos recibos de débito direto
// («0 / 000000000») ou sem referência. Aqui o null lê-se «Sem referência MB»,
// nunca uma caixa vazia nem zeros: o consultor passa estes números ao cliente,
// e dígitos que não pagam são piores do que nenhum.

export const NO_MB_REFERENCE = "Sem referência MB";

/** "739990779" → "739 990 779", o agrupamento que o talão e o multibanco usam. */
export function formatMbReference(reference) {
    const digits = String(reference ?? "").replace(/\D/g, "");
    return digits.replace(/(\d{3})(?=\d)/g, "$1 ");
}

/** True only when both halves are there: one without the other cannot be paid. */
export function hasMbReference(entity, reference) {
    return Boolean(entity) && Boolean(reference);
}

export default function MbReference({ entity, reference, className = "" }) {
    if (!hasMbReference(entity, reference)) {
        return <span className={`text-neutral-600 italic font-sans ${className}`}>{NO_MB_REFERENCE}</span>;
    }

    return (
        <span className={`font-mono whitespace-nowrap ${className}`}>
            <span className="text-neutral-600 font-sans">Ent.</span> {entity}
            <span className="text-neutral-600 font-sans"> · Ref.</span> {formatMbReference(reference)}
        </span>
    );
}
