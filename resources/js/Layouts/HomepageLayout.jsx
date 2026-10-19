import SearchInput from "@/Components/SearchInput";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, usePage } from "@inertiajs/react";
import { FaFacebook } from "react-icons/fa";
import { useState } from "react";
import Modal from "@/Components/Modal";
import BirthdayPopup from "@/Components/Homepage/BirthdayPopup";
import AtRiskPopup from "@/Components/Homepage/AtRiskPopup";
import DevPopupSimulator from "@/Components/Homepage/DevPopupSimulator";
import { MyContractSection } from "@/Components/Homepage/ResponsibilityCards/MyContract";

export default function Homepage({ auth, children, showMyContract = true }) {
    const { homepageWelcomeSection, homepageNewsSection } = usePage().props;
    const [showPdfPreview, setShowPdfPreview] = useState(false);

    // Helper function to get image URL
    const getImageUrl = (imagePath) => {
        if (!imagePath) return null;
        // If it's already a full URL or absolute path, use as is
        if (imagePath.startsWith('http') || imagePath.startsWith('/')) {
            return imagePath;
        }
        // Otherwise, it's in storage
        return `/storage/${imagePath}`;
    };
    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    Página inicial
                </h2>
            }
        >
            <Head title="Página inicial" />
            <BirthdayPopup />
            <AtRiskPopup />
            {/* Cartão DEV para testar os dois pop-ups acima (404 em produção). */}
            <DevPopupSimulator />
            <div className="pt-12 px-4 sm:px-6 md:px-10 lg:px-20 xl:px-40">
                <section className="flex justify-center">
                    <div className="w-full flex flex-col sm:flex-row sm:justify-between sm:items-center gap-4">
                        <span className="uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-[45px] text-primary">
                            Página inicial
                        </span>
                        {/* Search box commented out for now */}
                        {/* <SearchInput /> */}
                    </div>
                </section>

                {homepageWelcomeSection && (
                    <section className="mt-10 py-10 flex flex-col lg:flex-row lg:items-center bg-white rounded-3xl gap-6">
                        <div className="px-6 lg:px-10 flex flex-col space-y-6 w-full lg:w-1/2 min-w-0">
                            {homepageWelcomeSection.tags && (
                                <span className="text-accent text-xs font-normal break-words">
                                    {homepageWelcomeSection.tags}
                                </span>
                            )}
                            {homepageWelcomeSection.title && (
                                <span className="text-primary text-[26px]/[36px] sm:text-[32px]/[40px] md:text-[38px]/[44px] lg:text-[42px]/[48px] font-black uppercase break-words" lang="pt">
                                    {homepageWelcomeSection.title}
                                </span>
                            )}
                            {homepageWelcomeSection.description && (
                                <span className="text-sm sm:text-base font-normal break-words">
                                    {homepageWelcomeSection.description}
                                </span>
                            )}
                        </div>
                        <div className="w-full lg:w-1/2 min-w-0 flex justify-center items-center px-6 lg:px-10">
                            {homepageWelcomeSection.image && (
                                <img
                                    src={getImageUrl(homepageWelcomeSection.image)}
                                    className="w-auto max-w-full sm:max-w-sm md:max-w-md lg:max-w-lg max-h-64 lg:max-h-[340px] xl:max-h-[420px] object-contain"
                                    alt={homepageWelcomeSection.title || 'Banner da página inicial'}
                                />
                            )}
                        </div>
                    </section>
                )}

                {children}

                {/* LF-1161 — «O Meu Contrato» em qualquer homepage quando
                    routeAccess.myContract é true (o convertido, qualquer que
                    seja o cargo de hoje). O formando tem-no na sua grelha. */}
                {showMyContract && <MyContractSection />}

                {homepageNewsSection && (
                    <section className="mt-10 px-6 lg:px-10 py-10 flex flex-col lg:flex-row lg:items-center lg:space-x-4 space-y-6 lg:space-y-0 bg-white rounded-3xl w-full">
                        <div className="flex flex-col space-y-6 w-full lg:w-1/2 min-w-0">
                            {homepageNewsSection.tags && (
                                <span className="text-accent text-xs font-normal break-words">
                                    {homepageNewsSection.tags}
                                </span>
                            )}
                            {homepageNewsSection.title && (
                                <span className="text-primary text-[26px]/[36px] sm:text-[32px]/[40px] md:text-[38px]/[44px] lg:text-[42px]/[48px] font-black uppercase break-words" lang="pt">
                                    {homepageNewsSection.title}
                                </span>
                            )}
                            {homepageNewsSection.description && (
                                <span className="text-sm sm:text-base font-normal break-words">
                                    {homepageNewsSection.description}
                                </span>
                            )}
                            {homepageNewsSection.buttonPdf && homepageNewsSection.buttonText && (
                                <button
                                    onClick={() => setShowPdfPreview(true)}
                                    className="inline-flex items-center gap-2 rounded-full text-white text-sm sm:text-base font-bold bg-primary uppercase px-4 sm:px-6 py-2 sm:py-3 hover:bg-primary/90 transition-colors self-start max-w-full break-words text-center"
                                >
                                    {homepageNewsSection.buttonText}
                                </button>
                            )}
                        </div>
                        <div className="w-full lg:w-1/2 min-w-0 flex justify-center items-center gap-4">
                            {homepageNewsSection.image && (
                                <img
                                    src={getImageUrl(homepageNewsSection.image)}
                                    alt={homepageNewsSection.title || 'News section'}
                                    className="w-full max-w-sm md:max-w-md lg:max-w-lg max-h-64 lg:max-h-[340px] xl:max-h-[420px] object-contain"
                                />
                            )}
                        </div>
                    </section>
                )}

                {/* PDF Preview Modal */}
                {homepageNewsSection?.buttonPdf && (
                    <Modal show={showPdfPreview} onClose={() => setShowPdfPreview(false)} maxWidth="2xl">
                        <div className="p-6">
                            <div className="flex justify-between items-center mb-4">
                                <h3 className="text-lg font-semibold text-gray-900">Pré-visualização do PDF</h3>
                                <button
                                    onClick={() => setShowPdfPreview(false)}
                                    className="text-gray-400 hover:text-gray-600"
                                >
                                    <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12" />
                                    </svg>
                                </button>
                            </div>
                            <div className="flex justify-center">
                                <iframe
                                    src={getImageUrl(homepageNewsSection.buttonPdf)}
                                    className="w-full h-[70vh] border rounded"
                                    title="PDF Preview"
                                />
                            </div>
                            <div className="mt-4 flex justify-end gap-2">
                                <a
                                    href={getImageUrl(homepageNewsSection.buttonPdf)}
                                    download
                                    className="bg-green-500 hover:bg-green-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                                >
                                    Download
                                </a>
                                <button
                                    onClick={() => setShowPdfPreview(false)}
                                    className="bg-gray-500 hover:bg-gray-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                                >
                                    Fechar
                                </button>
                            </div>
                        </div>
                    </Modal>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
