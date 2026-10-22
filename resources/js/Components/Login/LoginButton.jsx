/**
 * LoginButton Component
 *
 * Usa cores semânticas para facilitar rebranding.
 * Antes: bg-accent (hardcoded)
 * Agora: bg-secondary (usa CSS variable)
 */
import SecondaryButton from "@/Components/SecondaryButton";

export default function LoginButton({
    disabled,
    children,
    ...props
}) {
    return (
        <SecondaryButton
            {...props}
            type="submit"
            className="!px-8 sm:!px-20 !py-3"
            disabled={disabled}
        >
            {children}
        </SecondaryButton>
    );
}
