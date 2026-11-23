import { useEffect, useId, useRef, useState } from "react";
import { LANGUAGES } from "@/i18n/core";
import { useClientPageLanguage } from "@/i18n/useClientPageLanguage";
import { cn } from "@/lib/utils";

// LF-1814 — «🌐 Português ▾» no topo do cartão das páginas do cliente.
// Botão de 44 px; a lista funciona com teclado (setas, Home/End, Enter, Esc).
// Com só o português ligado (sem a flag) não desenha nada.

const Globe = () => (
    <svg aria-hidden="true" viewBox="0 0 24 24" className="h-4 w-4" fill="none" stroke="currentColor" strokeWidth="2">
        <circle cx="12" cy="12" r="9" />
        <path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18" />
    </svg>
);

export default function LanguagePicker({ className }) {
    const { lang, enabled, setLanguage } = useClientPageLanguage();
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);
    const rootRef = useRef(null);
    const listRef = useRef(null);
    const buttonRef = useRef(null);
    const id = useId();

    useEffect(() => {
        if (!open) return undefined;
        const onDown = (e) => {
            if (rootRef.current && !rootRef.current.contains(e.target)) setOpen(false);
        };
        document.addEventListener("mousedown", onDown);
        listRef.current?.focus();
        return () => document.removeEventListener("mousedown", onDown);
    }, [open]);

    if (enabled.length < 2) return null;

    const openList = () => {
        setActive(Math.max(0, enabled.indexOf(lang)));
        setOpen(true);
    };
    const choose = (l) => {
        setLanguage(l);
        setOpen(false);
        buttonRef.current?.focus();
    };
    const onListKey = (e) => {
        if (e.key === "ArrowDown") { e.preventDefault(); setActive((a) => (a + 1) % enabled.length); }
        else if (e.key === "ArrowUp") { e.preventDefault(); setActive((a) => (a - 1 + enabled.length) % enabled.length); }
        else if (e.key === "Home") { e.preventDefault(); setActive(0); }
        else if (e.key === "End") { e.preventDefault(); setActive(enabled.length - 1); }
        else if (e.key === "Enter" || e.key === " ") { e.preventDefault(); choose(enabled[active]); }
        else if (e.key === "Escape" || e.key === "Tab") { setOpen(false); if (e.key === "Escape") buttonRef.current?.focus(); }
    };

    return (
        <div ref={rootRef} className={cn("relative", className)}>
            <button
                ref={buttonRef}
                type="button"
                aria-haspopup="listbox"
                aria-expanded={open}
                aria-controls={`${id}-list`}
                aria-label={`Língua da página / Page language: ${LANGUAGES[lang].label}`}
                onClick={() => (open ? setOpen(false) : openList())}
                onKeyDown={(e) => { if (e.key === "ArrowDown" && !open) { e.preventDefault(); openList(); } }}
                className="inline-flex min-h-11 items-center gap-2 rounded-full border border-neutral-300 bg-white px-3.5 text-sm font-semibold text-neutral-900 hover:bg-neutral-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900"
            >
                <Globe />
                {LANGUAGES[lang].label}
                <span aria-hidden="true">▾</span>
            </button>
            {open && (
                <ul
                    ref={listRef}
                    id={`${id}-list`}
                    role="listbox"
                    tabIndex={-1}
                    aria-activedescendant={`${id}-opt-${enabled[active]}`}
                    onKeyDown={onListKey}
                    className="absolute right-0 top-full z-20 mt-1.5 min-w-[200px] rounded-lg border border-neutral-300 bg-white p-1.5 shadow-lg focus:outline-none"
                >
                    {enabled.map((l, i) => (
                        <li
                            key={l}
                            id={`${id}-opt-${l}`}
                            role="option"
                            aria-selected={l === lang}
                            lang={l === "pt" ? "pt-PT" : l}
                            onClick={() => choose(l)}
                            onMouseEnter={() => setActive(i)}
                            className={cn(
                                "flex min-h-11 cursor-pointer items-center justify-between gap-3 rounded-lg px-3 text-sm text-neutral-900",
                                i === active && "bg-neutral-100",
                                l === lang && "font-bold",
                            )}
                        >
                            {LANGUAGES[l].label}
                            {LANGUAGES[l].note && <small className="text-neutral-600">{LANGUAGES[l].note}</small>}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
