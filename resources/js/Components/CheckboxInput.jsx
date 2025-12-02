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
                className={`rounded border-gray-300 text-primary shadow-sm focus:ring-primary bg-gray-100 p-3 checked:bg-primary ${!props.disabled && 'cursor-pointer'} ${className}`}
                ref={input}
            />
            <span className={labelTextColor + " text-normal text-black "}>
                {labelName ?? name}
            </span>
        </div>
    );
});
