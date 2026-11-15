import { Link, Head } from "@inertiajs/react";
import GuestLayout from "@/Layouts/GuestLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import GuestFooter from "@/Components/Guest/GuestFooter";

// LF-100646: linkUnavailable — um link enviado ao cliente que deixou de valer.
export default function Public404({ linkUnavailable = false }) {
    return (
        <GuestLayout title={linkUnavailable ? "Link indisponível" : "404"}>
            <Head title={linkUnavailable ? "Link indisponível" : "404 - Página não encontrada"} />
            <div className="min-h-screen flex flex-col">
                <div className="flex-1 flex items-center justify-center px-4 py-12 sm:py-16 md:py-20">
                    <div className="text-center max-w-2xl mx-auto">
                        <div className="mb-8">
                            {/* LF-100369 F1 — o <h1> é o título do GuestLayout; este número é decorativo. */}
                            {!linkUnavailable && (
                                <p aria-hidden="true" className="text-9xl sm:text-[12rem] font-black text-primary mb-4">
                                    404
                                </p>
                            )}
                            <h2 className="text-3xl sm:text-4xl md:text-5xl font-black text-neutral-900 uppercase mb-6">
                                {linkUnavailable ? "Este link não está disponível" : "Página não encontrada"}
                            </h2>
                            {linkUnavailable ? (
                                <p className="text-lg sm:text-xl text-neutral-700 mb-8">
                                    Pode estar incompleto ou já não ser válido. Procure o email mais recente do
                                    Grupo L&amp;F ou contacte o seu consultor para receber um novo link.
                                </p>
                            ) : (
                                <p className="text-lg sm:text-xl text-neutral-700 mb-8">
                                    A página que procura não existe ou foi movida.
                                    <br />
                                    Verifique o URL ou volte à página inicial.
                                </p>
                            )}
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





