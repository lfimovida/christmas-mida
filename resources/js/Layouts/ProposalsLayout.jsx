import TitleSection from "@/Components/TitleSection";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, usePage } from "@inertiajs/react";
import TestFillButton from "@/Components/TestFillButton";

export default function ProposalsLayout({
    auth,
    formTitle,
    formSubtitle,
    children,
    type = "",
    onFillTestData,
}) {
    const { auth: pageAuth } = usePage().props;
    const isMockMode = pageAuth?.user?.roles?.includes('Trainee') || false;
    
    const getSubTitleBasedOnType = () => {
        if (type === "insurance") {
            return "Aqui estás a emitir uma proposta para seguros";
        } else if (type === "funding") {
            return "Aqui estás a emitir uma proposta para intermediação de crédito";
        } else {
            return null;
        }
    };
    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                    Propostas
                </h2>
            }
        >
            <Head title="Propostas" />

            <div className="pt-6 sm:pt-8 md:pt-12 px-4 sm:px-6 md:px-8 lg:px-16 xl:px-40">
                {/* Mock Mode Banner */}
                {isMockMode && (
                    <div className="mb-6 bg-orange-100 border-2 border-orange-400 rounded-lg p-4">
                        <div className="flex items-center gap-2 mb-2">
                            <span className="text-2xl">⚠️</span>
                            <h3 className="text-lg font-black text-orange-800 uppercase">
                                Modo de Treino
                            </h3>
                        </div>
                        <p className="text-sm text-orange-700">
                            <strong>Dados não são reais.</strong> Todas as ações neste modo são simuladas e não afetarão dados reais do sistema.
                        </p>
                    </div>
                )}
                
                <TitleSection
                    title="Emitir Proposta"
                    subtitle={getSubTitleBasedOnType()}
                />

                {formTitle ? (
                    <section className="mt-10 pt-5 flex flex-col bg-primary rounded-2xl">
                        <div className="mx-4 sm:mx-6 lg:mx-10 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                            <div className="flex flex-col gap-1">
                                <span className="text-white uppercase font-bold text-xl">
                                    {formTitle}
                                </span>

                                {formSubtitle && (
                                    <span className="text-white text-xs">
                                        {formSubtitle}
                                    </span>
                                )}
                            </div>
                            {onFillTestData && (
                                <TestFillButton onClick={onFillTestData} />
                            )}
                        </div>
                        <section className="mt-5 p-4 sm:p-6 lg:p-10 flex-col bg-white rounded-2xl">
                            {children}
                        </section>
                    </section>
                ) : (
                    <section className="mt-10 p-4 sm:p-6 lg:p-10 flex-col bg-white rounded-2xl">
                        {children}
                    </section>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
