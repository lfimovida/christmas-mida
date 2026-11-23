// LF-100389 — a barra de separadores dos detalhes (imobiliário, LF-1771; proposta
// de seguro e apólice). Vive dentro de <Tabs> (Radix: setas, Home/End, foco).
// Abaixo de 1024 desliza na horizontal e fica colada ao topo ao fazer scroll
// (z-20: por baixo dos diálogos, z-50). O número ao lado do nome só aparece
// quando há alguma coisa a tratar.
import { TabsList, TabsTrigger } from "@/Components/ui/tabs";

export default function DetailTabsBar({ id, tabs, available, badges = {}, ariaLabel, testIdPrefix, badgeLabel = (n) => `${n} por tratar` }) {
    return (
        <div id={id} className="-mx-2 px-2 overflow-x-auto scroll-mt-4 max-lg:sticky max-lg:top-0 max-lg:z-20 max-lg:bg-secondary max-lg:py-2">
            <TabsList aria-label={ariaLabel} className="w-max min-w-full sm:min-w-0 justify-start bg-white shadow-sm">
                {tabs.filter((t) => available.includes(t.id)).map((t) => (
                    <TabsTrigger key={t.id} value={t.id} className="px-4 gap-2 hover:text-neutral-900 data-[state=active]:bg-neutral-800 data-[state=active]:text-white" data-testid={`${testIdPrefix}${t.id}`}>
                        {t.label}
                        {badges[t.id] > 0 && (
                            <span className="inline-flex items-center justify-center min-w-5 h-5 px-1.5 rounded-full bg-accent text-accent-foreground text-xs font-bold" aria-label={badgeLabel(badges[t.id], t.id)}>{badges[t.id]}</span>
                        )}
                    </TabsTrigger>
                ))}
            </TabsList>
        </div>
    );
}
