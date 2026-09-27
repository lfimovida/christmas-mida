import { forwardRef, useRef } from "react";

export default forwardRef(function CheckboxInput(
    { className = "", labelTextColor = "", name, labelName,  ...props },
    ref
) {
    const input = ref ? ref : useRef();

    // LF-100369 C2 — o texto era um <span onClick>: a caixa não tinha nome
    // acessível. Um <label> à volta dá nome e o clique no texto de graça.
    return (
        <label className="inline-flex items-center gap-2 min-h-11">
            <input
                {...props}
                type="checkbox"
                className={`rounded border-gray-300 text-primary shadow-sm focus:ring-primary bg-gray-100 p-3 checked:bg-primary ${!props.disabled && 'cursor-pointer'} ${props.disabled ? 'opacity-50 cursor-not-allowed' : ''} ${className}`}
                ref={input}
            />
            <span
                className={`${labelTextColor || "text-black"} text-normal ${props.disabled ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer select-none'}`}
            >
                {labelName ?? name}
            </span>
        </label>
    );
});
