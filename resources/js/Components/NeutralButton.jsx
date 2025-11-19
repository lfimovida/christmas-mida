export default function NeutralButton({
    variant = "dark",
    className = "",
    disabled,
    disableHoverScale = false,
    children,
    ...props
}) {
    const baseClasses = "inline-flex items-center px-4 py-2 border border-transparent rounded-3xl font-semibold focus:outline-none focus:ring-2 focus:ring-offset-2 transition-all duration-500 ease-in-out";

    const hoverScaleClass = !disableHoverScale ? "hover:scale-105" : "";

    const variantClasses = variant === "dark"
        ? `bg-neutral-800 hover:bg-neutral-900 ${hoverScaleClass} text-white focus:ring-neutral-800`
        : `bg-white hover:bg-neutral-100 ${hoverScaleClass} text-neutral-900 focus:ring-neutral-800`;

    return (
        <button
            {...props}
            className={
                `${baseClasses} ${variantClasses} ${
                    disabled && "opacity-25 cursor-not-allowed"
                } ` + className
            }
            disabled={disabled}
        >
            {children}
        </button>
    );
}

