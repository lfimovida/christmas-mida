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
        // The "nobody" option used to render as a blank line, indistinguishable
        // from a rendering glitch — client feedback 2026-07-29 on the default-GC
        // selector. Every caller names what empty means for that field, because
        // "Sem Supervisor(a) atribuído(a)" and "Sem Gestor(a) de Crédito
        // atribuído(a)" are not interchangeable. The default is only a floor for
        // a caller that forgets; it should not be relied on.
        emptyLabel = "Sem atribuição",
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
                className="border-none focus:ring-0 rounded-full h-full mt-1 block w-full bg-primary-light text-black "
            >
                <option value="">{emptyLabel}</option>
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
