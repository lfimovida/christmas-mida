import ApplicationLogo from "@/Components/ApplicationLogo";
import { Link } from "@inertiajs/react";

export default function LoginLayout({ children }) {
    return (
        <div
            style={{
                backgroundImage: "url(img/background.png)",
                backgroundSize: "cover",
                backgroundPosition: "center",
                backgroundColor: "var(--color-neutral-900)",
            }}
            className="min-h-screen flex flex-col sm:gap-y-3 items-center pt-10 md:pt-20"
        >
            <div>
                <Link href={route("home")}>
                    <ApplicationLogo
                        src="img/logo.png"
                        className="w-auto h-12 sm:h-16 md:h-20"
                    />
                </Link>
            </div>

            <div className="w-full sm:max-w-md">{children}</div>
        </div>
    );
}
