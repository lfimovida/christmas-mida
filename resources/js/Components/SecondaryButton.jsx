import { Link } from "@inertiajs/react";
import { cn } from "@/lib/utils";

// Borda e anel escuros: o fundo `secondary` é o mesmo cinzento do fundo do
// backoffice (1,00:1), e sem borda o botão era só texto solto (LF-100369).
export default function SecondaryButton({
    type = "button",
    className = "",
    disabled,
    disableHoverScale = false,
    // LF-100369 B9 — com `href` desenha um <Link> com o aspecto do botão, em
    // vez de <Link><Botão/></Link> (duas paragens de Tab, HTML inválido).
    href,
    children,
    ...props
}) {
    const classes = cn(
        "inline-flex items-center justify-center px-4 py-2 bg-secondary enabled:hover:bg-secondary-hover border border-neutral-500 rounded-3xl font-semibold text-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 enabled:active:brightness-95 transition duration-200 ease-in-out disabled:opacity-50 disabled:cursor-not-allowed",
        !disableHoverScale && "enabled:hover:scale-105",
        className,
    );

    if (href) {
        // `enabled:` só existe em controlos de formulário: num <a> vira hover simples.
        // Classes que só nascem deste replace (o Tailwind lê-as aqui): hover:bg-secondary-hover hover:scale-105 active:brightness-95
        return (
            <Link href={href} {...props} className={classes.replace(/\benabled:/g, "")}>
                {children}
            </Link>
        );
    }

    return (
        <button
            {...props}
            type={type}
            className={classes}
            disabled={disabled}
        >
            {children}
        </button>
    );
}
