import { forwardRef, useEffect, useRef } from "react";

export default forwardRef(function PersonSelectorInput(
    {
        title = null,
        people = [],
        showRole = false,
        isFocused = false,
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
            {title && (
                <div className="inline-flex">
                    <span className="text-lf-blue uppercase font-bold">
                        {title}
                    </span>
                    {!optional && (
                        <span className="text-lf-orange uppercase font-bold">
                            *
                        </span>
                    )}
                </div>
            )}

            <select
                {...props}
                ref={input}
                className="border-none focus:ring-0 rounded-3xl h-full mt-1 block w-full bg-lf-light-gray text-black "
            >
                <option value=""></option>
                {people.map((person, i) => (
                    <option key={i} value={person.id}>
                        {person.name}
                        {showRole && ` - ${person.role}`}
                    </option>
                ))}
            </select>
        </div>
    );
});
