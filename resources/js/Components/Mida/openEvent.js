/**
 * LF-1687 — abrir a Mida a partir de uma página, com um texto já escrito na
 * caixa (as 3 perguntas e o «Pede à Mida…» do cartão da página inicial 2.0).
 * O MidaWidget ouve o evento (ver o efeito ao lado do MIDA_CLOSE_EVENT): abre o
 * painel e preenche a caixa; quem envia é a pessoa. Nada é submetido aqui.
 */
export const MIDA_OPEN_EVENT = "mida:open";

/** Devolve false fora do browser (render estático) ou sem texto útil. */
export function openMida(text = "") {
    if (typeof window === "undefined" || typeof window.dispatchEvent !== "function") return false;
    const detail = { text: typeof text === "string" ? text.trim() : "" };
    window.dispatchEvent(new CustomEvent(MIDA_OPEN_EVENT, { detail }));
    return true;
}
