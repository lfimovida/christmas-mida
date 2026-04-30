import { forwardRef, useRef } from "react";

export default forwardRef(function CheckboxInput(
    { className = "", labelTextColor = "", name, labelName,  ...props },
    ref
) {
    const input = ref ? ref : useRef();

    return (
        <div className="inline-flex items-center gap-2">
            <input
                {...props}
                type="checkbox"
                className={`rounded border-gray-300 text-primary shadow-sm focus:ring-primary bg-gray-100 p-3 checked:bg-primary ${!props.disabled && 'cursor-pointer'} ${props.disabled ? 'opacity-60 cursor-not-allowed' : ''} ${className}`}
                ref={input}
            />
            <span
                className={`${labelTextColor || "text-black"} text-normal ${props.disabled ? 'opacity-60 cursor-not-allowed' : 'cursor-pointer select-none'}`}
                onClick={() => { if (!props.disabled) input.current?.click(); }}
            >
                {labelName ?? name}
            </span>
        </div>
    );
});
