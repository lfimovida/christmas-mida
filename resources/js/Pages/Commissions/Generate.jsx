import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import React from "react";
import TitleInput from "@/Components/TitleInput";
import PrimaryButton from "@/Components/PrimaryButton";
import CheckboxInput from "@/Components/CheckboxInput";
import { FiUploadCloud } from "react-icons/fi";
import { useForm } from "@inertiajs/react";
import DatePicker from "react-datepicker";
import { registerLocale } from "react-datepicker";
import { pt } from "date-fns/locale";
import "react-datepicker/dist/react-datepicker.css";
import styled from "styled-components";
import { handleToast } from "@/Components/toast";
import { useEffect, useState } from "react";

// Register Portuguese Locale
registerLocale("pt", pt);

// Styled DatePicker with larger first letter
const StyledDatePicker = styled(DatePicker)`
  text-transform: capitalize; /* Ensure first letter is uppercase */
  font-size: 14px; /* Normal text size */

  &::first-letter {
    font-size: 1.5em; /* Larger first letter */
    font-weight: bold;
    color: #007bff; /* Optional: Make it blue */
  }
`;

export default function GenerateCommissions({ auth }) {
    const previousMonth = new Date();
    previousMonth.setMonth(previousMonth.getMonth() - 1);
    const [isProcessing, setIsProcessing] = useState(false);
    const [showStatsModal, setShowStatsModal] = useState(false);
    const [importStats, setImportStats] = useState(null);

    const { data, setData, post, processing } = useForm({
        // Real Vida Seguros files (all optional)
        paid_receipts_file: null,
        overdue_file: null,
        in_collection_file: null,
        cancellation_process_file: null,
        cancelled_receipts_file: null,
        month: previousMonth, // Default to previous month (commissions are always for previous month)
        year: previousMonth, // Handles year rollover (Jan → Dec of previous year)
    }, {
        onSuccess: (page) => {
            handleToast({
                message: 'Comissões geradas com sucesso!',
                type: 'success',
                description: 'As comissões foram calculadas e guardadas na base de dados.'
            });
        },
        onError: (errors) => {
            handleToast({
                message: 'Erro ao gerar comissões',
                type: 'error',
                description: 'Ocorreu um erro durante o processamento. Tente novamente.'
            });
        }
    });

    const handleFileChange = (event, fieldName) => {
        const file = event.target.files[0];
        if (file) {
            if (file.size > 16 * 1024 * 1024) {
                handleToast({ type: 'error', message: 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.' });
                event.target.value = '';
                return;
            }
            setData(fieldName, file);
        }
    };

    const handleSubmit = async (event) => {
        event.preventDefault();
        console.log("Form submit triggered!");

        setIsProcessing(true);

        // Convert dates to integers immediately
        const monthValue = data.month ? data.month.getMonth() + 1 : new Date().getMonth() + 1;
        const yearValue = data.year ? data.year.getFullYear() : new Date().getFullYear();

        // Prepare the form data manually
        const formData = new FormData();
        formData.append('month', parseInt(monthValue));
        formData.append('year', parseInt(yearValue));

        // Real Vida Seguros files (all optional)
        if (data.paid_receipts_file) {
            formData.append('paid_receipts_file', data.paid_receipts_file);
        }
        if (data.overdue_file) {
            formData.append('overdue_file', data.overdue_file);
        }
        if (data.in_collection_file) {
            formData.append('in_collection_file', data.in_collection_file);
        }
        if (data.cancellation_process_file) {
            formData.append('cancellation_process_file', data.cancellation_process_file);
        }
        if (data.cancelled_receipts_file) {
            formData.append('cancelled_receipts_file', data.cancelled_receipts_file);
        }

        console.log("Form data prepared:", {
            month: parseInt(monthValue),
            year: parseInt(yearValue)
        });

        try {
            console.log("Sending request to:", route("commissions.generate-post"));

            // Get fresh CSRF token
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

            if (!csrfToken) {
                console.error("CSRF token not found - refreshing page");
                setIsProcessing(false);
                window.location.reload();
                return;
            }

            const response = await fetch(route("commissions.generate-post"), {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json',
                },
                body: formData
            });

            if (response.status === 419) {
                // CSRF token expired - reload page to get fresh token
                console.log("CSRF token expired - reloading page");
                handleToast({
                    message: 'Sessão expirada',
                    type: 'warning',
                    description: 'A recarregar a página para renovar a sessão...'
                });
                setTimeout(() => window.location.reload(), 1500);
                return;
            }

            if (response.ok) {
                console.log("Request successful");

                // Try to get response data with statistics
                const responseData = await response.json().catch(() => ({}));
                console.log("Response data:", responseData);

                setIsProcessing(false);

                // Show statistics modal if available
                if (responseData.importStats && Object.keys(responseData.importStats).length > 0) {
                    setImportStats(responseData);
                    setShowStatsModal(true);
                } else {
                    handleToast({
                        message: 'Comissões geradas com sucesso!',
                        type: 'success',
                        description: responseData.message || 'As comissões foram calculadas e guardadas na base de dados.'
                    });
                }
            } else {
                const errorData = await response.json().catch(() => ({}));
                console.log("Request failed", errorData);

                const errorMessage = errorData.message || 'Ocorreu um erro durante o processamento.';

                handleToast({
                    message: 'Erro ao gerar comissões',
                    type: 'error',
                    description: errorMessage
                });
                setIsProcessing(false);
            }
        } catch (error) {
            console.log("Request error", error);
            handleToast({
                message: 'Erro ao gerar comissões',
                type: 'error',
                description: 'Ocorreu um erro durante o processamento. Verifique a consola para mais detalhes.'
            });
            setIsProcessing(false);
        }
    };

    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Comissões"
            title="Gerar comissões"
        >
            {/* Statistics Modal */}
            {showStatsModal && importStats && (
                <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-[100]" onClick={() => setShowStatsModal(false)}>
                    <div className="bg-white rounded-2xl p-8 max-w-3xl w-full mx-4 max-h-[90vh] overflow-y-auto" onClick={(e) => e.stopPropagation()}>
                        <div className="flex justify-between items-center mb-6">
                            <h2 className="text-2xl font-bold text-primary">📊 Resumo da Importação</h2>
                            <button onClick={() => setShowStatsModal(false)} className="text-gray-500 hover:text-gray-700 text-3xl">×</button>
                        </div>

                        <div className="space-y-6">
                            {/* Overall Success */}
                            <div className="bg-green-50 border border-green-200 rounded-lg p-4">
                                <p className="text-green-800 font-medium">Importação concluída com sucesso!</p>
                                <p className="text-green-700 text-sm mt-1">
                                    Comissões calculadas para {importStats.commissionsGenerated} utilizadores no sistema
                                </p>
                            </div>

                            {/* Import Statistics by File */}
                            {Object.keys(importStats.importStats).length > 0 && (
                                <div>
                                    <h3 className="text-lg font-bold text-gray-800 mb-3">Dados importados dos ficheiros Real Vida:</h3>
                                    <div className="space-y-4">
                                        {Object.entries(importStats.importStats).map(([fileName, stats]) => (
                                            <div key={fileName} className="bg-blue-50 border border-blue-200 rounded-lg p-4">
                                                <div className="flex justify-between items-start mb-3">
                                                    <h4 className="font-semibold text-gray-800 capitalize">
                                                        {fileName.replace(/_/g, ' ').replace('file', '')}
                                                    </h4>
                                                    <span className="text-xs bg-blue-200 text-blue-800 px-2 py-1 rounded">
                                                        {stats.policies_matched ?? 0} apólices encontradas
                                                    </span>
                                                </div>
                                                <div className="grid grid-cols-2 gap-3 text-sm">
                                                    <div className="flex justify-between">
                                                        <span className="text-gray-600">Apólices identificadas:</span>
                                                        <span className="font-semibold text-blue-600">{stats.policies_matched ?? 0}</span>
                                                    </div>
                                                    <div className="flex justify-between">
                                                        <span className="text-gray-600">Pagamentos criados:</span>
                                                        <span className="font-semibold text-green-600">{stats.payments_created ?? 0}</span>
                                                    </div>
                                                    <div className="flex justify-between">
                                                        <span className="text-gray-600">Pagamentos atualizados:</span>
                                                        <span className="font-semibold text-blue-600">{stats.payments_updated ?? 0}</span>
                                                    </div>
                                                    <div className="flex justify-between">
                                                        <span className="text-gray-600">Registos fora do mês:</span>
                                                        <span className="font-semibold text-gray-500">{stats.skipped ?? 0}</span>
                                                    </div>
                                                    {(stats.unmatched ?? 0) > 0 && (
                                                        <div className="flex justify-between col-span-2 bg-orange-100 -mx-2 px-2 py-1 rounded">
                                                            <span className="text-orange-800">Apólices não identificadas:</span>
                                                            <span className="font-semibold text-orange-600">{stats.unmatched}</span>
                                                        </div>
                                                    )}
                                                    {(stats.conflicts ?? 0) > 0 && (
                                                        <div className="flex justify-between col-span-2 bg-red-100 -mx-2 px-2 py-1 rounded">
                                                            <span className="text-red-800">Conflitos detectados:</span>
                                                            <span className="font-semibold text-red-600">{stats.conflicts}</span>
                                                        </div>
                                                    )}
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            )}

                            {/* Unmatched Policies */}
                            {importStats.unmatched && importStats.unmatched.length > 0 && (
                                <div className="bg-amber-50 border border-amber-300 rounded-lg p-4">
                                    <h3 className="text-base font-bold text-amber-900 mb-1">
                                        Apólices não identificadas no sistema ({importStats.unmatched.length})
                                    </h3>
                                    <p className="text-sm text-amber-800 mb-3">
                                        As seguintes apólices existem nos ficheiros da Real Vida Seguros mas não estão registadas
                                        no sistema interno. Verifique se devem ser registadas manualmente ou se podem ser ignoradas.
                                    </p>
                                    <div className="overflow-x-auto">
                                        <table className="w-full text-xs border-collapse">
                                            <thead>
                                                <tr className="bg-amber-100 text-amber-900">
                                                    <th className="text-left p-2 border border-amber-200">Nº Apólice</th>
                                                    <th className="text-left p-2 border border-amber-200">Tomador</th>
                                                    <th className="text-left p-2 border border-amber-200">Produto</th>
                                                    <th className="text-right p-2 border border-amber-200">Prémio Comercial</th>
                                                    <th className="text-left p-2 border border-amber-200">Ficheiro</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {importStats.unmatched.map((row, idx) => (
                                                    <tr key={idx} className={idx % 2 === 0 ? 'bg-white' : 'bg-amber-50'}>
                                                        <td className="p-2 border border-amber-200 font-mono font-semibold">{row.number}</td>
                                                        <td className="p-2 border border-amber-200">{row.tomador ?? '—'}</td>
                                                        <td className="p-2 border border-amber-200">{row.produto ?? '—'}</td>
                                                        <td className="p-2 border border-amber-200 text-right">{row.premio ?? '—'}</td>
                                                        <td className="p-2 border border-amber-200 text-gray-500">{row.source ?? '—'}</td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            )}

                            {/* Errors if any */}
                            {importStats.errors && importStats.errors.length > 0 && (
                                <div className="bg-red-50 border border-red-200 rounded-lg p-4">
                                    <h4 className="font-semibold text-red-800 mb-2">Erros:</h4>
                                    <ul className="list-disc list-inside text-red-700 text-sm space-y-1">
                                        {importStats.errors.map((error, idx) => (
                                            <li key={idx}>{error}</li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                        </div>

                        <div className="mt-6 flex justify-end space-x-3">
                            <button
                                onClick={() => setShowStatsModal(false)}
                                className="px-6 py-2 bg-gray-200 hover:bg-gray-300 rounded-lg font-medium transition"
                            >
                                Fechar
                            </button>
                            <button
                                onClick={() => window.location.reload()}
                                className="px-6 py-2 bg-primary hover:bg-blue-700 text-white rounded-lg font-medium transition"
                            >
                                Recarregar Página
                            </button>
                        </div>
                    </div>
                </div>
            )}

            <form
                onSubmit={handleSubmit}
                className="mt-10 py-12 px-20 bg-white rounded-3xl rounded-tr-none relative"
            >
                {/* Loading Overlay */}
                {isProcessing && (
                    <div className="absolute inset-0 bg-white bg-opacity-90 flex items-center justify-center rounded-3xl z-50">
                        <div className="flex flex-col items-center space-y-4">
                            <svg className="animate-spin h-16 w-16 text-primary" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"></circle>
                                <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                            </svg>
                            <div className="text-center">
                                <p className="text-xl font-bold text-primary">A processar ficheiros...</p>
                                <p className="text-sm text-gray-600 mt-2">Por favor aguarde, isto pode demorar alguns segundos.</p>
                            </div>
                        </div>
                    </div>
                )}

                <div className="flex flex-col space-y-8">
                    {/* Real Vida Seguros Files Section */}
                    <div className="flex flex-col space-y-6">
                        <div className="border-b pb-2">
                            <h2 className="text-xl font-bold text-primary">Ficheiros Real Vida Seguros</h2>
                            <p className="text-sm text-gray-600 mt-1">Todos os ficheiros são opcionais. Carregue apenas os que tem disponíveis.</p>
                        </div>

                        {/* File 1: In Collection */}
                        <div className="flex flex-col space-y-2">
                            <label className="font-medium text-gray-700">
                                1. Apólices com Recibos em Cobrança
                                <span className="text-xs text-gray-500 ml-2">(recibos ainda não pagos pelos clientes)</span>
                            </label>
                            <div className="flex items-center space-x-3">
                                <input
                                    type="file"
                                    id="in_collection_file"
                                    accept=".csv,.xls,.xlsx"
                                    className="hidden"
                                    onChange={(e) => handleFileChange(e, 'in_collection_file')}
                                />
                                <label
                                    htmlFor="in_collection_file"
                                    className="flex items-center space-x-2 cursor-pointer px-4 py-2 bg-orange-50 hover:bg-orange-100 border border-orange-300 rounded-lg transition"
                                >
                                    <FiUploadCloud size={24} className="text-orange-600" />
                                    <span className="text-orange-700 text-sm font-medium">Carregar ficheiro</span>
                                </label>
                                {data.in_collection_file && (
                                    <p className="text-sm text-gray-700 font-medium">✓ {data.in_collection_file.name}</p>
                                )}
                            </div>
                        </div>

                        {/* File 2: Paid Receipts */}
                        <div className="flex flex-col space-y-2">
                            <label className="font-medium text-gray-700">
                                2. Recibos Cobrados
                                <span className="text-xs text-gray-500 ml-2">(confirmar pagamento de carteira e 1º ano)</span>
                            </label>
                            <div className="flex items-center space-x-3">
                                <input
                                    type="file"
                                    id="paid_receipts_file"
                                    accept=".csv,.xls,.xlsx"
                                    className="hidden"
                                    onChange={(e) => handleFileChange(e, 'paid_receipts_file')}
                                />
                                <label
                                    htmlFor="paid_receipts_file"
                                    className="flex items-center space-x-2 cursor-pointer px-4 py-2 bg-green-50 hover:bg-green-100 border border-green-300 rounded-lg transition"
                                >
                                    <FiUploadCloud size={24} className="text-green-600" />
                                    <span className="text-green-700 text-sm font-medium">Carregar ficheiro</span>
                                </label>
                                {data.paid_receipts_file && (
                                    <p className="text-sm text-gray-700 font-medium">✓ {data.paid_receipts_file.name}</p>
                                )}
                            </div>
                        </div>

                        {/* File 3: Overdue Payments */}
                        <div className="flex flex-col space-y-2">
                            <label className="font-medium text-gray-700">
                                3. Apólices com Atraso de Pagamento
                                <span className="text-xs text-gray-500 ml-2">(1ª Etapa)</span>
                            </label>
                            <div className="flex items-center space-x-3">
                                <input
                                    type="file"
                                    id="overdue_file"
                                    accept=".csv,.xls,.xlsx"
                                    className="hidden"
                                    onChange={(e) => handleFileChange(e, 'overdue_file')}
                                />
                                <label
                                    htmlFor="overdue_file"
                                    className="flex items-center space-x-2 cursor-pointer px-4 py-2 bg-yellow-50 hover:bg-yellow-100 border border-yellow-300 rounded-lg transition"
                                >
                                    <FiUploadCloud size={24} className="text-yellow-600" />
                                    <span className="text-yellow-700 text-sm font-medium">Carregar ficheiro</span>
                                </label>
                                {data.overdue_file && (
                                    <p className="text-sm text-gray-700 font-medium">✓ {data.overdue_file.name}</p>
                                )}
                            </div>
                        </div>

                        {/* File 4: Cancellation Process */}
                        <div className="flex flex-col space-y-2">
                            <label className="font-medium text-gray-700">
                                4. Apólices em Processo de Anulação
                                <span className="text-xs text-gray-500 ml-2">(2ª Etapa)</span>
                            </label>
                            <div className="flex items-center space-x-3">
                                <input
                                    type="file"
                                    id="cancellation_process_file"
                                    accept=".csv,.xls,.xlsx"
                                    className="hidden"
                                    onChange={(e) => handleFileChange(e, 'cancellation_process_file')}
                                />
                                <label
                                    htmlFor="cancellation_process_file"
                                    className="flex items-center space-x-2 cursor-pointer px-4 py-2 bg-red-50 hover:bg-red-100 border border-red-300 rounded-lg transition"
                                >
                                    <FiUploadCloud size={24} className="text-red-600" />
                                    <span className="text-red-700 text-sm font-medium">Carregar ficheiro</span>
                                </label>
                                {data.cancellation_process_file && (
                                    <p className="text-sm text-gray-700 font-medium">✓ {data.cancellation_process_file.name}</p>
                                )}
                            </div>
                        </div>

                        {/* File 5: Cancelled Receipts */}
                    <div className="flex flex-col space-y-2">
                            <label className="font-medium text-gray-700">
                                5. Recibos Anulados
                                <span className="text-xs text-gray-500 ml-2">(3ª Etapa)</span>
                            </label>
                            <div className="flex items-center space-x-3">
                                <input
                                    type="file"
                                    id="cancelled_receipts_file"
                                    accept=".csv,.xls,.xlsx"
                                    className="hidden"
                                    onChange={(e) => handleFileChange(e, 'cancelled_receipts_file')}
                                />
                                <label
                                    htmlFor="cancelled_receipts_file"
                                    className="flex items-center space-x-2 cursor-pointer px-4 py-2 bg-gray-100 hover:bg-gray-200 border border-gray-300 rounded-lg transition"
                                >
                                    <FiUploadCloud size={24} className="text-gray-600" />
                                    <span className="text-gray-700 text-sm font-medium">Carregar ficheiro</span>
                                </label>
                                {data.cancelled_receipts_file && (
                                    <p className="text-sm text-gray-700 font-medium">✓ {data.cancelled_receipts_file.name}</p>
                                )}
                            </div>
                        </div>
                    </div>

                    {/* Month & Year Selectors with Larger First Letter */}
                    <div className="flex flex-col space-y-2">
                        <TitleInput title="Data para gerar as comissões" />

                        {/* Row Layout with Compact Spacing */}
                        <div className="flex items-end gap-6">
                            {/* Month Selector */}
                            <div className="flex flex-col">
                                <label className="font-medium text-primary text-sm">Mês</label>
                                <StyledDatePicker
                                    selected={data.month}
                                    onChange={(date) => setData("month", date)}
                                    dateFormat="MMMM" // Show full month name
                                    showMonthYearPicker
                                    locale="pt" // Portuguese language
                                    className="border p-2 rounded-md text-black text-sm w-28 focus:border-primary"
                                />
                            </div>

                            {/* Year Selector */}
                            <div className="flex flex-col">
                                <label className="font-medium text-primary text-sm">Ano</label>
                                <DatePicker
                                    selected={data.year}
                                    onChange={(date) => setData("year", date)}
                                    dateFormat="yyyy" // Year format
                                    showYearPicker
                                    locale="pt"
                                    className="border p-2 rounded-md text-sm w-20 focus:border-primary"
                                />
                            </div>
                        </div>
                    </div>

                    {/* Submit Button */}
                    <div className="flex justify-end">
                        <PrimaryButton type="submit" disabled={isProcessing}>
                            {isProcessing ? (
                                <span className="flex items-center space-x-2">
                                    <svg className="animate-spin h-5 w-5 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                        <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"></circle>
                                        <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                    </svg>
                                    <span>A processar...</span>
                                </span>
                            ) : (
                                "Gerar comissões"
                            )}
                        </PrimaryButton>
                    </div>
                </div>
            </form>
        </GenericResponsibilityLayout>
    );
}
