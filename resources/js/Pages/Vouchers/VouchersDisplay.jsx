import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import React from "react";
import { IoDocumentTextSharp } from "react-icons/io5";
import { IoDownloadOutline } from "react-icons/io5";

export default function VouchersDisplay({ auth, vouchers }) {
    const formatDate = (dateString) => {
        if (!dateString) return "N/A";
        try {
            return new Date(dateString).toLocaleDateString("pt-PT", {
                day: "2-digit",
                month: "2-digit",
                year: "numeric",
            });
        } catch {
            return dateString;
        }
    };

    const formatFileSize = (bytes) => {
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
        return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
    };

    const handleDownload = (voucherId, fileName) => {
        // Create a temporary link to trigger download
        const link = document.createElement('a');
        link.href = route('vouchers.download', voucherId);
        link.download = fileName;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
    };

    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Vouchers"
            title="Vouchers e Prémios"
            subtitle="Os teus vouchers e prémios."
        >
            <div className="mt-5">
                <div className="px-4 sm:px-8 lg:px-20 py-8 lg:py-12 bg-white rounded-2xl">
                    {vouchers && vouchers.length > 0 ? (
                        <div className="space-y-5">
                            <div className="grid grid-cols-[1fr_auto] sm:grid-cols-4 gap-4">
                                <span className="text-xs font-black">Nome</span>
                                <span className="hidden sm:block text-center text-xs font-black">
                                    Data
                                </span>
                                <span className="hidden sm:block text-center text-xs font-black">
                                    Tamanho
                                </span>
                                <span className="text-center text-xs font-black">
                                    Ações
                                </span>
                            </div>

                            {vouchers.map((voucher) => (
                                <div
                                    key={voucher.id}
                                    className="grid grid-cols-[1fr_auto] sm:grid-cols-4 gap-4 items-center"
                                >
                                    <div className="inline-flex items-center space-x-2 min-w-0">
                                        <IoDocumentTextSharp
                                            className="text-accent-ink shrink-0"
                                            size="40"
                                        />
                                        <div className="flex flex-col min-w-0">
                                            <span className="text-sm truncate">
                                                {voucher.name}
                                            </span>
                                        </div>
                                    </div>

                                    <span className="hidden sm:block text-sm text-center">
                                        {formatDate(voucher.created_at)}
                                    </span>

                                    <span className="hidden sm:block text-sm text-center">
                                        {formatFileSize(voucher.size)}
                                    </span>

                                    <div className="flex justify-center">
                                        <button
                                            onClick={() => handleDownload(voucher.id, voucher.name)}
                                            className="p-2 text-accent-ink hover:text-primary transition-colors"
                                            title="Descarregar"
                                        >
                                            <IoDownloadOutline size="20" />
                                        </button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    ) : (
                        <div className="text-center py-12">
                            <p className="text-neutral-600 text-lg">
                                Ainda não tens vouchers atribuídos.
                            </p>
                        </div>
                    )}
                </div>
            </div>
        </GenericResponsibilityLayout>
    );
}








