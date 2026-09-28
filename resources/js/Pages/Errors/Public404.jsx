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
                            {/* LF-100369 F1 — o <h1> é o título do GuestLayout; este número é decorativo. */}
                            <p aria-hidden="true" className="text-9xl sm:text-[12rem] font-black text-primary mb-4">
                                404
                            </p>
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
                            <PrimaryButton href={route("home")} className="px-8 py-3 text-lg">
                                Voltar à página inicial
                            </PrimaryButton>
                            <SecondaryButton href={route("about")} className="px-8 py-3 text-lg bg-transparent border-2 !bg-primary text-white">
                            Sobre nós
                            </SecondaryButton>
                        </div>
                    </div>
                </div>
                <GuestFooter />
            </div>
        </GuestLayout>
    );
}





