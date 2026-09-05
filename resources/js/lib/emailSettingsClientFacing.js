// LF-100152 — Definições de Email: um tipo que serve o cliente nunca fica sem ele.
//
// O serviço só usa o endereço que o processo entrega («Email do Formulário
// (dinâmico)», form_email) quando o tipo de destinatário é «Por Utilizador
// Relacionado» ou «Misto» E o campo é form_email. «Por Funções» e «Por Emails
// Específicos» ignoram o campo, mesmo gravado. Antes desta correcção, mudar o
// tipo de destinatário do pedido RGPD para «Por Funções» gravava sem aviso e o
// email passava a sair só para staff.
//
// Espelho de App\Models\EmailNotificationSetting::reachesFormEmail(); o
// servidor recusa o que este ficheiro impede no ecrã.

/** Tipos de destinatário que lêem user_related_field. */
export const CLIENT_RECIPIENT_TYPES = ["user_related", "mixed"];

export function reachesFormEmail(recipientType, userRelatedField) {
    return CLIENT_RECIPIENT_TYPES.includes(recipientType) && userRelatedField === "form_email";
}

/**
 * Corrige, no ecrã, a configuração de um tipo que serve o cliente quando a
 * linha gravada não o inclui: o campo passa a form_email e «só funções» /
 * «só emails» passa a «Misto», para que as funções e os emails já gravados
 * fiquem como cópias internas em vez de se perderem. Devolve o mesmo objecto
 * quando não há nada a corrigir.
 */
export function keepClientRecipient(setting) {
    if (reachesFormEmail(setting.recipient_type, setting.user_related_field)) {
        return setting;
    }

    return {
        ...setting,
        recipient_type: setting.recipient_type === "user_related" ? "user_related" : "mixed",
        user_related_field: "form_email",
    };
}
