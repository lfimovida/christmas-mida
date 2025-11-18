import ApplicationLogo from "@/Components/ApplicationLogo";
import Dropdown from "@/Components/Dropdown";
import { Link } from "@inertiajs/react";
import { AiOutlineMenu } from "react-icons/ai";
import { FaUser } from "react-icons/fa";
import { VscSearch } from "react-icons/vsc";

export default function GuestLayout({ title, children }) {
    return (
        <div className="outline w-full min-h-screen bg-neutral-100">
            <header
                style={{
                    backgroundImage: "url(img/login/background.png)",
                    backgroundSize: "cover",
                    backgroundPosition: "bottom",
                    backgroundRepeat: "no-repeat",
                    minHeight: "300px",
                    backgroundColor: "var(--color-neutral-900)",
                }}
                className="w-full pb-10 lg:pt-12 lg:px-12"
            >
                <div className="flex justify-between items-center">
                    <Link href={route("home")}>
                        <ApplicationLogo
                            src="img/logo.png"
                            className="w-auto h-12 sm:h-16 md:h-20"
                        />
                    </Link>
                    <span className="uppercase font-black text-6xl text-white">
                        {title ?? ''}
                    </span>
                    <div className="inline-flex items-center space-x-6">
                        <div className="inline-flex items-center space-x-6">
                            {/* <Dropdown>
                                <Dropdown.Trigger>
                                    <VscSearch className="w-[30px] h-[30px] text-white" />
                                </Dropdown.Trigger>

                                <Dropdown.Content>
                                    <Dropdown.Link href={route("home")}>
                                        WTV IS NEEDED
                                    </Dropdown.Link>
                                </Dropdown.Content>
                            </Dropdown> */}
                            <Link href={route("login")}>
                                <FaUser className="w-[30px] h-[30px] text-white" />
                            </Link>
                            {/* <Dropdown>
                                <Dropdown.Trigger>
                                    <AiOutlineMenu className="w-[40px] h-[40px] text-white" />
                                </Dropdown.Trigger>

                                <Dropdown.Content>
                                    <Dropdown.Link href="">
                                        WTV IS NEEDED
                                    </Dropdown.Link>
                                </Dropdown.Content>
                            </Dropdown> */}
                        </div>
                    </div>
                </div>
            </header>
            <main>{children}</main>
        </div>
    );
}
