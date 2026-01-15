import ApplicationLogo from "@/Components/ApplicationLogo";
import Dropdown from "@/Components/Dropdown";
import { Link, usePage } from "@inertiajs/react";
import { AiOutlineMenu } from "react-icons/ai";
import { FaUser } from "react-icons/fa";
import { VscSearch } from "react-icons/vsc";

export default function GuestLayout({ title, children }) {
    const { auth } = usePage().props;
    const isAuthenticated = auth?.user !== null && auth?.user !== undefined;

    return (
        <div className="outline w-full min-h-screen bg-secondary">
            <header
                style={{
                    backgroundImage: "url(img/background.png)",
                    backgroundSize: "cover",
                    backgroundPosition: "bottom",
                    backgroundRepeat: "no-repeat",
                    minHeight: "300px"
                }}
                className="w-full pb-10 pt-4 px-4 lg:pt-12 lg:px-12 bg-neutral-900"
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
                                        <Dropdown.Trigger>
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
                                                onClick={() => {}}
                                            >
                                                Terminar Sessão
                                            </Dropdown.Link>
                                        </Dropdown.Content>
                                    </Dropdown>
                                ) : (
                                    <Link href={route("login")}>
                                        <FaUser className="w-[30px] h-[30px] text-white" />
                                    </Link>
                                )}
                            </div>
                        </div>
                    </div>
                    {title && (
                        <div className="flex justify-center">
                            <span className="uppercase font-black text-3xl sm:text-4xl md:text-5xl lg:text-6xl text-white text-center">
                                {title}
                            </span>
                        </div>
                    )}
                </div>
            </header>
            <main>{children}</main>
        </div>
    );
}
