import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import React from "react";
import TitleInput from "@/Components/TitleInput";
import PrimaryButton from "@/Components/PrimaryButton";
import Modal from "@/Components/Modal";
import { Button } from "@/Components/ui/button";
import CheckboxInput from "@/Components/CheckboxInput";
import { FiUploadCloud } from "react-icons/fi";
import { useForm } from "@inertiajs/react";
import DatePicker from "react-datepicker";
import { registerLocale } from "react-datepicker";
import { pt } from "date-fns/locale";
import "react-datepicker/dist/react-datepicker.css";
import styled from "styled-components";
import { handleToast } from "@/Components/toast";
import { useEffect, useState, useCallback } from "react";
import GeneratedCommissionsSection from "@/Components/Comissoes/GeneratedCommissionsSection";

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

export default function GenerateCommissions({ auth, publishedMonths = [], paidMonths = [] }) {
    const previousMonth = new Date();
    previousMonth.setMonth(previousMonth.getMonth() - 1);
    const [isProcessing, setIsProcessing] = useState(false);
    // Uploads whose name matched no pattern; the server identifies them by content.
    const [unclassifiedFiles, setUnclassifiedFiles] = useState([]);
    const [showStatsModal, setShowStatsModal] = useState(false);
    const [importStats, setImportStats] = useState(null);

    const { data, setData, post, processing } = useForm({
        // Real Vida Seguros files (all optional)
        extract_pdf_file: null,
        paid_receipts_file: null,
        overdue_file: null,
        in_collection_file: null,
        cancellation_process_file: null,
        cancelled_receipts_file: null,
        month: previousMonth, // Default to previous month (commissions are always for previous month)
        year: previousMonth, // Handles year rollover (Jan → Dec of previous year)
        use_current_rates: false, // Toggle: override historical rates with current ones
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

    const classifyAndSetFiles = (files) => {
        const patterns = [
            // PDF extract takes precedence over the xls names so that the
            // "Extrato_Conta_Efectiva*" PDF never gets misrouted into an xls slot.
            { pattern: /extrato.*conta.*efectiva|extrato_conta_efectiva|^extrato.*\.pdf$/i, field: 'extract_pdf_file' },
            { pattern: /recibos?\s*cobrad/i, field: 'paid_receipts_file' },
            { pattern: /atraso/i, field: 'overdue_file' },
            { pattern: /cobran/i, field: 'in_collection_file' },
            { pattern: /anulados/i, field: 'cancelled_receipts_file' },
            { pattern: /anula/i, field: 'cancellation_process_file' },
        ];

        const updates = {};
        const unnamed = [];

        files.forEach((file) => {
            if (file.size > 16 * 1024 * 1024) {
                handleToast({ type: 'error', message: `Ficheiro ${file.name} excede 16MB.` });
                return;
            }
            // Normalize Unicode to composed form (NFC) to handle macOS decomposed filenames
            const name = file.name.normalize('NFC');
            let matched = false;
            for (const { pattern, field } of patterns) {
                if (pattern.test(name)) {
                    updates[field] = file;
                    matched = true;
                    break;
                }
            }
            if (!matched) unnamed.push(file);
        });

        if (Object.keys(updates).length > 0) {
            setData(data => ({ ...data, ...updates }));
        }
        // Files the name patterns miss are no longer thrown away: they are sent
        // along and the server identifies them by their columns. RVS exports
        // every report as "ListaDeRecibos.xls", so dropping them here meant the
        // close ran with no files at all and generated from stale data.
        if (unnamed.length > 0) {
            setUnclassifiedFiles(current => [...current, ...unnamed]);
            handleToast({
                type: 'info',
                message: unnamed.length === 1
                    ? '1 ficheiro será identificado pelo conteúdo.'
                    : `${unnamed.length} ficheiros serão identificados pelo conteúdo.`,
            });
        }
        if (Object.keys(updates).length > 0 && unnamed.length === 0) {
            handleToast({ type: 'success', message: `${Object.keys(updates).length} ficheiros classificados automaticamente.` });
        }
    };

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

    const selectedMonthNumber = data.month ? data.month.getMonth() + 1 : null;
    const selectedYearNumber = data.year ? data.year.getFullYear() : null;
    const selectedMonthIsPublished = Boolean(
        selectedMonthNumber && selectedYearNumber && (publishedMonths || []).some(
            (p) => Number(p.year) === selectedYearNumber && Number(p.month) === selectedMonthNumber,
        ),
    );

    // LF-100421 — mês com comissões pagas ou recibos: nunca se regenera, e ao
    // contrário do «publicado» não há saída. O servidor recusa na mesma.
    const selectedMonthIsPaid = Boolean(
        selectedMonthNumber && selectedYearNumber && (paidMonths || []).some(
            (p) => Number(p.year) === selectedYearNumber && Number(p.month) === selectedMonthNumber,
        ),
    );

    const handleSubmit = async (event) => {
        event.preventDefault();

        if (selectedMonthIsPaid) {
            handleToast({
                type: 'error',
                message: 'Mês pago — não pode ser regenerado',
                description: 'Este mês já tem comissões pagas ou recibos carregados. Regenerar repunha-as em «Pendente de Recibo» e apagava os recibos.',
            });
            return;
        }

        if (selectedMonthIsPublished) {
            handleToast({
                type: 'error',
                message: 'Mês publicado — despublicar primeiro',
                description: 'Despublique o mês em "Comissões geradas" antes de regenerar.',
            });
            return;
        }

        setIsProcessing(true);

        // Convert dates to integers immediately
        const monthValue = data.month ? data.month.getMonth() + 1 : new Date().getMonth() + 1;
        const yearValue = data.year ? data.year.getFullYear() : new Date().getFullYear();

        // Prepare the form data manually
        const formData = new FormData();
        formData.append('month', parseInt(monthValue));
        formData.append('year', parseInt(yearValue));

        // Override historical rates with current ones
        if (data.use_current_rates) {
            formData.append('use_current_rates', '1');
        }

        // Real Vida Seguros files (all optional)
        if (data.extract_pdf_file) {
            formData.append('extract_pdf_file', data.extract_pdf_file);
        }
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
        unclassifiedFiles.forEach((file) => {
            formData.append('unclassified_files[]', file);
        });


        try {
            const response = await window.axios.post(route("commissions.generate-post"), formData);
            const responseData = response.data;

            setIsProcessing(false);
            setUnclassifiedFiles([]);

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
        } catch (error) {
            if (error.response?.status === 419) {
                handleToast({
                    message: 'Sessão expirada',
                    type: 'warning',
                    description: 'A recarregar a página para renovar a sessão...'
                });
                setTimeout(() => window.location.reload(), 1500);
                return;
            }

            const errorMessage = error.response?.data?.message || 'Ocorreu um erro durante o processamento.';
            handleToast({
                message: 'Erro ao gerar comissões',
                type: 'error',
                description: errorMessage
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
            {/* Statistics Modal — Modal partilhado (LF-100369 B4) */}
            <Modal
                show={Boolean(showStatsModal && importStats)}
                onClose={() => setShowStatsModal(false)}
                maxWidth="3xl"
                zIndex="z-[100]"
                labelledBy="import-stats-title"
                panelClassName="mb-0 p-8 max-h-[90vh] overflow-y-auto"
            >
                {importStats && (
                    <>
                        <div className="flex justify-between items-center mb-6">
                            <h2 id="import-stats-title" className="text-2xl font-bold text-primary">📊 Resumo da Importação</h2>
                            <button type="button" aria-label="Fechar" onClick={() => setShowStatsModal(false)} className="rounded-full px-2 text-neutral-600 hover:text-neutral-800 text-3xl leading-none focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-800">×</button>
                        </div>

                        <div className="space-y-6">
                            {/* Overall Success */}
                            <div className="bg-success-light border border-success/30 rounded-2xl p-4">
                                <p className="text-success font-medium">Importação concluída com sucesso!</p>
                                <p className="text-success text-sm mt-1">
                                    Comissões calculadas para {importStats.commissionsGenerated} utilizadores no sistema
                                </p>
                            </div>

                            {/* Whether the "Apólices em Risco" mirror was refreshed from
                                these same uploads. Lives here because the modal replaces
                                the success toast whenever there are import stats, and the
                                message would otherwise never reach the user. */}
                            {importStats.message && (
                                <div className="bg-info-light border border-info/30 rounded-2xl p-4">
                                    <p className="text-info text-sm">{importStats.message}</p>
                                </div>
                            )}

                            {/* Import Statistics by File */}
                            {Object.keys(importStats.importStats).length > 0 && (
                                <div>
                                    <h3 className="text-lg font-bold text-neutral-800 mb-3">Dados importados dos ficheiros Real Vida:</h3>
                                    <div className="space-y-4">
                                        {Object.entries(importStats.importStats).map(([fileName, stats]) => (
                                            <div key={fileName} className="bg-info-light border border-info/30 rounded-2xl p-4">
                                                <div className="flex justify-between items-start mb-3">
                                                    <h4 className="font-semibold text-neutral-800">
                                                        {{ extract_pdf_file: 'Extrato RVS (PDF)', paid_receipts_file: 'Recibos Cobrados', overdue_file: 'Apólices com Atraso', in_collection_file: 'Apólices em Cobrança', cancellation_process_file: 'Apólices em Anulação', cancelled_receipts_file: 'Recibos Anulados' }[fileName] || fileName}
                                                    </h4>
                                                    <span className="text-xs bg-white text-info px-2 py-1 rounded-full">
                                                        {stats.policies_matched ?? 0} apólices encontradas
                                                    </span>
                                                </div>
                                                <div className="grid grid-cols-2 gap-3 text-sm">
                                                    <div className="flex justify-between">
                                                        <span className="text-neutral-600">Apólices identificadas:</span>
                                                        <span className="font-semibold text-info">{stats.policies_matched ?? 0}</span>
                                                    </div>
                                                    <div className="flex justify-between">
                                                        <span className="text-neutral-600">Pagamentos criados:</span>
                                                        <span className="font-semibold text-success">{stats.payments_created ?? 0}</span>
                                                    </div>
                                                    <div className="flex justify-between">
                                                        <span className="text-neutral-600">Pagamentos atualizados:</span>
                                                        <span className="font-semibold text-info">{stats.payments_updated ?? 0}</span>
                                                    </div>
                                                    <div className="flex justify-between">
                                                        <span className="text-neutral-600">Registos fora do mês:</span>
                                                        <span className="font-semibold text-neutral-600">{stats.skipped ?? 0}</span>
                                                    </div>
                                                    {(stats.unmatched ?? 0) > 0 && (
                                                        <div className="flex justify-between col-span-2 bg-warning-light -mx-2 px-2 py-1 rounded-full">
                                                            <span className="text-warning">Apólices não identificadas:</span>
                                                            <span className="font-semibold text-warning">{stats.unmatched}</span>
                                                        </div>
                                                    )}
                                                    {(stats.conflicts ?? 0) > 0 && (
                                                        <div className="flex justify-between col-span-2 bg-danger-light -mx-2 px-2 py-1 rounded-full">
                                                            <span className="text-danger">Conflitos detectados:</span>
                                                            <span className="font-semibold text-danger">{stats.conflicts}</span>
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
                                <div className="bg-warning-light border border-warning/30 rounded-2xl p-4">
                                    <h3 className="text-base font-bold text-warning mb-1">
                                        Apólices não identificadas no sistema ({importStats.unmatched.length})
                                    </h3>
                                    <p className="text-sm text-neutral-800 mb-3">
                                        As seguintes apólices existem nos ficheiros da Real Vida Seguros mas não estão registadas
                                        no sistema interno. Verifique se devem ser registadas manualmente ou se podem ser ignoradas.
                                    </p>
                                    <div className="overflow-x-auto">
                                        <table className="w-full text-xs border-collapse">
                                            <thead>
                                                <tr className="bg-warning-light text-warning">
                                                    <th className="text-left p-2 border border-warning/30">Nº Apólice</th>
                                                    <th className="text-left p-2 border border-warning/30">Tomador</th>
                                                    <th className="text-left p-2 border border-warning/30">Produto</th>
                                                    <th className="text-right p-2 border border-warning/30">Prémio Comercial</th>
                                                    <th className="text-left p-2 border border-warning/30">Ficheiro</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {importStats.unmatched.map((row, idx) => (
                                                    <tr key={idx} className={idx % 2 === 0 ? 'bg-white' : 'bg-warning-light'}>
                                                        <td className="p-2 border border-warning/30 font-mono font-semibold">{row.number}</td>
                                                        <td className="p-2 border border-warning/30">{row.tomador ?? '—'}</td>
                                                        <td className="p-2 border border-warning/30">{row.produto ?? '—'}</td>
                                                        <td className="p-2 border border-warning/30 text-right">{row.premio ?? '—'}</td>
                                                        <td className="p-2 border border-warning/30 text-neutral-600">{row.source ?? '—'}</td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            )}

                            {/* Errors if any */}
                            {importStats.errors && importStats.errors.length > 0 && (
                                <div className="bg-danger-light border border-danger/30 rounded-2xl p-4">
                                    <h4 className="font-semibold text-danger mb-2">Erros:</h4>
                                    <ul className="list-disc list-inside text-danger text-sm space-y-1">
                                        {importStats.errors.map((error, idx) => (
                                            <li key={idx}>{error}</li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                        </div>

                        <div className="mt-6 flex justify-end gap-3">
                            <Button variant="secondary" type="button" onClick={() => setShowStatsModal(false)}>
                                Fechar
                            </Button>
                            <Button type="button" variant="primary" onClick={() => window.location.reload()}>
                                Recarregar Página
                            </Button>
                        </div>
                    </>
                )}
            </Modal>

            <form
                onSubmit={handleSubmit}
                className="mt-10 py-8 lg:py-12 px-4 sm:px-8 lg:px-20 bg-white rounded-2xl rounded-tr-none relative"
            >
                {/* Loading Overlay */}
                {isProcessing && (
                    <div className="absolute inset-0 bg-white bg-opacity-90 flex items-center justify-center rounded-2xl z-50">
                        <div className="flex flex-col items-center space-y-4">
                            <svg className="animate-spin h-16 w-16 text-primary" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"></circle>
                                <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                            </svg>
                            <div className="text-center">
                                <p className="text-xl font-bold text-primary">A processar ficheiros...</p>
                                <p className="text-sm text-neutral-700 mt-2">Por favor aguarde, isto pode demorar alguns segundos.</p>
                            </div>
                        </div>
                    </div>
                )}

                <div className="flex flex-col space-y-8">
                    {selectedMonthIsPaid ? (
                        <div className="bg-red-50 border border-red-300 rounded-lg p-4">
                            <p className="text-red-900 font-semibold">Este mês já foi pago.</p>
                            <p className="text-sm text-red-800 mt-1">
                                Tem comissões pagas ou recibos carregados, por isso não pode ser regenerado. Regenerar repunha as comissões em «Pendente de Recibo» e apagava os recibos dos agentes.
                            </p>
                        </div>
                    ) : selectedMonthIsPublished && (
                        <div className="bg-amber-50 border border-amber-300 rounded-lg p-4">
                            <p className="text-amber-900 font-semibold">Este mês já está publicado.</p>
                            <p className="text-sm text-amber-800 mt-1">
                                Para regenerar as comissões, primeiro despublique o mês em <span className="font-semibold">"Comissões Geradas"</span> abaixo. Esta proteção evita reescrever comissões já visíveis para a equipa.
                            </p>
                        </div>
                    )}

                    {/* Real Vida Seguros Files Section — Drag & Drop */}
                    <div className="flex flex-col space-y-6">
                        <div className="border-b pb-2">
                            <h2 className="text-xl font-bold text-primary">Ficheiros Real Vida Seguros</h2>
                            <p className="text-sm text-neutral-700 mt-1">Arraste todos os ficheiros RVS para a zona abaixo. São identificados pelo nome e, quando o nome não chega, pelo conteúdo — não é preciso renomeá-los.</p>
                        </div>

                        {/* Drop Zone */}
                        <div
                            className="border-2 border-dashed border-neutral-200 rounded-2xl p-8 text-center hover:border-primary hover:bg-blue-50 transition cursor-pointer"
                            onDragOver={(e) => { e.preventDefault(); e.currentTarget.classList.add('border-primary', 'bg-blue-50'); }}
                            onDragLeave={(e) => { e.currentTarget.classList.remove('border-primary', 'bg-blue-50'); }}
                            onDrop={(e) => {
                                e.preventDefault();
                                e.currentTarget.classList.remove('border-primary', 'bg-blue-50');
                                const files = Array.from(e.dataTransfer.files);
                                classifyAndSetFiles(files);
                            }}
                            onClick={() => document.getElementById('bulk_file_input').click()}
                        >
                            <FiUploadCloud size={48} className="text-neutral-600 mx-auto mb-3" />
                            <p className="text-neutral-700 font-medium">Arraste os ficheiros RVS aqui ou clique para selecionar</p>
                            <p className="text-xs text-neutral-600 mt-1">Aceita PDF do Extrato + .xls, .xlsx, .csv (max. 16MB cada)</p>
                        </div>
                        <input
                            type="file"
                            id="bulk_file_input"
                            accept=".csv,.xls,.xlsx,.pdf"
                            multiple
                            className="hidden"
                            onChange={(e) => classifyAndSetFiles(Array.from(e.target.files))}
                        />

                        {/* Classified Files Preview */}
                        {(data.extract_pdf_file || data.paid_receipts_file || data.overdue_file || data.in_collection_file || data.cancellation_process_file || data.cancelled_receipts_file) && (
                            <div className="space-y-2">
                                {[
                                    { key: 'extract_pdf_file', label: 'Extrato RVS (PDF)', color: 'blue' },
                                    { key: 'in_collection_file', label: 'Apólices em Cobrança', color: 'orange' },
                                    { key: 'paid_receipts_file', label: 'Recibos Cobrados', color: 'green' },
                                    { key: 'overdue_file', label: 'Apólices com Atraso', color: 'yellow' },
                                    { key: 'cancellation_process_file', label: 'Apólices em Anulação', color: 'red' },
                                    { key: 'cancelled_receipts_file', label: 'Recibos Anulados', color: 'gray' },
                                ].map(({ key, label, color }) => data[key] && (
                                    <div key={key} className={`flex items-center justify-between px-4 py-2 bg-${color}-50 border border-${color}-200 rounded-lg`}>
                                        <div className="flex items-center space-x-2">
                                            <span className={`text-${color}-600 font-medium text-sm`}>{label}</span>
                                            <span className="text-neutral-600 text-xs">— {data[key].name}</span>
                                        </div>
                                        <button type="button" onClick={() => setData(key, null)} className="text-neutral-600 hover:text-red-500 text-lg">&times;</button>
                                    </div>
                                ))}
                            </div>
                        )}

                        {/* Files the name patterns missed — shown so they are visibly
                            part of the upload instead of silently discarded. */}
                        {unclassifiedFiles.length > 0 && (
                            <div className="space-y-2">
                                {unclassifiedFiles.map((file, i) => (
                                    <div key={`${file.name}-${file.size}-${file.lastModified}-${i}`} className="flex items-center justify-between px-4 py-2 bg-blue-50 border border-blue-200 rounded-lg">
                                        <div className="flex items-center space-x-2">
                                            <span className="text-blue-700 font-medium text-sm">A identificar pelo conteúdo</span>
                                            <span className="text-neutral-600 text-xs">— {file.name}</span>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() => setUnclassifiedFiles(current => current.filter((_, idx) => idx !== i))}
                                            className="text-neutral-600 hover:text-red-500 text-lg"
                                            aria-label={`Remover ${file.name}`}
                                        >
                                            &times;
                                        </button>
                                    </div>
                                ))}
                            </div>
                        )}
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
                                    className="border p-2 rounded-lg text-black text-sm w-28 focus:border-primary"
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
                                    className="border p-2 rounded-lg text-sm w-20 focus:border-primary"
                                />
                            </div>
                        </div>
                    </div>

                    {/* Rate override toggle */}
                    <div className="bg-blue-50 border border-blue-200 rounded-lg p-4">
                        <label className="flex items-start gap-3 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={data.use_current_rates}
                                onChange={(e) => setData('use_current_rates', e.target.checked)}
                                className="mt-1 rounded-none border-blue-300 text-blue-600 focus:ring-blue-500"
                            />
                            <div>
                                <span className="font-semibold text-sm text-blue-800">
                                    Usar taxas atuais (ignorar histórico)
                                </span>
                                <p className="text-xs text-blue-600 mt-1">
                                    Por defeito, as comissões são calculadas com as taxas que estavam em vigor no mês selecionado.
                                    Ative esta opção para usar as taxas atuais em vez das históricas (ex: se uma taxa foi alterada após o mês em questão).
                                </p>
                            </div>
                        </label>
                    </div>

                    {/* Submit Button */}
                    <div className="flex justify-end">
                        <PrimaryButton type="submit" disabled={isProcessing || selectedMonthIsPaid || selectedMonthIsPublished}>
                            {isProcessing ? (
                                <span className="flex items-center space-x-2">
                                    <svg className="animate-spin h-5 w-5 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                        <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"></circle>
                                        <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                    </svg>
                                    <span>A processar...</span>
                                </span>
                            ) : selectedMonthIsPaid ? (
                                "Mês pago — não pode ser regenerado"
                            ) : selectedMonthIsPublished ? (
                                "Mês publicado — despublicar primeiro"
                            ) : (
                                "Gerar comissões"
                            )}
                        </PrimaryButton>
                    </div>
                </div>
            </form>

            {/* Generated Commissions / Publish Toggle */}
            <div className="mt-10">
                <GeneratedCommissionsSection />
            </div>
        </GenericResponsibilityLayout>
    );
}
