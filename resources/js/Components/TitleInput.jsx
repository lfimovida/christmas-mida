export default function TitleInput({
    title,
    titleColor = "text-primary",
    disabled,
}) {
    return (
        <span
            className={`uppercase font-bold ${titleColor} ${
                disabled && "opacity-50 cursor-not-allowed"
            }`}
        >
            {title}
        </span>
    );
}
