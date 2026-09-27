import { Link } from "@inertiajs/react";
import { cn } from "@/lib/utils";

/**
 * Botão dourado. Estados (LF-100369): foco só por teclado (`focus-visible`)
 * com anel escuro, carregado com `active:`, desactivado a 50 % sem crescer no
 * hover. `loading` desactiva e troca o rótulo por `loadingLabel`.
 */
export default function PrimaryButton({
    className = "",
    disabled,
    disableHoverScale = false,
    loading = false,
    loadingLabel = "A guardar…",
    // LF-100369 B9 — com `href` desenha um <Link> com o aspecto do botão, em
    // vez de <Link><Botão/></Link> (duas paragens de Tab, HTML inválido).
    href,
    children,
    ...props
}) {
    const isDisabled = disabled || loading;

    const classes = cn(
        "inline-flex items-center justify-center px-4 py-2 bg-accent enabled:hover:bg-accent-hover border border-transparent rounded-3xl font-semibold text-accent-foreground focus:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900 focus-visible:ring-offset-2 enabled:active:brightness-95 transition duration-200 ease-in-out disabled:opacity-50 disabled:cursor-not-allowed",
        !disableHoverScale && "enabled:hover:scale-105",
        className,
    );

    if (href) {
        // `enabled:` só existe em controlos de formulário: num <a> vira hover simples.
        // Classes que só nascem deste replace (o Tailwind lê-as aqui): hover:bg-accent-hover hover:scale-105 active:brightness-95
        return (
            <Link href={href} {...props} className={classes.replace(/\benabled:/g, "")}>
                {children}
            </Link>
        );
    }

    return (
        <button
            {...props}
            className={classes}
            disabled={isDisabled}
            aria-busy={loading || undefined}
        >
            {loading ? loadingLabel : children}
        </button>
    );
}
