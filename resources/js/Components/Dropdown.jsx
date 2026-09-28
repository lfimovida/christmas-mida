import { useState, createContext, useContext, useEffect, useId, useRef } from "react";
import { Link } from "@inertiajs/react";
import { Transition } from "@headlessui/react";

const DropDownContext = createContext();

const Dropdown = ({ children }) => {
    const [open, setOpen] = useState(false);
    const containerRef = useRef(null);
    const triggerRef = useRef(null);
    const contentId = useId();

    const toggleOpen = () => {
        setOpen((previousState) => !previousState);
    };

    // LF-100369 B2/M16 — Esc fecha e devolve o foco ao gatilho; um toque fora
    // fecha mesmo quando cai em cima de algo com z-index maior (o aviso de
    // cookies, z-60, ficava por cima da camada de fecho, z-40).
    useEffect(() => {
        if (!open) return undefined;

        const onKey = (e) => {
            if (e.key === "Escape") {
                setOpen(false);
                triggerRef.current?.focus();
            }
        };
        const onPointer = (e) => {
            if (containerRef.current && !containerRef.current.contains(e.target)) {
                setOpen(false);
            }
        };

        document.addEventListener("keydown", onKey);
        document.addEventListener("pointerdown", onPointer);

        return () => {
            document.removeEventListener("keydown", onKey);
            document.removeEventListener("pointerdown", onPointer);
        };
    }, [open]);

    return (
        <DropDownContext.Provider value={{ open, setOpen, toggleOpen, triggerRef, contentId }}>
            <div ref={containerRef} className="relative">{children}</div>
        </DropDownContext.Provider>
    );
};

// LF-100369 B2 — o gatilho era um <div onClick> de 24×24, fora da ordem do Tab
// e sem nome: o menu da conta (Perfil, Terminar Sessão) só abria com o rato.
// Agora é um <button> de 44×44 com nome e aria-expanded (padrão «disclosure»).
const Trigger = ({ children, label = "Menu", className = "" }) => {
    const { open, toggleOpen, triggerRef, contentId } = useContext(DropDownContext);

    return (
        <button
            ref={triggerRef}
            type="button"
            onClick={toggleOpen}
            aria-label={label}
            aria-expanded={open}
            aria-controls={contentId}
            className={`inline-flex items-center justify-center min-w-11 min-h-11 rounded-full focus:outline-none focus-visible:ring-2 focus-visible:ring-accent ${className}`}
        >
            {children}
        </button>
    );
};

const Content = ({
    align = "right",
    width = "48",
    contentClasses = "py-1 bg-white",
    children,
}) => {
    const { open, setOpen, contentId } = useContext(DropDownContext);

    let alignmentClasses = "origin-top";

    if (align === "left") {
        alignmentClasses = "ltr:origin-top-left rtl:origin-top-right start-0";
    } else if (align === "right") {
        alignmentClasses = "ltr:origin-top-right rtl:origin-top-left end-0";
    }

    let widthClasses = "";

    if (width === "48") {
        widthClasses = "w-48";
    }

    return (
        <>
            <Transition
                show={open}
                enter="transition ease-out duration-200"
                enterFrom="opacity-0 scale-95"
                enterTo="opacity-100 scale-100"
                leave="transition ease-in duration-75"
                leaveFrom="opacity-100 scale-100"
                leaveTo="opacity-0 scale-95"
            >
                <div
                    id={contentId}
                    className={`absolute z-[70] mt-2 rounded-lg shadow-lg ${alignmentClasses} ${widthClasses}`}
                    onClick={() => setOpen(false)}
                >
                    <div
                        className={
                            `rounded-lg ring-1 ring-black ring-opacity-5 ` +
                            contentClasses
                        }
                    >
                        {children}
                    </div>
                </div>
            </Transition>
        </>
    );
};

const DropdownLink = ({
    className = "",
    children,
    disabled = false,
    ...props
}) => {
    const baseClasses =
        "block w-full px-4 py-3 text-start text-sm leading-5 transition duration-150 ease-in-out ";

    const activeClasses =
        "text-black hover:bg-neutral-50 focus:outline-none focus:bg-neutral-50 focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-accent";
    const disabledClasses = "cursor-not-allowed";

    return (
        <>
            {disabled ? (
                <span
                    className={`${baseClasses} ${disabledClasses} ${className}`}
                    aria-disabled="true"
                >
                    {children}
                </span>
            ) : (
                <Link
                    {...props}
                    className={`${baseClasses} ${activeClasses} ${className}`}
                >
                    {children}
                </Link>
            )}
        </>
    );
};

Dropdown.Trigger = Trigger;
Dropdown.Content = Content;
Dropdown.Link = DropdownLink;

export default Dropdown;
