export default function InputError({ message, className = "", ...props }) {
    return message ? (
        <p
            {...props}
            className={"font-semibold text-red-400 text-sm mb-1 " + className}
        >
            {message}
        </p>
    ) : null;
}
