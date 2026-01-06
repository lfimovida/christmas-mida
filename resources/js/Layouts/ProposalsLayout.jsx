import TitleSection from "@/Components/TitleSection";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head } from "@inertiajs/react";
import TestFillButton from "@/Components/TestFillButton";

export default function ProposalsLayout({
    auth,
    formTitle,
    formSubtitle,
    children,
    type = "",
    onFillTestData,
}) {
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
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    Propostas
                </h2>
            }
        >
            <Head title="Propostas" />

            <div className="pt-12 px-40">
                <TitleSection
                    title="Emitir Proposta"
                    subtitle={getSubTitleBasedOnType()}
                />

                {formTitle ? (
                    <section className="mt-10 pt-5 flex flex-col bg-primary rounded-3xl">
                        <div className="ml-10 mr-10 flex items-center justify-between">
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
                        <section className="mt-5 p-10 flex-col bg-white rounded-3xl">
                            {children}
                        </section>
                    </section>
                ) : (
                    <section className="mt-10 p-10 flex-col bg-white rounded-3xl">
                        {children}
                    </section>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
