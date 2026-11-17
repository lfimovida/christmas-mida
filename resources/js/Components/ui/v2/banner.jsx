import * as React from "react";
import { AlertCircle, AlertTriangle, CheckCircle2, Clock, Info } from "lucide-react";
import { cn } from "@/lib/utils";
import { ActionButton } from "./action-button";

// LF-100729 (Plataforma 2.0) — o aviso dentro de uma página ou de um cartão
// (Figma DS · Avisos e janelas 703-6060, «Banner»: consentimento em falta,
// documentos completos, prazo a terminar; Crédito · Processo 231-7783: «À
// espera do cliente há 7 dias … Ligar ao Rui»). O Figma diz: nunca mais do que
// um por cartão.
//
// Tons: positive · caution · negative · info · accent. Fundo suave do tom,
// ícone e título na cor forte do tom, texto em `fg-primary` (o contraste de
// cada par está testado com os valores do design-tokens.js). O ícone é
// decorativo; o tom diz-se pelas palavras do título, nunca só pela cor.
//
// Uma ação opcional à direita (`actionLabel` + `href` ou `onAction`), com a
// mesma cápsula do ActionRow.
//
// Sem papel ARIA por omissão: um aviso que já está na página quando ela abre
// não é uma notícia. `live="polite"` (role=status) ou `live="assertive"`
// (role=alert) só para avisos que aparecem depois de uma ação. Atenção: alguns
// leitores de ecrã não anunciam uma região «polite» que já chega com texto;
// para isso, monte o Banner vazio e encha-o depois, ou use `assertive`: um
// Banner sem título, texto nem ação deixa só a região viva no DOM.

export const BANNER_TONES = {
    positive: { box: "bg-surface-positive-subtle", ink: "text-fg-positive", Icon: CheckCircle2 },
    caution: { box: "bg-surface-caution-subtle", ink: "text-fg-caution", Icon: AlertTriangle },
    negative: { box: "bg-surface-negative-subtle", ink: "text-fg-negative", Icon: AlertCircle },
    info: { box: "bg-surface-info-subtle", ink: "text-fg-info", Icon: Info },
    accent: { box: "bg-surface-accent-subtle", ink: "text-fg-accent", Icon: Clock },
};

const LIVE_ROLE = { polite: "status", assertive: "alert" };

const hasContent = (v) => v != null && v !== false && v !== "";

const Banner = React.forwardRef(
    ({ tone = "info", title, children, actionLabel, href, onAction, actionAriaLabel, live, icon, className, ...props }, ref) => {
        // «constructor»/«toString» não são tons (caem em info); hasOwnProperty.call
        // e não Object.hasOwn, que rebenta o render no iOS < 15.4
        const t = Object.prototype.hasOwnProperty.call(BANNER_TONES, tone) ? BANNER_TONES[tone] : BANNER_TONES.info;
        if (!hasContent(title) && !hasContent(children) && !actionLabel) {
            // vazio: só a região viva fica no DOM (sem caixa nem ícone), para o
            // texto que chegar depois ser anunciado
            return <div ref={ref} role={LIVE_ROLE[live]} data-empty="" className={className} {...props} />;
        }
        // como no EmptyState: sem `icon` → o do tom; `icon={null}`/`false` → nenhum
        const Icon = icon === undefined ? t.Icon : icon;
        return (
            <div
                ref={ref}
                role={LIVE_ROLE[live]}
                className={cn("flex flex-col gap-3 rounded-lg px-4 py-3 sm:flex-row sm:items-center", t.box, className)}
                {...props}
            >
                <div className="flex min-w-0 flex-1 items-start gap-2.5">
                    {Icon && <Icon aria-hidden="true" className={cn("mt-0.5 h-4 w-4 shrink-0", t.ink)} />}
                    <div className="min-w-0">
                        {hasContent(title) && <p className={cn("text-sm font-semibold leading-5", t.ink)}>{title}</p>}
                        {hasContent(children) && <div className="text-xs leading-5 text-fg-primary">{children}</div>}
                    </div>
                </div>
                {actionLabel && (
                    <ActionButton
                        href={href}
                        onClick={href ? undefined : onAction}
                        aria-label={actionAriaLabel}
                        // no telemóvel, por baixo do texto e alinhado com ele (ícone 16 px + 10 px)
                        className="ml-[1.625rem] self-start bg-surface-raised hover:bg-surface-muted sm:ml-0 sm:self-auto"
                    >
                        {actionLabel}
                    </ActionButton>
                )}
            </div>
        );
    },
);
Banner.displayName = "Banner";

export { Banner };
