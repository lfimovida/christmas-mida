import { Link } from "@inertiajs/react";
import { cn } from "@/lib/utils";

export default function NeutralButton({
    variant = "dark",
    className = "",
    disabled,
    disableHoverScale = false,
    // LF-100369 B9 — com `href` desenha um <Link> com o aspecto do botão, em
    // vez de <Link><Botão/></Link> (duas paragens de Tab, HTML inválido).
    href,
    children,
    ...props
}) {
    const variantClasses = variant === "dark"
        ? "bg-primary text-white focus-visible:ring-accent"
        : "bg-white enabled:hover:bg-secondary text-primary focus-visible:ring-primary";

    const classes = cn(
        "inline-flex items-center px-4 py-2 border border-transparent rounded-3xl font-semibold focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 enabled:active:brightness-95 transition duration-200 ease-in-out disabled:opacity-50 disabled:cursor-not-allowed",
        variantClasses,
        !disableHoverScale && "enabled:hover:scale-105",
        className,
    );

    if (href) {
        // `enabled:` só existe em controlos de formulário: num <a> vira hover simples.
        // Classes que só nascem deste replace (o Tailwind lê-as aqui): hover:bg-secondary hover:scale-105 active:brightness-95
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
            disabled={disabled}
        >
            {children}
        </button>
    );
}
