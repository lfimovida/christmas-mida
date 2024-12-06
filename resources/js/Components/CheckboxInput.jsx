import { forwardRef, useRef } from "react";

export default forwardRef(function CheckboxInput(
    { className = "", name, ...props },
    ref
) {
    const input = ref ? ref : useRef();

    return (
        <div className="inline-flex items-center gap-2">
            <input
                {...props}
                className="rounded-sm border-none bg-lf-light-gray size-6"
                type="checkbox"
                ref={input}
            />
            <span className="text-normal text-black ">{name}</span>
        </div>
    );
});
