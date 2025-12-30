import { Link, Head } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";

export default function Private404({ auth }) {
    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    404 - Página não encontrada
                </h2>
            }
        >
            <Head title="404 - Página não encontrada" />
            <div className="py-12">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                        <div className="p-6 sm:p-12 md:p-16 text-center">
                            <div className="mb-8">
                                <h1 className="text-9xl sm:text-[12rem] font-black text-primary mb-4">
                                    404
                                </h1>
                                <h2 className="text-3xl sm:text-4xl md:text-5xl font-black text-gray-800 uppercase mb-6">
                                    Página não encontrada
                                </h2>
                                <p className="text-lg sm:text-xl text-gray-600 mb-8 max-w-2xl mx-auto">
                                    A página que procura não existe ou não tem permissão para aceder.
                                    <br />
                                    Verifique o URL ou volte à página inicial.
                                </p>
                            </div>
                            <div className="flex flex-col sm:flex-row gap-4 justify-center items-center">
                                <Link href={route("homepage")}>
                                    <PrimaryButton className="px-8 py-3 text-lg">
                                        Voltar à página inicial
                                    </PrimaryButton>
                                </Link>
                                <Link href={route("homepage")}>
                                    <SecondaryButton className="px-8 py-3 text-lg bg-transparent border-2 !bg-primary text-white">
                                        Ir para a página inicial
                                    </SecondaryButton>
                                </Link>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}





