export default function TitleInput({
    title,
    titleColor = "text-lf-blue",
    disabled,
}) {
    return (
        <span
            className={`uppercase font-bold ${titleColor} ${
                disabled && "opacity-50"
            }`}
        >
            {title}
        </span>
    );
}
