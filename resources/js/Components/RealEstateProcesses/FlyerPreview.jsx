import { useEffect, useRef } from "react";

/**
 * O flyer desenhado — LF-100243.
 *
 * Três modelos, os mesmos campos. O que muda é a composição, e é por isso que
 * há um componente só: o editor e a página de impressão têm de mostrar
 * exactamente a mesma coisa. Dois desenhos seriam duas verdades.
 *
 * As proporções são as de uma folha A4 de pé (1:√2) e **todas as medidas estão
 * em `cqw`** — percentagem da largura do próprio flyer. É isso que o faz caber
 * num ecrã de 390 px exactamente como cabe no papel: o desenho não se
 * reorganiza, reduz-se. Um flyer é um objeto impresso, não um ecrã, e mudar a
 * composição no telemóvel mostraria ao consultor uma coisa diferente da que vai
 * imprimir.
 */
export default function FlyerPreview({ flyer, className = "", onOverflow }) {
    const f = flyer?.fields || {};
    const specs = (f.specs || []).filter((s) => s.label || s.value);
    const hero = flyer?.hero_src;
    const template = flyer?.template || "classico";

    const Photo = ({ heightClass }) =>
        hero ? (
            <img src={hero} alt="" className={`w-full object-cover ${heightClass}`} />
        ) : (
            <div className={`w-full bg-neutral-100 flex items-center justify-center text-neutral-600 text-[2.5cqw] ${heightClass}`}>
                Sem fotografia escolhida
            </div>
        );

    const Specs = ({ dark = false }) =>
        specs.length === 0 ? null : (
            <ul className={`grid grid-cols-2 gap-[1cqw] text-[2.4cqw] ${dark ? "text-white/90 [&>li]:border-white/25" : "text-neutral-800"}`}>
                {specs.map((s, i) => (
                    <li key={i} className="flex justify-between gap-[1cqw] border-b border-black/10 pb-[0.6cqw]">
                        <span className="opacity-70">{s.label}</span>
                        <span className="font-bold">{s.value}</span>
                    </li>
                ))}
            </ul>
        );

    const Contact = ({ dark = false }) => (
        <div className={`text-[2.2cqw] ${dark ? "text-white/90" : "text-neutral-800"}`}>
            {f.contact_name && <p className="font-bold">{f.contact_name}</p>}
            <p className="opacity-80">
                {[f.contact_phone, f.contact_email].filter(Boolean).join(" · ")}
            </p>
        </div>
    );

    // **O corte não pode ser silencioso.** A folha tem `overflow-hidden` e
    // proporção de A4: um texto comprido sai do papel sem nada avisar, e o que
    // se perde é o fim do criativo — na Clássico, a linha de contacto. Em vez
    // de adivinhar um limite de caracteres que depende do modelo, da fotografia
    // e do número de características, mede-se o que está desenhado e diz-se.
    const sheetRef = useRef(null);

    useEffect(() => {
        if (!onOverflow) return undefined;
        const el = sheetRef.current;
        if (!el) return undefined;

        const measure = () => {
            // Uma folga de 2 px absorve o arredondamento sub-pixel do layout,
            // que de outra forma acusava corte em flyers que cabem.
            onOverflow(el.scrollHeight - el.clientHeight > 2);
        };

        measure();
        const ro = new ResizeObserver(measure);
        ro.observe(el);
        return () => ro.disconnect();
    });

    return (
        <div
            ref={sheetRef}
            className={`flyer-sheet bg-white text-black overflow-hidden ${className}`}
            data-flyer-template={template}
            style={{ aspectRatio: "1 / 1.414", containerType: "inline-size" }}
        >
            {template === "moderno" ? (
                <div className="relative w-full h-full">
                    {/* LF-100943 — sem fotografia, o fundo claro do marcador deixava o
                        texto branco ilegível (e «Sem fotografia escolhida» por trás do
                        texto): o moderno sem fotografia sai sobre o azul da marca. O
                        aviso de que sai sem fotografia continua no ecrã (FlyerPrint). */}
                    {hero ? (
                        <>
                            <Photo heightClass="h-full absolute inset-0" />
                            <div className="absolute inset-0 bg-gradient-to-t from-black/85 via-black/35 to-black/10" />
                        </>
                    ) : (
                        <div className="absolute inset-0 bg-brand-navy" data-flyer-no-photo />
                    )}
                    <div className="relative h-full flex flex-col justify-end p-[6cqw] gap-[2cqw] text-white">
                        {f.kicker && (
                            <span className="self-start bg-white text-black font-black uppercase tracking-wide text-[2.2cqw] px-[2cqw] py-[0.8cqw] rounded-full">
                                {f.kicker}
                            </span>
                        )}
                        <h1 className="font-black leading-tight text-[6cqw]">{f.headline}</h1>
                        {f.location_label && <p className="text-[2.8cqw] opacity-90">{f.location_label}</p>}
                        {f.price_label && <p className="font-black text-[7cqw] leading-none">{f.price_label}</p>}
                        <Specs dark />
                        {f.body && <p className="text-[2.2cqw] leading-snug opacity-90 whitespace-pre-line overflow-hidden">{f.body}</p>}
                        {f.cta && <p className="font-bold text-[2.6cqw]">{f.cta}</p>}
                        <Contact dark />
                    </div>
                </div>
            ) : template === "minimal" ? (
                <div className="w-full h-full flex flex-col p-[7cqw] gap-[3cqw]">
                    {f.kicker && <p className="uppercase tracking-[0.3em] text-[2.2cqw] text-neutral-600">{f.kicker}</p>}
                    <h1 className="font-black leading-[1.05] text-[7cqw]">{f.headline}</h1>
                    {f.location_label && <p className="text-[2.8cqw] text-neutral-600">{f.location_label}</p>}
                    <p className="font-black text-[6cqw] leading-none">{f.price_label}</p>
                    <Specs />
                    {f.body && <p className="text-[2.3cqw] leading-relaxed text-neutral-800 whitespace-pre-line overflow-hidden">{f.body}</p>}
                    <div className="mt-auto space-y-[2cqw]">
                        <Photo heightClass="h-[22cqw] rounded-lg" />
                        {f.cta && <p className="font-bold text-[2.6cqw]">{f.cta}</p>}
                        <Contact />
                    </div>
                </div>
            ) : (
                <div className="w-full h-full flex flex-col">
                    <Photo heightClass="h-[42cqw]" />
                    <div className="bg-brand-navy text-white px-[6cqw] py-[2.5cqw] flex flex-wrap items-baseline justify-between gap-[2cqw]">
                        {f.kicker && <span className="uppercase tracking-wide font-bold text-[2.4cqw]">{f.kicker}</span>}
                        <span className="font-black text-[5cqw] leading-none">{f.price_label}</span>
                    </div>
                    <div className="flex-1 flex flex-col gap-[2.5cqw] p-[6cqw]">
                        <h1 className="font-black leading-tight text-[5cqw]">{f.headline}</h1>
                        {f.location_label && <p className="text-[2.6cqw] text-neutral-600">{f.location_label}</p>}
                        <Specs />
                        {f.body && <p className="text-[2.3cqw] leading-relaxed text-neutral-800 whitespace-pre-line overflow-hidden">{f.body}</p>}
                        <div className="mt-auto space-y-[1.5cqw]">
                            {f.cta && <p className="font-bold text-[2.6cqw]">{f.cta}</p>}
                            <Contact />
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
