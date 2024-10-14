import TitleSection from "@/Components/TitleSection";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head } from "@inertiajs/react";

export default function FundingProposalsLayout({ auth, formTitle, children }) {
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
                    subtitle="Aqui estás a emitir uma proposta para
                                intermediação de crédito"
                />

                {formTitle ? (
                    <section className="mt-10 pt-5 flex flex-col bg-lf-blue rounded-3xl">
                        <span className="ml-10 text-white uppercase font-bold text-xl">
                            {formTitle}
                        </span>
                        <section className="mt-5 p-10 flex-col bg-white rounded-3xl">
                            {children}
                        </section>
                    </section>
                ) : (
                    <section className="mt-5 p-10 flex-col bg-white rounded-3xl">
                        {children}
                    </section>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
