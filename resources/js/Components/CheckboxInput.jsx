import { forwardRef, useRef } from "react";

export default forwardRef(function CheckboxInput(
    { className = "", labelTextColor = "", name, ...props },
    ref
) {
    const input = ref ? ref : useRef();

    return (
        <div className="inline-flex items-center gap-2">
            <input
                {...props}
                type="checkbox"
                className={
                    "rounded border-gray-300 text-lf-blue shadow-sm focus:ring-lf-blue cursor-pointer bg-gray-100 p-3 checked:bg-lf-blue " +
                    className
                }
                ref={input}
            />
            <span className={labelTextColor + " text-normal text-black "}>{name}</span>
        </div>
    );
});
