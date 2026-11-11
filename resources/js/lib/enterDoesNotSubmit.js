// LF-1723 — Enter num campo não submete o formulário.
//
// Num <form>, Enter dentro de um <input> de uma linha faz o submit implícito do
// browser. No «Criar novo processo de crédito» isso criava logo o processo
// (ex.: Enter na pesquisa de agente ou no valor de aquisição; desde o LF-1589
// o valor já não se perde, mas o processo nascia antes de a pessoa acabar).
// Ligado ao onKeyDown do <form>: corre depois dos handlers dos próprios campos
// (que continuam a receber o Enter) e só impede o submit implícito. Textareas
// (nova linha), botões e o botão de submeter não são tocados.
const SUBMIT_LIKE = new Set(["submit", "button", "image", "reset"]);

export function enterDoesNotSubmit(event) {
    if (!event || event.key !== "Enter" || event.isComposing || event.nativeEvent?.isComposing) {
        return;
    }
    const target = event.target;
    if (!target || String(target.tagName || "").toUpperCase() !== "INPUT") {
        return;
    }
    if (SUBMIT_LIKE.has(String(target.type || "").toLowerCase())) {
        return;
    }
    event.preventDefault();
}
