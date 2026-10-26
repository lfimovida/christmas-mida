import ApplicationLogo from "@/Components/ApplicationLogo";
import Dropdown from "@/Components/Dropdown";
import { clearAllDrafts } from "@/Utils/draftStorage";
import { Link, usePage } from "@inertiajs/react";
import { AiOutlineMenu } from "react-icons/ai";
import { VscSearch } from "react-icons/vsc";
import LoginIconLink from "@/Components/Guest/LoginIconLink";

export default function GuestLayout({ title, children }) {
    const { auth } = usePage().props;
    const isAuthenticated = auth?.user !== null && auth?.user !== undefined;

    return (
        <div className="outline w-full min-h-screen bg-secondary">
            <header
                style={{
                    backgroundPosition: "bottom",
                    minHeight: "300px"
                }}
                className="bg-hero w-full pb-10 pt-4 px-4 lg:pt-12 lg:px-12 bg-neutral-900"
            >
                <div className="flex flex-col gap-4">
                    <div className="flex justify-between items-center">
                        <Link href={isAuthenticated ? route("homepage") : route("home")}>
                            <ApplicationLogo
                                src="img/logo.png"
                                className="w-auto h-12 sm:h-16 md:h-20"
                            />
                        </Link>
                        <div className="inline-flex items-center space-x-6">
                            <div className="inline-flex items-center space-x-6">
                                {isAuthenticated ? (
                                    <Dropdown>
                                        <Dropdown.Trigger label="Menu da conta">
                                            <AiOutlineMenu className="w-6 h-6 sm:w-[30px] sm:h-[30px] text-white cursor-pointer" />
                                        </Dropdown.Trigger>

                                        <Dropdown.Content>
                                            <Dropdown.Link href={route("profile.edit")}>
                                                Perfil
                                            </Dropdown.Link>
                                            <Dropdown.Link
                                                href={route("logout")}
                                                method="post"
                                                as="button"
                                                onClick={clearAllDrafts}
                                            >
                                                Terminar Sessão
                                            </Dropdown.Link>
                                        </Dropdown.Content>
                                    </Dropdown>
                                ) : (
                                    <LoginIconLink iconClassName="w-[30px] h-[30px] text-white" />
                                )}
                            </div>
                        </div>
                    </div>
                    {title && (
                        <div className="flex justify-center">
                            {/* LF-100369 F1/F2/E2 — é o título da página (h1) e parte
                                a palavra com texto grande em vez de sair do ecrã. */}
                            <h1 lang="pt-PT" className="uppercase font-black text-3xl sm:text-4xl md:text-5xl lg:text-6xl text-white text-center break-words hyphens-auto">
                                {title}
                            </h1>
                        </div>
                    )}
                </div>
            </header>
            <main>{children}</main>
        </div>
    );
}
