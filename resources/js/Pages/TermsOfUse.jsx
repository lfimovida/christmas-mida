import { Link, Head } from "@inertiajs/react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import { FaUser } from "react-icons/fa";

export default function TermsOfUsePage() {
    return (
        <>
            <Head title="Condições gerais de utilização" />

            <div className="relative min-h-screen flex flex-col bg-white">
                {/* Header */}
                <section
                    style={{
                        backgroundImage: "url(img/background.png)",
                        backgroundSize: "cover",
                        backgroundPosition: "bottom"
                    }}
                    className="min-h-[300px] flex flex-col pt-6 sm:pt-8 md:pt-10 lg:pt-[50px] pb-6 sm:pb-8 md:pb-10 bg-neutral-900"
                >
                    <div className="flex justify-between px-4 sm:px-6 md:px-8 lg:px-[50px] items-center">
                        <Link href={route("welcome")}>
                            <ApplicationLogo
                                src="img/logo.png"
                                className="w-auto h-12 sm:h-16 md:h-20"
                            />
                        </Link>
                        <div className="inline-flex items-center space-x-4 sm:space-x-6">
                            <Link href={route("login")}>
                                <FaUser className="w-6 h-6 sm:w-[30px] sm:h-[30px] text-white" />
                            </Link>
                        </div>
                    </div>
                </section>

                {/* Content */}
                <section className="py-12 sm:py-16 md:py-20 px-4 sm:px-6 md:px-8 lg:px-12">
                    <div className="max-w-4xl mx-auto">
                        <h1 className="text-3xl sm:text-4xl md:text-5xl font-black text-primary mb-8 sm:mb-10 md:mb-12 text-center">
                            Condições gerais de utilização
                        </h1>

                        <div className="flex flex-col items-center justify-center py-12">
                            <div className="bg-white rounded-2xl p-8 sm:p-12 max-w-2xl w-full text-center shadow-lg">
                                <div className="mb-6">
                                    <div className="inline-flex items-center justify-center w-24 h-24 rounded-full bg-lf-orange/10 mb-6">
                                        <svg 
                                            className="w-12 h-12 text-accent" 
                                            fill="none" 
                                            stroke="currentColor" 
                                            viewBox="0 0 24 24"
                                        >
                                            <path 
                                                strokeLinecap="round" 
                                                strokeLinejoin="round" 
                                                strokeWidth={2} 
                                                d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" 
                                            />
                                        </svg>
                                    </div>
                                </div>
                                <h2 className="text-3xl sm:text-4xl font-black text-primary mb-4">
                                    Em Breve
                                </h2>
                                <p className="text-lg sm:text-xl text-gray-700 mb-2">
                                    Esta página estará disponível em breve.
                                </p>
                                <p className="text-sm sm:text-base text-gray-500">
                                    Estamos a trabalhar para trazer este conteúdo o mais rápido possível.
                                </p>
                            </div>
                        </div>
                    </div>
                </section>
            </div>
            <GuestFooter />
        </>
    );
}

