// LF-100805 — o campo-armadilha dos simuladores públicos de seguros. O
// <PublicHoneypot/> desenha-o (escondido); cada simulador junta o valor ao
// corpo do pedido com withHoneypot(). Só nos públicos: os internos (com
// sessão) não têm o campo e não o enviam.
export const HONEYPOT_FIELD_ID = "simulator_website";

export function withHoneypot(body, isPublic, doc = typeof document === "undefined" ? null : document) {
    if (!isPublic || !doc) {
        return body;
    }
    const value = doc.getElementById(HONEYPOT_FIELD_ID)?.value ?? "";
    return { ...body, website: value };
}
