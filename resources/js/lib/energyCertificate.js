// LF-1502 — o Certificado Energético nos formulários da Gestão de Imóveis.
//
// O servidor decide (House::mayBePublished); aqui só se escolhe qual dos
// documentos é o certificado e se mostra a regra a quem preenche.

/**
 * O índice do certificado entre os documentos NOVOS depois de remover um:
 * remover o próprio certificado desmarca-o; remover um anterior puxa-o uma
 * posição para trás (os índices do upload são as posições da lista).
 */
export function shiftCertificateIndex(current, removed) {
    if (current === null || current === undefined) return null;
    if (removed === current) return null;
    return removed < current ? current - 1 : current;
}

export const ENERGY_CERTIFICATE_RULE =
    "Para a casa ficar no site público é preciso o Certificado Energético: marque qual dos documentos é. "
    + "Sem ele, a casa é gravada fora do ar.";

export const OVERRIDE_LABEL = "Publicar sem Certificado Energético (exceção autorizada pela gestão)";

/** «Exceção registada por Ana a 21/10/2026» — quem e quando, como fica gravado. */
export function overrideSummary(override) {
    if (!override) return null;
    const at = override.at ? new Date(override.at) : null;
    const when = at && !Number.isNaN(at.getTime())
        ? at.toLocaleDateString("pt-PT", { timeZone: "Europe/Lisbon", day: "2-digit", month: "2-digit", year: "numeric" })
        : null;
    return `Exceção registada${override.by ? ` por ${override.by}` : ""}${when ? ` a ${when}` : ""}: a casa pode ser publicada sem Certificado Energético.`;
}
