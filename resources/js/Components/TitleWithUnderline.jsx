/**
 * TitleWithUnderline Component
 *
 * Componente de título com traço decorativo por baixo.
 * O traço é centrado e tem a cor primary, ajustando-se ao tamanho do título.
 *
 * @param {string} title - Texto do título
 * @param {string} titleColor - Cor do texto (default: text-neutral-800)
 * @param {string} size - Tamanho do texto (default: text-2xl)
 * @param {string} className - Classes adicionais para o container
 * @param {string} underlineWidth - Largura do traço (default: 'w-1/2' - metade do texto)
 * @param {string} underlineThickness - Espessura do traço (default: 'h-1')
 * @param {string} maxWidth - Largura máxima do título para permitir quebra de linha (default: 'max-w-2xl')
 */
export default function TitleWithUnderline({
    title,
    titleColor = "text-secondary-light",
    size = "text-2xl sm:text-3xl md:text-4xl",
    className = "",
    underlineWidth = "w-1/2",
    underlineThickness = "h-1",
    maxWidth = "max-w-2xl",
}) {
    return (
        <div className={`flex flex-col items-center ${className}`}>
            <h2 className={`font-black uppercase ${size} ${titleColor} text-center ${maxWidth}`}>
                {title}
            </h2>
            <div
                className={`${underlineWidth} ${underlineThickness} bg-primary mt-2`}
            />
        </div>
    );
}

