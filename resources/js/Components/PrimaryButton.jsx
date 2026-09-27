export default function PrimaryButton({
    className = "",
    disabled,
    disableHoverScale = false,
    children,
    ...props
}) {
    return (
        <button
            {...props}
            className={
                `inline-flex items-center justify-center px-4 py-2 bg-accent hover:bg-accent-hover ${
                    !disableHoverScale && "hover:scale-105"
                } border border-transparent rounded-3xl font-semibold text-accent-foreground  focus:outline-none focus:ring-2 focus:ring-accent focus:ring-offset-2 transition-all duration-500 ease-in-out ${
                    disabled && "opacity-25 cursor-not-allowed"
                } ` + className
            }
            disabled={disabled}
        >
            {children}
        </button>
    );
}
