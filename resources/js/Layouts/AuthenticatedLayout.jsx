import ApplicationLogo from "@/Components/ApplicationLogo";
import Dropdown from "@/Components/Dropdown";
import { Link, usePage } from "@inertiajs/react";
import { AiOutlineMenu } from "react-icons/ai";
import { BellIcon } from "@/Components/Icons";
import { BookOpen, LifeBuoy, Mail } from "lucide-react";
import NewsContainer from "@/Components/NewsContainer";
import SeoHead from "@/Components/SeoHead";
import NewTicketModal from "@/Components/Tickets/NewTicketModal";
import { useEffect, useState } from "react";

export default function AuthenticatedLayout({ user, children, news = true, bgColor = "bg-secondary" }) {
    // LF-1437 — o 3D Designer é recusado nas notícias e nas notificações
    // (VisualDesignerAccess): o cabeçalho não lhe oferece essas entradas.
    const { unreadNotificationsCount = 0, restrictedToVisualAssets = false, routeAccess = {}, processEmailUnread = 0 } = usePage().props;
    // LF-100372 — o envelope só aparece a quem a rota da caixa deixa entrar.
    const showProcessEmail = !!routeAccess?.processEmail;
    // LF-100512 — «Reuniões da Mida» só para os cargos de Definições Gerais
    // (a mesma regra da MidaMeetingPolicy; por omissão só o CEO).
    const showMidaMeetings = !!routeAccess?.midaMeetings;
    const showMidaMeetingFinance = !!routeAccess?.midaMeetingFinance;
    const [unreadCount, setUnreadCount] = useState(unreadNotificationsCount || 0);
    // LF-100391 — «Novo ticket» abre por cima da página atual.
    const [showTicketModal, setShowTicketModal] = useState(false);

    const isTrainee = user?.roles?.some((r) => (typeof r === 'string' ? r : r?.name) === 'Trainee');
    const showNews = news && !isTrainee && !restrictedToVisualAssets;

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


    return (
        <div className={`w-full min-h-screen ${bgColor}`}>
            <SeoHead noindex={true} />
            {/* LF-100327 — os 450 px do herói só em janelas largas E altas
                (≥ 1024 × ≥ 801). Num portátil baixo (1366×681) o herói de 450
                mais o aviso de cookies enchiam o primeiro ecrã, e a 1.ª
                notificação de /notificacoes (o destino do sininho) nascia por
                baixo do aviso, sem receber o clique. Abaixo dessa altura fica
                com os 300 px que já tem nos ecrãs pequenos; o herói é só fundo
                decorativo. LF-100418: no telemóvel, com o aviso aberto, desce
                a 180 px (regra `lf-hero-above-cookies` em app.css). */}
            <header
                style={{
                    backgroundPosition: "bottom"
                }}
                className="lf-hero-above-cookies bg-hero w-full min-h-[300px] pb-6 pt-4 px-4 sm:pb-8 sm:pt-6 sm:px-6 [@media(min-width:1024px)_and_(min-height:801px)]:min-h-[450px] lg:pt-12 lg:px-12 bg-neutral-900"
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
                                className="text-white"
                                title="Manual"
                                aria-label="Manual"
                            >
                                <BookOpen className="w-6 h-6" />
                            </Link>
                            <button
                                type="button"
                                onClick={() => setShowTicketModal(true)}
                                className="text-white"
                                title="Novo ticket"
                                aria-label="Novo ticket"
                            >
                                <LifeBuoy className="w-6 h-6" />
                            </button>
                            {showProcessEmail && (
                                <Link
                                    href={route("process-email.inbox")}
                                    className="relative text-white"
                                    title="Email dos processos"
                                    aria-label="Email dos processos"
                                >
                                    <Mail className="w-6 h-6" />
                                    {emailUnread > 0 && (
                                        <span className="absolute -top-1 -right-1 bg-accent text-white text-xs font-bold rounded-full min-w-5 h-5 px-1 flex items-center justify-center">
                                            {emailUnread}
                                        </span>
                                    )}
                                </Link>
                            )}
                            {!restrictedToVisualAssets && (
                            <Link
                                href={route("notifications.index")}
                                className="relative text-white"
                            >
                                <BellIcon className="w-6 h-6" />
                                {unreadCount > 0 && (
                                    <span className="absolute -top-1 -right-1 bg-accent text-white text-xs font-bold rounded-full min-w-5 h-5 px-1 flex items-center justify-center">
                                        {unreadCount}
                                    </span>
                                )}
                            </Link>
                            )}
                            <Dropdown>
                                <Dropdown.Trigger>
                                    <AiOutlineMenu className="w-6 h-6 text-white cursor-pointer" />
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
                                            {showMidaMeetings && (
                                                <Dropdown.Link href={route("mida-meetings.index")}>
                                                    Reuniões da Mida
                                                </Dropdown.Link>
                                            )}
                                            {showMidaMeetingFinance && (
                                                <Dropdown.Link href={route("mida-meetings.finance")}>
                                                    Painel financeiro da Mida
                                                </Dropdown.Link>
                                            )}
                                        </>
                                    )}
                                    <Dropdown.Link href={route("profile.edit")}>
                                        Perfil
                                    </Dropdown.Link>
                                    {user?.is_interno && !restrictedToVisualAssets && (
                                        <Dropdown.Link href={route("payments.my-receipts")}>
                                            Os meus recibos
                                        </Dropdown.Link>
                                    )}
                                    <Dropdown.Link
                                        href={route("logout")}
                                        method="post"
                                        as="button"
                                        onClick={() => {}}
                                    >
                                        Terminar Sessão
                                    </Dropdown.Link>
                                </Dropdown.Content>
                            </Dropdown>
                        </div>
                    </div>

                    {/* Greeting text */}
                    <span className="uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-[45px] text-white leading-tight sm:leading-normal text-center sm:text-left flex-1 sm:flex-none w-full sm:w-auto">
                        Olá {formatUserName(user.name)}
                    </span>

                    {/* Hamburger for desktop */}
                    <div className="hidden sm:inline-flex items-center space-x-4 sm:space-x-6">
                        <Link
                            href={route("manual.index")}
                            className="text-white hover:text-primary transition-colors"
                            title="Manual"
                            aria-label="Manual"
                        >
                            <BookOpen className="w-6 h-6 sm:w-[30px] sm:h-[30px]" />
                        </Link>
                        <button
                            type="button"
                            onClick={() => setShowTicketModal(true)}
                            className="text-white hover:text-primary transition-colors"
                            title="Novo ticket"
                            aria-label="Novo ticket"
                        >
                            <LifeBuoy className="w-6 h-6 sm:w-[30px] sm:h-[30px]" />
                        </button>
                        {showProcessEmail && (
                            <Link
                                href={route("process-email.inbox")}
                                className="relative text-white hover:text-primary transition-colors"
                                title="Email dos processos"
                                aria-label="Email dos processos"
                            >
                                <Mail className="w-6 h-6 sm:w-[30px] sm:h-[30px]" />
                                {emailUnread > 0 && (
                                    <span className="absolute -top-1 -right-1 bg-accent text-white text-xs font-bold rounded-full min-w-5 h-5 px-1 flex items-center justify-center">
                                        {emailUnread}
                                    </span>
                                )}
                            </Link>
                        )}
                        {!restrictedToVisualAssets && (
                        <Link
                            href={route("notifications.index")}
                            className="relative text-white hover:text-primary transition-colors"
                        >
                            <BellIcon className="w-6 h-6 sm:w-[30px] sm:h-[30px]" />
                            {unreadCount > 0 && (
                                <span className="absolute -top-1 -right-1 bg-accent text-white text-xs font-bold rounded-full min-w-5 h-5 px-1 flex items-center justify-center">
                                    {unreadCount}
                                </span>
                            )}
                        </Link>
                        )}
                        <Dropdown>
                            <Dropdown.Trigger>
                                <AiOutlineMenu className="w-6 h-6 sm:w-[30px] sm:h-[30px] text-white cursor-pointer" />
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
                                        {showMidaMeetings && (
                                            <Dropdown.Link href={route("mida-meetings.index")}>
                                                Reuniões da Mida
                                            </Dropdown.Link>
                                        )}
                                        {showMidaMeetingFinance && (
                                            <Dropdown.Link href={route("mida-meetings.finance")}>
                                                Painel financeiro da Mida
                                            </Dropdown.Link>
                                        )}
                                    </>
                                )}
                                <Dropdown.Link href={route("profile.edit")}>
                                    Perfil
                                </Dropdown.Link>
                                {user?.is_interno && !restrictedToVisualAssets && (
                                    <Dropdown.Link href={route("payments.my-receipts")}>
                                        Os meus recibos
                                    </Dropdown.Link>
                                )}
                                <Dropdown.Link
                                    href={route("logout")}
                                    method="post"
                                    as="button"
                                    onClick={() => {}}
                                >
                                    Terminar Sessão
                                </Dropdown.Link>
                            </Dropdown.Content>
                        </Dropdown>
                    </div>
                </div>

                <div className="mt-6 sm:mt-8 lg:mt-10 min-h-24">
                    {showNews && (
                        <NewsContainer />
                    )}
                </div>
            </header>

            <main className="overflow-x-clip">{children}</main>

            <NewTicketModal show={showTicketModal} onClose={() => setShowTicketModal(false)} />

            <br /><br />
        </div>
    );
}
