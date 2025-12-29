import { Link, Head } from "@inertiajs/react";
import GuestLayout from "@/Layouts/GuestLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import GuestFooter from "@/Components/Guest/GuestFooter";

export default function Public404() {
    return (
        <GuestLayout title="404">
            <Head title="404 - Página não encontrada" />
            <div className="min-h-screen flex flex-col">
                <div className="flex-1 flex items-center justify-center px-4 py-12 sm:py-16 md:py-20">
                    <div className="text-center max-w-2xl mx-auto">
                        <div className="mb-8">
                            <h1 className="text-9xl sm:text-[12rem] font-black text-primary mb-4">
                                404
                            </h1>
                            <h2 className="text-3xl sm:text-4xl md:text-5xl font-black text-white uppercase mb-6">
                                Página não encontrada
                            </h2>
                            <p className="text-lg sm:text-xl text-white/90 mb-8">
                                A página que procura não existe ou foi movida.
                                <br />
                                Verifique o URL ou volte à página inicial.
                            </p>
                        </div>
                        <div className="flex flex-col sm:flex-row gap-4 justify-center items-center">
                            <Link href={route("home")}>
                                <PrimaryButton className="px-8 py-3 text-lg">
                                    Voltar à página inicial
                                </PrimaryButton>
                            </Link>
                            <Link href={route("about")}>
                               <SecondaryButton className="px-8 py-3 text-lg bg-transparent border-2 !bg-primary text-white">
                                Sobre nós
                                </SecondaryButton>
                            </Link>
                        </div>
                    </div>
                </div>
                <GuestFooter />
            </div>
        </GuestLayout>
    );
}





