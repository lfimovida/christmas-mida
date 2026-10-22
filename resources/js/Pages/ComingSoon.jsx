import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import { Head } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";

export default function ComingSoon({ auth, feature }) {
    const featureName = feature || "Esta funcionalidade";
    
    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Em Breve"
            title="Em Breve"
        >
            <Head title="Em Breve" />
            <div className="flex flex-col items-center justify-center min-h-[60vh] py-12">
                <div className="bg-white rounded-2xl p-8 sm:p-12 max-w-2xl w-full text-center shadow-lg">
                    <div className="mb-6">
                        <div className="inline-flex items-center justify-center w-24 h-24 rounded-full bg-accent/10 mb-6">
                            <svg 
                                className="w-12 h-12 text-accent-ink" 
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
                    <h1 className="text-3xl sm:text-4xl font-black text-primary mb-4">
                        Em Breve
                    </h1>
                    <p className="text-lg sm:text-xl text-neutral-800 mb-2">
                        {featureName} estará disponível em breve.
                    </p>
                    <p className="text-sm sm:text-base text-neutral-600">
                        Estamos a trabalhar para trazer esta funcionalidade o mais rápido possível.
                    </p>
                    {/* LF-100369 G7 — a página não tinha saída. */}
                    <PrimaryButton href={route("homepage")} className="mt-8">
                        Voltar à página inicial
                    </PrimaryButton>
                </div>
            </div>
        </GenericResponsibilityLayout>
    );
}

