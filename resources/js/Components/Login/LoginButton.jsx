export default function LoginButton({
    className = "",
    disabled,
    children,
    ...props
}) {
    return (
        <button
            {...props}
            className={
                `inline-flex items-center px-[60px] py-[10px] bg-orange-600 border border-transparent rounded-full font-black text-md text-white uppercase tracking-widest focus:outline-none transition ease-in-out duration-150 ${
                    disabled && "opacity-25"
                } ` + className
            }
            disabled={disabled}
        >
            {children}
        </button>
    );
}
