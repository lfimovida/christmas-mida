import InputError from "./InputError";

export default function TitleWithErrorInput({
    title,
    errorMessage = null,
    optional = false,
    titleColor= "text-lf-blue",
    hideError = false,
    disabled
}) {
    return (
        <div>
            {title && (
                <div className="inline-flex">
                    <span className={`uppercase font-bold ${titleColor} ${disabled && 'opacity-50'}`}>
                        {title}
                    </span>
                    {!optional && (
                        <span className={`text-lf-orange uppercase font-bold ${disabled && 'opacity-50'}`}>
                            *
                        </span>
                    )}
                </div>
            )}
            {!hideError &&
                <InputError message={errorMessage} />
            }
        </div>
    );
}
