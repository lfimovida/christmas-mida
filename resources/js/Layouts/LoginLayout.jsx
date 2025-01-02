import ApplicationLogo from "@/Components/ApplicationLogo";
import { Link } from "@inertiajs/react";

export default function LoginLayout({ children }) {
    return (
        <div
            style={{
                backgroundImage: "url(img/login/background.png)",
                backgroundSize: "cover",
                backgroundPosition: "center",

            }}
            className="min-h-screen flex flex-col sm:gap-y-3 items-center pt-10 md:pt-20"
        >
            <div>
                <Link href={route("welcome")}>
                    <ApplicationLogo
                        src="img/logo.png"
                        className="w-32 h-32 text-gray-500"
                    />
                </Link>
            </div>

            <div className="w-full sm:max-w-md">{children}</div>
        </div>
    );
}
