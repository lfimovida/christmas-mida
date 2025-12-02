export default function TertiaryButton({
    className = "",
    disabled,
    children,
    ...props
}) {
    return (
        <button
            {...props}
            className={
                `inline-flex items-center px-4 py-2 bg-accent hover:bg-accent-hover hover:px-6 border border-transparent rounded-3xl font-semibold text-white text-lg focus:outline-none focus:ring-2 focus:ring-accent focus:ring-offset-2 transition-all duration-500 ease-in-out ${
                    disabled && "opacity-25 cursor-not-allowed"
                } ` + className
            }
            disabled={disabled}
        >
            {children}
        </button>
    );
}

