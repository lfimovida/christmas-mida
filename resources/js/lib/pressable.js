// LF-100369 B3 — props para um contentor clicável que não pode ser <button>
// nem <Link> (tem botões lá dentro, e <button> dentro de <button> é HTML
// inválido). Dá foco (tabIndex 0), papel de botão e Enter/Espaço, que é o que
// um <div onClick> não tinha: por teclado não se abria nenhum processo.
//
// As teclas só contam quando o foco está no próprio contentor — um Enter num
// botão lá de dentro é desse botão, não do cartão.
export function pressable(handler, label) {
    return {
        role: "button",
        tabIndex: 0,
        "aria-label": label,
        onClick: handler,
        onKeyDown: (e) => {
            if (e.target !== e.currentTarget) return;
            if (e.key === "Enter" || e.key === " ") {
                e.preventDefault();
                handler(e);
            }
        },
    };
}

// Anel de foco dos contentores pressable (o <div> não tem foco visível por omissão).
export const PRESSABLE_FOCUS =
    "focus:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2";
