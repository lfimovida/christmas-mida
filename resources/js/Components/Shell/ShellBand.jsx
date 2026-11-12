import { Link } from "@inertiajs/react";
import { useState } from "react";
import { BookOpen, LifeBuoy, Mail, Plus, UserPlus } from "lucide-react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import Breadcrumbs from "@/Components/Breadcrumbs";
import Dropdown from "@/Components/Dropdown";
import { BellIcon } from "@/Components/Icons";
import NewsContainer from "@/Components/NewsContainer";
import { cn } from "@/lib/utils";

// LF-1683 (Plataforma 2.0, B1) — a banda escura no topo de cada página
// (Figma Padrões · Anatomia de uma página 259-1156; Início por cargo 231-7768):
// logo, data, «+ Novo», manual, email dos processos, notificações e conta numa
// linha; por baixo, a saudação na página inicial ou as migalhas nas outras.
//
// Só aparece com a flag `features.platformV2Shell` (PLATFORM_V2_SHELL_ENABLED);
// o AuthenticatedLayout decide e passa-lhe os MESMOS valores e as MESMAS
// entradas do menu da conta que o cabeçalho de hoje usa — a banda não decide
// acessos por si.
//
// «+ Novo» só oferece o que já tem guarda no servidor e é igual para a página
// de hoje: «Novo ticket» (o botão do topo de hoje, para todos) e «Criar
// utilizador» (`canRegisterStaff`, a guarda de /equipa/criar). Leads e
// propostas entram com o menu por modo (B2), que lê as capacidades.
// A pesquisa global não existe hoje (não há um endpoint comum): fica para um
// card próprio, para não abrir dados novos.

const ICON_BUTTON =
    "relative inline-flex min-h-11 min-w-11 items-center justify-center rounded-full text-fg-on-band transition-colors duration-150 motion-reduce:transition-none hover:bg-surface-on-band-hover focus:outline-none focus-visible:ring-2 focus-visible:ring-surface-accent";

const BADGE =
    "absolute right-1 top-1 flex h-5 min-w-5 items-center justify-center rounded-full bg-surface-accent px-1 text-xs font-bold text-fg-on-accent";

/** A hora em Lisboa (a mesma referência da data por extenso). */
function lisbonHour(date) {
    try {
        return Number(new Intl.DateTimeFormat("en-GB", { hour: "numeric", hourCycle: "h23", timeZone: "Europe/Lisbon" }).format(date));
    } catch {
        return date.getHours();
    }
}

/** «Bom dia» / «Boa tarde» / «Boa noite», pela hora de Lisboa. */
export function greetingFor(date = new Date()) {
    const h = lisbonHour(date);
    if (h >= 5 && h < 12) return "Bom dia";
    if (h >= 12 && h < 20) return "Boa tarde";
    return "Boa noite";
}

/** Primeiro nome («Pedro Almeida Santos» → «Pedro»). */
export function firstName(fullName) {
    return String(fullName ?? "").trim().split(/\s+/)[0] ?? "";
}

/** Iniciais do avatar: primeira letra do primeiro e do último nome. */
export function initials(fullName) {
    const parts = String(fullName ?? "").trim().split(/\s+/).filter(Boolean);
    if (parts.length === 0) return "";
    const first = parts[0].match(/\p{L}/u)?.[0] ?? "";
    const last = parts.length > 1 ? parts[parts.length - 1].match(/\p{L}/u)?.[0] ?? "" : "";
    return (first + last).toUpperCase();
}

/** «terça, 10 de novembro de 2026». */
export function longDate(date = new Date()) {
    try {
        return new Intl.DateTimeFormat("pt-PT", { weekday: "long", day: "numeric", month: "long", year: "numeric", timeZone: "Europe/Lisbon" }).format(date);
    } catch {
        return "";
    }
}

// O menu «+ Novo» tem 192 px (w-48). O «+» muda de sítio conforme os ícones
// que cada cargo vê à direita dele, por isso o lado para onde o menu abre
// decide-se ao abrir, pela posição real do botão: para a direita se couber,
// senão para a esquerda, senão o lado com mais espaço (Vitor, #992: a 360 px
// abria cortado à esquerda; com menos ícones, à esquerda passava a cortar
// do lado direito).
const MENU_PX = 192;
const MARGEM_PX = 8;
export function novoMenuAlign(rect, viewportWidth) {
    if (!rect || !viewportWidth) return "right";
    if (rect.left + MENU_PX <= viewportWidth - MARGEM_PX) return "left";
    if (rect.right - MENU_PX >= MARGEM_PX) return "right";
    return viewportWidth - rect.left >= rect.right ? "left" : "right";
}

