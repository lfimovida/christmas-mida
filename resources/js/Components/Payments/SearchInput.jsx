import { forwardRef, useEffect, useRef } from "react";
import TitleWithErrorInput from "../TitleWithErrorInput";
import { SearchIcon } from "../Icons";

export default forwardRef(function SearchInput(
    {
        type = "text",
        className = "",
        isFocused = false,
        errorMessage = null,
        title = null,
        titleColor = "text-primary",
        optional = false,
        ...props
    },
    ref
) {
    const input = ref ? ref : useRef();

    useEffect(() => {
        if (isFocused) {
            input.current.focus();
        }
    }, [isFocused]);

    return (
        <div className="flex flex-col">
            <TitleWithErrorInput
                title={title}
                errorMessage={errorMessage}
                optional={optional}
                titleColor={titleColor}
            />
            <SearchIcon className="absolute right-5 top-5 text-accent-ink" />
            <input
                {...props}
                type={type}
                className={
                    className +
                    " rounded-full h-full mt-1 p-4 block w-full bg-white text-black placeholder:text-neutral-600" +
                    " " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-0 "
                        : "border-none focus:border-none focus:ring-0 ")
                }
                ref={input}
            />
        </div>
    );
});
