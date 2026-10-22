import { forwardRef } from "react";
import { Link } from "@inertiajs/react";
import { Button } from "@/Components/ui/button";

/**
 * O corpo comum dos botões legados (PrimaryButton, SecondaryButton,
 * DangerButton, NeutralButton): cada um só escolhe a variante do `Button`
 * (LF-100369 F5). Mantém a API que as páginas já usam:
 * • `href` desenha um <Link> com o aspecto do botão (B9 do PR 1);
 * • `loading` desactiva e troca o rótulo por `loadingLabel`;
 * • `disableHoverScale` é aceite e ignorado — o botão já não cresce no hover.
 */
export const legacyButton = (variant, defaults = {}) =>
    forwardRef(function LegacyButton(
        {
            className = "",
            disabled,
            disableHoverScale, // eslint-disable-line no-unused-vars
            loading = false,
            loadingLabel = "A guardar…",
            href,
            size,
            children,
            ...props
        },
        ref,
    ) {
        if (href) {
            return (
                <Button asChild variant={variant} size={size} className={className}>
                    <Link href={href} {...props} ref={ref}>
                        {children}
                    </Link>
                </Button>
            );
        }

        return (
            <Button
                {...defaults}
                {...props}
                ref={ref}
                variant={variant}
                size={size}
                className={className}
                disabled={disabled || loading}
                aria-busy={loading || undefined}
            >
                {loading ? loadingLabel : children}
            </Button>
        );
    });
