export default function InputError({ message, className = "", ...props }) {
    return message ? (
        <p
            {...props}
            className={"font-semibold text-red-400 text-xs mb-1 " + className}
        >
            {message}
        </p>
    ) : null;
}
