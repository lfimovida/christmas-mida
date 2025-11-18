import ApplicationLogo from "@/Components/ApplicationLogo";
import Dropdown from "@/Components/Dropdown";
import { Link } from "@inertiajs/react";
import { AiOutlineMenu } from "react-icons/ai";
import NewsContainer from "@/Components/NewsContainer";

export default function AuthenticatedLayout({ user, children, news = true, bgColor = "bg-neutral-100" }) {
    const formatUserName = (fullName) => {
        if (!fullName) return ""; // Handle empty cases

        const nameParts = fullName.trim().split(" "); // Split by space

        const firstName = nameParts[0]; // First word
        const lastNameLastLetter = nameParts.length > 1 ? nameParts[nameParts.length - 1].slice(-1) : ""; // Last letter of last name

        return lastNameLastLetter ? `${firstName} ${lastNameLastLetter}.` : firstName; // Format output
    };


    return (
        <div className={`outline w-full min-h-screen ${bgColor}`}>
            <header
                style={{
                    backgroundImage: "url(img/login/background.png)",
                    backgroundSize: "cover",
                    backgroundPosition: "bottom",
                    backgroundRepeat: "no-repeat",
                    backgroundColor: "var(--color-neutral-900)",
                }}
                className="w-full min-h-[300px] pb-6 pt-4 px-4 sm:pb-8 sm:pt-6 sm:px-6 lg:h-[450px] lg:pt-12 lg:px-12"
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
                        <div className="inline-flex items-center sm:hidden">
                            <Dropdown>
                                <Dropdown.Trigger>
                                    <AiOutlineMenu className="w-6 h-6 text-white cursor-pointer" />
                                </Dropdown.Trigger>

                                <Dropdown.Content>
                                    <Dropdown.Link href={route("profile.edit")}>
                                        Profile
                                    </Dropdown.Link>
                                    <Dropdown.Link
                                        href={route("logout")}
                                        method="post"
                                        as="button"
                                        onClick={() => {}}
                                    >
                                        Log Out
                                    </Dropdown.Link>
                                </Dropdown.Content>
                            </Dropdown>
                        </div>
                    </div>

                    {/* Greeting text */}
                    <span className="uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-6xl text-white leading-tight sm:leading-normal text-center sm:text-left flex-1 sm:flex-none w-full sm:w-auto">
                        Olá {formatUserName(user.name)}
                    </span>

                    {/* Hamburger for desktop */}
                    <div className="hidden sm:inline-flex items-center space-x-4 sm:space-x-6">
                        <Dropdown>
                            <Dropdown.Trigger>
                                <AiOutlineMenu className="w-6 h-6 sm:w-[30px] sm:h-[30px] text-white cursor-pointer" />
                            </Dropdown.Trigger>

                            <Dropdown.Content>
                                <Dropdown.Link href={route("profile.edit")}>
                                    Profile
                                </Dropdown.Link>
                                <Dropdown.Link
                                    href={route("logout")}
                                    method="post"
                                    as="button"
                                    onClick={() => {}}
                                >
                                    Log Out
                                </Dropdown.Link>
                            </Dropdown.Content>
                        </Dropdown>
                    </div>
                </div>

                <div className="mt-6 sm:mt-8 lg:mt-10 min-h-24">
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
