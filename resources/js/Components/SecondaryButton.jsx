export default function SecondaryButton({
    type = "button",
    className = "",
    disabled,
    children,
    ...props
}) {
    return (
        <button
            {...props}
            type={type}
            className={
                `inline-flex items-center px-4 py-2 bg-secondary hover:bg-secondary-hover hover:scale-105 border border-transparent rounded-3xl font-semibold text-white focus:outline-none focus:ring-2 focus:ring-secondary focus:ring-offset-2 transition-all duration-500 ease-in-out ${
                    disabled && "opacity-25"
                } ` + className
            }
            disabled={disabled}
        >
            {children}
        </button>
    );
}
