import InputError from "./InputError";

export default function TitleWithErrorInput({
    title,
    errorMessage = null,
    optional = false,
    titleColor= "text-primary",
    hideError = false,
    disabled,
    noUppercase = false
}) {
    const uppercaseClass = noUppercase ? '' : 'uppercase';
    return (
        <div>
            {title && (
                <div className="inline-flex">
                    <span className={`${uppercaseClass} font-bold ${titleColor} ${disabled && 'opacity-50'}`}>
                        {title}{!optional && (
                        <span className={`text-accent ${uppercaseClass} font-bold ${disabled && 'opacity-50'}`}>
                        *
                        </span>)}
                    </span>
                </div>
            )}
            {!hideError &&
                <InputError message={errorMessage} />
            }
        </div>
    );
}
