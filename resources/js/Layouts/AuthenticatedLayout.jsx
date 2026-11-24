import ApplicationLogo from "@/Components/ApplicationLogo";
import Dropdown from "@/Components/Dropdown";
import { logOut } from "@/lib/logout";
import { Link, usePage } from "@inertiajs/react";
import { AiOutlineMenu } from "react-icons/ai";
import { BellIcon } from "@/Components/Icons";
import { BookOpen, LifeBuoy, Mail } from "lucide-react";
import NewsContainer from "@/Components/NewsContainer";
import SeoHead from "@/Components/SeoHead";
import NewTicketModal from "@/Components/Tickets/NewTicketModal";
import GuidedTourMount from "@/Components/GuidedTour/GuidedTourMount";
import { pageMatches } from "@/lib/guidedTour";
import Breadcrumbs from "@/Components/Breadcrumbs";
import { useEffect, useState } from "react";
import ShellBand from "@/Components/Shell/ShellBand";
import { isHomepageComponent } from "@/lib/breadcrumbs";

export default function AuthenticatedLayout({ user, children, news = true, bgColor = "bg-secondary" }) {
    // LF-1437 — o 3D Designer é recusado nas notícias e nas notificações
    // (VisualDesignerAccess): o cabeçalho não lhe oferece essas entradas.
    const { props: { unreadNotificationsCount = 0, restrictedToVisualAssets = false, routeAccess = {}, processEmailUnread = 0, whatsappUnmatchedCount = null, guidedTours = null, features = null, canRegisterStaff = false }, component } = usePage();
    // LF-1683 — Plataforma 2.0, B1: com PLATFORM_V2_SHELL_ENABLED, a banda
    // escura substitui o herói e as migalhas. Desligada (por omissão), tudo
    // como antes.
    const shell2 = features?.platformV2Shell === true;
    // LF-1553 — «Ver visita guiada» abre a visita desta página, ou a da página
    // inicial quando esta não tem nenhuma. Sem visitas (flag desligada,
    // formando), a entrada não aparece.
    const pageTours = Object.values(guidedTours?.tours ?? {});
    const menuTour = pageTours.find((t) => pageMatches(t, component)) ?? guidedTours?.tours?.["pagina-inicial"] ?? null;
    // LF-100372 — o envelope só aparece a quem a rota da caixa deixa entrar.
    const showProcessEmail = !!routeAccess?.processEmail;
    const [unreadCount, setUnreadCount] = useState(unreadNotificationsCount || 0);
    // LF-100391 — «Novo ticket» abre por cima da página atual.
    const [showTicketModal, setShowTicketModal] = useState(false);

    const isTrainee = user?.roles?.some((r) => (typeof r === 'string' ? r : r?.name) === 'Trainee');
    // LF-100369 F1 — o carrossel de novidades só na página inicial: em cada
    // ecrã empurrava o título da página para y≈500 px de 900.
    // LF-1687: as páginas iniciais 2.0 (Home2/<Papel>) também são «a página inicial».
    const isHomepage = isHomepageComponent(component);
    const showNews = news && !isTrainee && !restrictedToVisualAssets && isHomepage;

    useEffect(() => {
        setUnreadCount(unreadNotificationsCount || 0);
    }, [unreadNotificationsCount]);

    // LF-100372 — opening a process thread marks its emails as read; the card
    // announces the new count so the envelope does not wait for the next page.
    const [emailUnread, setEmailUnread] = useState(processEmailUnread || 0);
    useEffect(() => {
        setEmailUnread(processEmailUnread || 0);
    }, [processEmailUnread]);
    useEffect(() => {
        const onUnread = (e) => setEmailUnread(Number(e.detail) || 0);
        window.addEventListener("process-email:unread", onUnread);
        return () => window.removeEventListener("process-email:unread", onUnread);
    }, []);
    // LF-100369 C3 — o nome do sininho era só o número («2»).
    const emailLabel = emailUnread > 0
        ? `Email dos processos (${emailUnread} por ler)`
        : "Email dos processos";
    // LF-1132 — «WhatsApp por associar»: null = sem acesso (não se desenha);
    // um número = mensagens à espera. Com mensagens, o menu da conta leva o
    // ponto e diz quantas são, para a página não depender de alguém se lembrar.
    const showWhatsAppUnmatched = whatsappUnmatchedCount !== null && whatsappUnmatchedCount !== undefined;
    const whatsappPending = showWhatsAppUnmatched ? Number(whatsappUnmatchedCount) || 0 : 0;
    const accountMenuLabel = whatsappPending > 0
        ? `Menu da conta (${whatsappPending} ${whatsappPending === 1 ? "mensagem WhatsApp por associar" : "mensagens WhatsApp por associar"})`
        : "Menu da conta";
    const bellLabel = unreadCount > 0
        ? `Notificações (${unreadCount} por ler)`
        : "Notificações";

    const formatUserName = (fullName) => {
        if (!fullName) return ""; // Handle empty cases

        const nameParts = fullName.trim().split(" "); // Split by space

        const firstName = nameParts[0]; // First word
        const lastName = nameParts.length > 1 ? nameParts[nameParts.length - 1] : "";

        // LF-100294: só se abrevia um nome. Um último token que não começa por
        // letra («Utilizador 20») sai inteiro — «Utilizador 2.» é outra conta.
        if (lastName && !/^\p{L}/u.test(lastName)) return `${firstName} ${lastName}`;

        const lastNameFirstLetter = lastName.charAt(0); // First letter of last name

        return lastNameFirstLetter ? `${firstName} ${lastNameFirstLetter}.` : firstName; // Format output
    };


    // LF-1683 — as entradas do menu da conta na banda 2.0: as mesmas, com as
    // mesmas condições, do menu de hoje (que fica intacto com a flag desligada).
    const accountEntries = (
        <>
            {!restrictedToVisualAssets && (
                <>
                    <Dropdown.Link href={route("notifications.index")}>
                        Notificações {unreadCount > 0 && `(${unreadCount})`}
                    </Dropdown.Link>
                    <Dropdown.Link href={route("tickets.index")}>
                        Os meus tickets
                    </Dropdown.Link>
                </>
            )}
            {showWhatsAppUnmatched && (
                <Dropdown.Link href={route("whatsapp-unmatched.index")}>
                    WhatsApp por associar {whatsappPending > 0 && `(${whatsappPending})`}
                </Dropdown.Link>
            )}
            <Dropdown.Link href={route("profile.edit")}>
                Perfil
            </Dropdown.Link>
            {menuTour && (
                <Dropdown.Link href={menuTour.url}>
                    Ver visita guiada
                </Dropdown.Link>
            )}
            {(user?.is_interno || user?.receives_salary) && !restrictedToVisualAssets && (
                <Dropdown.Link href={route("payments.my-receipts")}>
                    Os meus recibos
                </Dropdown.Link>
            )}
            <Dropdown.Link href={route("logout")} method="post" as="button" onClick={logOut}>
                Terminar Sessão
            </Dropdown.Link>
        </>
    );
    // Fundo de página 2.0 só quando a página não escolheu outro.
    const pageBg = shell2 && bgColor === "bg-secondary" ? "bg-surface-page" : bgColor;

    return (
        <div className={`w-full min-h-screen ${pageBg}`}>
            <SeoHead noindex={true} />
            {shell2 ? (
                <ShellBand
                    user={user}
                    isHomepage={isHomepage}
                    showNews={showNews}
                    unreadCount={unreadCount}
                    bellLabel={bellLabel}
                    showNotifications={!restrictedToVisualAssets}
                    showProcessEmail={showProcessEmail}
                    emailUnread={emailUnread}
                    emailLabel={emailLabel}
                    accountMenuLabel={accountMenuLabel}
                    accountBadge={whatsappPending}
                    accountEntries={accountEntries}
                    canRegisterStaff={canRegisterStaff === true && !restrictedToVisualAssets}
                    onNewTicket={() => setShowTicketModal(true)}
                />
            ) : (<>
            {/* LF-100327 — os 450 px do herói só em janelas largas E altas
                (≥ 1024 × ≥ 801). Num portátil baixo (1366×681) o herói de 450
                mais o aviso de cookies enchiam o primeiro ecrã, e a 1.ª
                notificação de /notificacoes (o destino do sininho) nascia por
                baixo do aviso, sem receber o clique. Abaixo dessa altura fica
                com os 300 px que já tem nos ecrãs pequenos; o herói é só fundo
                decorativo. LF-100418: no telemóvel, com o aviso aberto, desce
                a 180 px (regra `lf-hero-above-cookies` em app.css).
                LF-100369 F1: sem o carrossel (fora da página inicial) o herói
                não tem altura mínima, e a regra dos 180 px não se aplica (só
                encolhe, nunca faz crescer). */}
            <header
                style={{
                    backgroundPosition: "bottom"
                }}
                className={`bg-hero w-full pb-6 pt-4 px-4 sm:pb-8 sm:pt-6 sm:px-6 lg:pt-12 lg:px-12 bg-neutral-900 ${showNews ? "lf-hero-above-cookies min-h-[300px] [@media(min-width:1024px)_and_(min-height:801px)]:min-h-[450px]" : ""}`}
            >
                <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-3 sm:gap-0">
                    {/* Logo and Hamburger - Always aligned in same row */}
                    <div className="flex justify-between items-center w-full sm:w-auto sm:justify-start gap-4">
                        <Link href={route('homepage')}>
                            <ApplicationLogo
                                src="img/logo.png"
                                className="w-auto h-12 sm:h-16 md:h-20"
                            />
                        </Link>
                        <div className="inline-flex items-center gap-3 sm:hidden">
                            <Link
                                href={route("manual.index")}
                                data-tour="header-manual"
                                className="text-white hover:text-accent transition-colors p-2.5 -m-2.5 rounded-full focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                                title="Manual"
                                aria-label="Manual"
                            >
                                <BookOpen className="w-6 h-6" />
                            </Link>
                            <button
                                type="button"
                                onClick={() => setShowTicketModal(true)}
                                data-tour="header-ticket"
                                className="text-white"
                                title="Novo ticket"
                                aria-label="Novo ticket"
                            >
                                <LifeBuoy className="w-6 h-6" />
                            </button>
                            {showProcessEmail && (
                                <Link
                                    href={route("process-email.inbox")}
                                    className="relative text-white hover:text-accent transition-colors p-2.5 -m-2.5 rounded-full focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                                    title="Email dos processos"
                                    aria-label={emailLabel}
                                >
                                    <Mail className="w-6 h-6" />
                                    {emailUnread > 0 && (
                                        <span aria-hidden="true" className="absolute top-1.5 right-1.5 bg-accent text-accent-foreground text-xs font-bold rounded-full min-w-5 h-5 px-1 flex items-center justify-center">
                                            {emailUnread}
                                        </span>
                                    )}
                                </Link>
                            )}
                            {!restrictedToVisualAssets && (
                            <Link
                                href={route("notifications.index")}
                                className="relative text-white hover:text-accent transition-colors p-2.5 -m-2.5 rounded-full focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                                aria-label={bellLabel}
                            >
                                <BellIcon className="w-6 h-6" />
                                {unreadCount > 0 && (
                                    <span aria-hidden="true" className="absolute top-1.5 right-1.5 bg-accent text-accent-foreground text-xs font-bold rounded-full min-w-5 h-5 px-1 flex items-center justify-center">
                                        {unreadCount}
                                    </span>
                                )}
                            </Link>
                            )}
                            <div data-tour="user-menu" className="inline-flex">
                            <Dropdown>
                                <Dropdown.Trigger label={accountMenuLabel} className="relative">
                                    <AiOutlineMenu className="w-6 h-6 text-white cursor-pointer" />
                                    {whatsappPending > 0 && (
                                        <span aria-hidden="true" data-testid="whatsapp-unmatched-badge" className="absolute top-1 right-1 bg-accent text-accent-foreground text-xs font-bold rounded-full min-w-5 h-5 px-1 flex items-center justify-center">
                                            {whatsappPending}
                                        </span>
                                    )}
                                </Dropdown.Trigger>

                                <Dropdown.Content>
                                    {!restrictedToVisualAssets && (
                                        <>
                                            <Dropdown.Link href={route("notifications.index")}>
                                                Notificações {unreadCount > 0 && `(${unreadCount})`}
                                            </Dropdown.Link>
                                            <Dropdown.Link href={route("tickets.index")}>
                                                Os meus tickets
                                            </Dropdown.Link>
                                        </>
                                    )}
                                    {showWhatsAppUnmatched && (
                                        <Dropdown.Link href={route("whatsapp-unmatched.index")}>
                                            WhatsApp por associar {whatsappPending > 0 && `(${whatsappPending})`}
                                        </Dropdown.Link>
                                    )}
                                    <Dropdown.Link href={route("profile.edit")}>
                                        Perfil
                                    </Dropdown.Link>
                                    {menuTour && (
                                        <Dropdown.Link href={menuTour.url}>
                                            Ver visita guiada
                                        </Dropdown.Link>
                                    )}
                                    {(user?.is_interno || user?.receives_salary) && !restrictedToVisualAssets && (
                                        <Dropdown.Link href={route("payments.my-receipts")}>
                                            Os meus recibos
                                        </Dropdown.Link>
                                    )}
                                    <Dropdown.Link
                                        href={route("logout")}
                                        method="post"
                                        as="button"
                                        onClick={logOut}
                                    >
                                        Terminar Sessão
                                    </Dropdown.Link>
                                </Dropdown.Content>
                            </Dropdown>
                            </div>
                        </div>
                    </div>

                    {/* Greeting text */}
                    {/* LF-100369 F1 — a saudação era maior que o título da página. */}
                    <span className="uppercase font-bold text-lg sm:text-xl text-white leading-tight text-center sm:text-left flex-1 sm:flex-none w-full sm:w-auto">
                        Olá {formatUserName(user.name)}
                    </span>

                    {/* Hamburger for desktop */}
                    <div className="hidden sm:inline-flex items-center space-x-4 sm:space-x-6">
                        <Link
                            href={route("manual.index")}
                            data-tour="header-manual"
                            className="text-white hover:text-accent transition-colors p-2.5 -m-2.5 rounded-full focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                            title="Manual"
                            aria-label="Manual"
                        >
                            <BookOpen className="w-6 h-6 sm:w-[30px] sm:h-[30px]" />
                        </Link>
                        <button
                            type="button"
                            onClick={() => setShowTicketModal(true)}
                            data-tour="header-ticket"
                            className="text-white hover:text-primary transition-colors"
                            title="Novo ticket"
                            aria-label="Novo ticket"
                        >
                            <LifeBuoy className="w-6 h-6 sm:w-[30px] sm:h-[30px]" />
                        </button>
                        {showProcessEmail && (
                            <Link
                                href={route("process-email.inbox")}
                                className="relative text-white hover:text-accent transition-colors p-2.5 -m-2.5 rounded-full focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                                title="Email dos processos"
                                aria-label={emailLabel}
                            >
                                <Mail className="w-6 h-6 sm:w-[30px] sm:h-[30px]" />
                                {emailUnread > 0 && (
                                    <span aria-hidden="true" className="absolute top-1.5 right-1.5 bg-accent text-accent-foreground text-xs font-bold rounded-full min-w-5 h-5 px-1 flex items-center justify-center">
                                        {emailUnread}
                                    </span>
                                )}
                            </Link>
                        )}
                        {!restrictedToVisualAssets && (
                        <Link
                            href={route("notifications.index")}
                            className="relative text-white hover:text-accent transition-colors p-2.5 -m-2.5 rounded-full focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                            aria-label={bellLabel}
                        >
                            <BellIcon className="w-6 h-6 sm:w-[30px] sm:h-[30px]" />
                            {unreadCount > 0 && (
                                <span aria-hidden="true" className="absolute top-1.5 right-1.5 bg-accent text-accent-foreground text-xs font-bold rounded-full min-w-5 h-5 px-1 flex items-center justify-center">
                                    {unreadCount}
                                </span>
                            )}
                        </Link>
                        )}
                        <div data-tour="user-menu" className="inline-flex">
                        <Dropdown>
                            <Dropdown.Trigger label={accountMenuLabel} className="relative">
                                <AiOutlineMenu className="w-6 h-6 sm:w-[30px] sm:h-[30px] text-white cursor-pointer" />
                                {whatsappPending > 0 && (
                                    <span aria-hidden="true" data-testid="whatsapp-unmatched-badge" className="absolute top-0 right-0 bg-accent text-accent-foreground text-xs font-bold rounded-full min-w-5 h-5 px-1 flex items-center justify-center">
                                        {whatsappPending}
                                    </span>
                                )}
                            </Dropdown.Trigger>

                            <Dropdown.Content>
                                {!restrictedToVisualAssets && (
                                    <>
                                        <Dropdown.Link href={route("notifications.index")}>
                                            Notificações {unreadCount > 0 && `(${unreadCount})`}
                                        </Dropdown.Link>
                                        <Dropdown.Link href={route("tickets.index")}>
                                            Os meus tickets
                                        </Dropdown.Link>
                                    </>
                                )}
                                {showWhatsAppUnmatched && (
                                    <Dropdown.Link href={route("whatsapp-unmatched.index")}>
                                        WhatsApp por associar {whatsappPending > 0 && `(${whatsappPending})`}
                                    </Dropdown.Link>
                                )}
                                <Dropdown.Link href={route("profile.edit")}>
                                    Perfil
                                </Dropdown.Link>
                                {menuTour && (
                                    <Dropdown.Link href={menuTour.url}>
                                        Ver visita guiada
                                    </Dropdown.Link>
                                )}
                                {(user?.is_interno || user?.receives_salary) && !restrictedToVisualAssets && (
                                    <Dropdown.Link href={route("payments.my-receipts")}>
                                        Os meus recibos
                                    </Dropdown.Link>
                                )}
                                <Dropdown.Link
                                    href={route("logout")}
                                    method="post"
                                    as="button"
                                    onClick={logOut}
                                >
                                    Terminar Sessão
                                </Dropdown.Link>
                            </Dropdown.Content>
                        </Dropdown>
                        </div>
                    </div>
                </div>

                {showNews && (
                    <div className="mt-6 sm:mt-8 lg:mt-10 min-h-24">
                        <NewsContainer />
                    </div>
                )}
            </header>

            {/* LF-1413 — breadcrumbs com «Voltar» em todas as páginas exceto a inicial. */}
            {!isHomepage && <Breadcrumbs />}
            </>)}

            <main className="overflow-x-clip lf-mida-clear">{children}</main>

            <NewTicketModal
                show={showTicketModal}
                onClose={() => {
                    setShowTicketModal(false);
                    // LF-1683 — na banda o «Novo ticket» vive num menu que já
                    // fechou: o foco volta ao «+ Novo», não ao <body>.
                    if (shell2) {
                        setTimeout(() => document.querySelector('[data-tour="header-ticket"] button')?.focus(), 0);
                    }
                }}
            />

            {/* LF-1553 — a visita guiada desta página (primeiro acesso ou pedida). */}
            <GuidedTourMount />

            <br /><br />
        </div>
    );
}
