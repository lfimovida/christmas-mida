import InputError from "./InputError";

export default function TitleWithErrorInput({
    title,
    errorMessage = null,
    optional = false,
    titleColor= "text-primary",
    hideError = false,
    disabled,
    noUppercase = false,
    // LF-1136 — id do campo a que o título pertence. Com ele o título sai
    // como <label htmlFor>, o que dá nome acessível ao input (leitores de
    // ecrã) e faz o clique no título focar o campo. Sem ele fica o <span> de
    // sempre — nenhum dos outros usos muda.
    htmlFor = null
}) {
    const uppercaseClass = noUppercase ? '' : 'uppercase';
    const TitleTag = htmlFor ? 'label' : 'span';
    return (
        <div>
            {title && (
                <div className="inline-flex">
                    <TitleTag htmlFor={htmlFor || undefined} className={`${uppercaseClass} font-bold ${titleColor} ${disabled && 'opacity-50'}`}>
                        {title}{!optional && (
                        <span className={`text-accent-ink ${uppercaseClass} font-bold ${disabled && 'opacity-50'}`}>
                        *
                        </span>)}
                    </TitleTag>
                </div>
            )}
            {!hideError &&
                <InputError message={errorMessage} />
            }
        </div>
    );
}
