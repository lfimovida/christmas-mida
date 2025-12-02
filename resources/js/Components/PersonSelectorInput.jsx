import { forwardRef, useEffect, useRef } from "react";
import TitleWithErrorInput from "./TitleWithErrorInput";

export default forwardRef(function PersonSelectorInput(
    {
        title = null,
        people = [],
        showRole = false,
        isFocused = false,
        optional = false,
        errorMessage = null,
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
            <TitleWithErrorInput title={title} optional={optional} errorMessage={errorMessage}/>


            <select
                {...props}
                ref={input}
                className="border-none focus:ring-0 rounded-3xl h-full mt-1 block w-full bg-primary-light text-black "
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
