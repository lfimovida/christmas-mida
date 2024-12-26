import ApplicationLogo from "@/Components/ApplicationLogo";
import Dropdown from "@/Components/Dropdown";
import { Link } from "@inertiajs/react";
import { AiOutlineMenu } from "react-icons/ai";
import NewsContainer from "@/Components/NewsContainer";

export default function AuthenticatedLayout({ user, children, news = true }) {
    return (
        <div className="outline w-full min-h-screen bg-lf-gray">
            <header
                style={{
                    backgroundImage: "url(/img/login/background.png)",
                    backgroundSize: "cover",
                    backgroundPosition: "bottom",
                    backgroundRepeat: "no-repeat",
                }}
                className="w-full pb-10 lg:pt-12 lg:px-12"
            >
                <div className="flex justify-between items-center">
                    <Link href={route('homepage')}>
                        <ApplicationLogo
                            src="/img/logo.png"
                            className="size-20"
                        />
                    </Link>
                    <span className="uppercase font-black text-6xl text-white">
                        Olá {user.name}
                    </span>
                    <div className="inline-flex items-center space-x-6">
                        <Dropdown>
                            <Dropdown.Trigger>
                                <AiOutlineMenu className="w-[30px] h-[30px] text-white" />
                            </Dropdown.Trigger>

                            <Dropdown.Content>
                                <Dropdown.Link href={route("profile.edit")}>
                                    Profile
                                </Dropdown.Link>
                                <Dropdown.Link
                                    href={route("logout")}
                                    method="post"
                                    as="button"
                                >
                                    Log Out
                                </Dropdown.Link>
                            </Dropdown.Content>
                        </Dropdown>
                    </div>
                </div>

                <div className="mt-10 min-h-24">
                    {news && (
                        <NewsContainer />
                    )}
                </div>
            </header>

            <main>{children}</main>

            <br /><br />
        </div>
    );
}