export default function ShellBand({
    user,
    isHomepage = false,
    showNews = false,
    unreadCount = 0,
    bellLabel = "Notificações",
    showNotifications = true,
    showProcessEmail = false,
    emailUnread = 0,
    emailLabel = "Email dos processos",
    accountMenuLabel = "Menu da conta",
    accountBadge = 0,
    accountEntries = null,
    canRegisterStaff = false,
    onNewTicket = () => {},
    now = new Date(),
}) {
    const [novoAlign, setNovoAlign] = useState("left");
    const medirNovo = (e) => {
        const r = e.currentTarget.querySelector("button")?.getBoundingClientRect();
        if (r) setNovoAlign(novoMenuAlign(r, window.innerWidth));
    };
    return (
        <header data-testid="shell-band" className="w-full bg-surface-band text-fg-on-band">
            <div className="px-4 pb-4 pt-3 sm:px-8 sm:pb-5 sm:pt-4 lg:px-10">
                <div className="flex items-center gap-2 sm:gap-3">
                    <Link href={route("homepage")} aria-label="Página inicial" className="mr-auto rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-surface-accent">
                        <ApplicationLogo src="img/logo.png" className="h-9 w-auto sm:h-10" />
                    </Link>

                    <span className="hidden text-xs text-fg-on-band-secondary lg:inline">{longDate(now)}</span>

                    {/* `header-ticket`: o passo «Pedir ajuda» da visita guiada aponta
                        para aqui (o «Novo ticket» vive neste menu). No telemóvel só
                        o «+», para a linha caber em 360 px. */}
                    <div data-tour="header-ticket" className="inline-flex" onPointerDownCapture={medirNovo} onKeyDownCapture={medirNovo} onClickCapture={medirNovo}>
                    <Dropdown>
                        <Dropdown.Trigger
                            label="Novo"
                            className="min-h-9 gap-1 bg-surface-on-band px-2 text-sm font-semibold text-fg-on-band hover:bg-surface-on-band-hover focus-visible:ring-surface-accent sm:px-3"
                        >
                            <Plus className="h-4 w-4" aria-hidden="true" />
                            <span className="hidden sm:inline">Novo</span>
                        </Dropdown.Trigger>
                        <Dropdown.Content align={novoAlign}>
                            <button
                                type="button"
                                onClick={onNewTicket}
                                className="flex w-full items-center gap-2 px-4 py-3 text-start text-sm leading-5 text-black hover:bg-neutral-50 focus:bg-neutral-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-accent"
                            >
                                <LifeBuoy className="h-4 w-4" aria-hidden="true" /> Novo ticket
                            </button>
                            {canRegisterStaff && (
                                <Dropdown.Link href={route("staff.create")} className="flex items-center gap-2">
                                    <UserPlus className="h-4 w-4" aria-hidden="true" /> Criar utilizador
                                </Dropdown.Link>
                            )}
                        </Dropdown.Content>
                    </Dropdown>
                    </div>

                    <Link href={route("manual.index")} data-tour="header-manual" title="Manual" aria-label="Manual" className={ICON_BUTTON}>
                        <BookOpen className="h-5 w-5" aria-hidden="true" />
                    </Link>

                    {showProcessEmail && (
                        <Link href={route("process-email.inbox")} title="Email dos processos" aria-label={emailLabel} className={ICON_BUTTON}>
                            <Mail className="h-5 w-5" aria-hidden="true" />
                            {emailUnread > 0 && <span aria-hidden="true" className={BADGE}>{emailUnread}</span>}
                        </Link>
                    )}

                    {showNotifications && (
                        <Link href={route("notifications.index")} aria-label={bellLabel} className={ICON_BUTTON}>
                            <BellIcon className="h-5 w-5" />
                            {unreadCount > 0 && <span aria-hidden="true" className={BADGE}>{unreadCount}</span>}
                        </Link>
                    )}

                    <div data-tour="user-menu" className="inline-flex">
                        <Dropdown>
                            <Dropdown.Trigger label={accountMenuLabel} className="relative focus-visible:ring-surface-accent">
                                <span aria-hidden="true" className="flex h-9 w-9 items-center justify-center rounded-full bg-surface-accent text-sm font-bold text-fg-on-accent">
                                    {initials(user?.name)}
                                </span>
                                {accountBadge > 0 && (
                                    <span aria-hidden="true" data-testid="whatsapp-unmatched-badge" className={cn(BADGE, "-right-0.5 -top-0.5")}>
                                        {accountBadge}
                                    </span>
                                )}
                            </Dropdown.Trigger>
                            <Dropdown.Content>{accountEntries}</Dropdown.Content>
                        </Dropdown>
                    </div>
                </div>

                <div className="mt-4 sm:mt-5">
                    {isHomepage ? (
                        <p className="text-2xl font-semibold leading-8 tracking-tight text-fg-on-band sm:text-3xl sm:leading-9">
                            {greetingFor(now)}, {firstName(user?.name)}
                        </p>
                    ) : (
                        <Breadcrumbs variant="band" />
                    )}
                </div>

                {showNews && (
                    <div className="mt-5 min-h-24">
                        <NewsContainer />
                    </div>
                )}
            </div>
        </header>
    );
}
