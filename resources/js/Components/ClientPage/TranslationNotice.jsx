import { useClientPageLanguage } from "@/i18n/useClientPageLanguage";

// LF-1814 — o aviso azul quando a página está noutra língua: a tradução é uma
// comodidade e o texto em português é o que vale. Em português não desenha nada.
const TEXT = {
    en: {
        body: "This page has been translated for your convenience. The Portuguese text is the one that applies.",
        back: "View in Portuguese",
    },
};

export default function TranslationNotice({ className = "" }) {
    const { lang, setLanguage } = useClientPageLanguage();
    if (lang === "pt" || !TEXT[lang]) return null;
    return (
        <div role="note" className={`flex items-start gap-3 rounded-lg bg-blue-50 px-4 py-3.5 text-sm leading-relaxed text-blue-900 ${className}`}>
            <span aria-hidden="true" className="text-lg leading-tight">ⓘ</span>
            <p>
                {TEXT[lang].body}{" "}
                <button
                    type="button"
                    onClick={() => setLanguage("pt")}
                    lang="pt-PT"
                    className="inline-flex min-h-11 items-center font-bold underline sm:min-h-0"
                >
                    {TEXT[lang].back}
                </button>
            </p>
        </div>
    );
}
