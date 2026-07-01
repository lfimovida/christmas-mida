import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import React, { useState } from "react";
import TitleInput from "@/Components/TitleInput";
import PrimaryButton from "@/Components/PrimaryButton";
import { FiUploadCloud } from "react-icons/fi";
import { useForm } from "@inertiajs/react";
import DatePicker, { registerLocale } from "react-datepicker";
import { pt } from "date-fns/locale";
import "react-datepicker/dist/react-datepicker.css";
import { handleToast } from "@/Components/toast";

registerLocale("pt", pt);

const FILE_SLOTS = [
    { key: "extract_pdf_file", label: "Extrato RVS (PDF)", color: "blue" },
    { key: "in_collection_file", label: "Apólices em Cobrança", color: "orange" },
    { key: "paid_receipts_file", label: "Recibos Cobrados", color: "green" },
    { key: "overdue_file", label: "Apólices com Atraso", color: "yellow" },
    { key: "cancellation_process_file", label: "Apólices em Anulação", color: "red" },
    { key: "cancelled_receipts_file", label: "Recibos Anulados", color: "gray" },
];

export default function RvsSync({ auth, commissionSource, recentSyncs = [] }) {
    const previousMonth = new Date();
    previousMonth.setMonth(previousMonth.getMonth() - 1);
    const [isProcessing, setIsProcessing] = useState(false);
    const [result, setResult] = useState(null);

    const { data, setData } = useForm({
        extract_pdf_file: null,
        paid_receipts_file: null,
        overdue_file: null,
        in_collection_file: null,
        cancellation_process_file: null,
        cancelled_receipts_file: null,
        month: previousMonth,
        year: previousMonth,
    });

    const classifyAndSetFiles = (files) => {
        const patterns = [
            { pattern: /extrato.*conta.*efectiva|extrato_conta_efectiva|^extrato.*\.pdf$/i, field: "extract_pdf_file" },
            { pattern: /recibos?\s*cobrad/i, field: "paid_receipts_file" },
            { pattern: /atraso/i, field: "overdue_file" },
            { pattern: /cobran/i, field: "in_collection_file" },
            { pattern: /anulados/i, field: "cancelled_receipts_file" },
            { pattern: /anula/i, field: "cancellation_process_file" },
        ];
        const updates = {};
        const unclassified = [];
        files.forEach((file) => {
            if (file.size > 16 * 1024 * 1024) {
                handleToast({ type: "error", message: `Ficheiro ${file.name} excede 16MB.` });
                return;
            }
            const name = file.name.normalize("NFC");
            let matched = false;
            for (const { pattern, field } of patterns) {
                if (pattern.test(name)) {
                    updates[field] = file;
                    matched = true;
                    break;
                }
            }
            if (!matched) unclassified.push(file.name);
        });
        if (Object.keys(updates).length > 0) setData((d) => ({ ...d, ...updates }));
        if (unclassified.length > 0) {
            handleToast({ type: "warning", message: `Ficheiros não classificados: ${unclassified.join(", ")}` });
        } else if (Object.keys(updates).length > 0) {
            handleToast({ type: "success", message: `${Object.keys(updates).length} ficheiros classificados.` });
        }
    };

    const hasAnyFile = FILE_SLOTS.some(({ key }) => data[key]);

    const handleSubmit = async (event) => {
        event.preventDefault();
        if (!hasAnyFile) {
            handleToast({ type: "error", message: "Carregue pelo menos um ficheiro RVS." });
            return;
        }
        setIsProcessing(true);
        setResult(null);

        const formData = new FormData();
        formData.append("month", data.month ? data.month.getMonth() + 1 : new Date().getMonth() + 1);
        formData.append("year", data.year ? data.year.getFullYear() : new Date().getFullYear());
        FILE_SLOTS.forEach(({ key }) => {
            if (data[key]) formData.append(key, data[key]);
        });

        try {
            const response = await window.axios.post(route("rvs.sync.store"), formData);
            setResult(response.data);
            handleToast({
                type: "success",
                message: "Sincronização concluída",
                description: response.data.message,
            });
        } catch (error) {
            if (error.response?.status === 419) {
                handleToast({ type: "warning", message: "Sessão expirada — a recarregar..." });
                setTimeout(() => window.location.reload(), 1500);
                return;
            }
            handleToast({
                type: "error",
                message: "Erro na sincronização",
                description: error.response?.data?.message || "Ocorreu um erro durante o processamento.",
            });
        } finally {
            setIsProcessing(false);
        }
    };

    return (
        <GenericResponsibilityLayout auth={auth} headerTitle="Sincronização RVS" title="Sincronização RVS">
            <form onSubmit={handleSubmit} className="mt-10 py-12 px-20 bg-white rounded-3xl rounded-tr-none relative">
                {isProcessing && (
                    <div className="absolute inset-0 bg-white bg-opacity-90 flex items-center justify-center rounded-3xl z-50">
                        <div className="flex flex-col items-center space-y-4">
                            <svg className="animate-spin h-16 w-16 text-primary" viewBox="0 0 24 24" fill="none">
                                <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
                                <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
                            </svg>
                            <p className="text-xl font-bold text-primary">A sincronizar...</p>
                        </div>
                    </div>
                )}

                <div className="flex flex-col space-y-8">
                    <div className="bg-blue-50 border border-blue-200 rounded-lg p-4">
                        <p className="text-sm text-blue-800">
                            Atualize o estado das apólices e pagamentos a partir dos ficheiros RVS{" "}
                            <strong>sem gerar comissões</strong>. Os mesmos ficheiros da geração de comissões são aceites; aqui
                            apenas atualizamos pagamentos, aniversários e apólices em risco.
                            <span className="block mt-1 text-blue-600">
                                Fonte de comissões configurada: <strong>{commissionSource}</strong>
                            </span>
                        </p>
                    </div>

                    <div className="flex flex-col space-y-6">
                        <div className="border-b pb-2">
                            <h2 className="text-xl font-bold text-primary">Ficheiros Real Vida Seguros</h2>
                            <p className="text-sm text-gray-600 mt-1">
                                Arraste todos os ficheiros RVS para a zona abaixo. Serão classificados automaticamente pelo nome.
                            </p>
                        </div>

                        <div
                            className="border-2 border-dashed border-gray-300 rounded-xl p-8 text-center hover:border-primary hover:bg-blue-50 transition cursor-pointer"
                            onDragOver={(e) => { e.preventDefault(); e.currentTarget.classList.add("border-primary", "bg-blue-50"); }}
                            onDragLeave={(e) => e.currentTarget.classList.remove("border-primary", "bg-blue-50")}
                            onDrop={(e) => {
                                e.preventDefault();
                                e.currentTarget.classList.remove("border-primary", "bg-blue-50");
                                classifyAndSetFiles(Array.from(e.dataTransfer.files));
                            }}
                            onClick={() => document.getElementById("rvs_sync_input").click()}
                        >
                            <FiUploadCloud size={48} className="text-gray-400 mx-auto mb-3" />
                            <p className="text-gray-600 font-medium">Arraste os ficheiros RVS aqui ou clique para selecionar</p>
                            <p className="text-xs text-gray-400 mt-1">Aceita PDF do Extrato + .xls, .xlsx, .csv (max. 16MB cada)</p>
                        </div>
                        <input
                            type="file"
                            id="rvs_sync_input"
                            accept=".csv,.xls,.xlsx,.pdf"
                            multiple
                            className="hidden"
                            onChange={(e) => classifyAndSetFiles(Array.from(e.target.files))}
                        />

                        {hasAnyFile && (
                            <div className="space-y-2">
                                {FILE_SLOTS.map(({ key, label, color }) => data[key] && (
                                    <div key={key} className={`flex items-center justify-between px-4 py-2 bg-${color}-50 border border-${color}-200 rounded-lg`}>
                                        <div className="flex items-center space-x-2">
                                            <span className={`text-${color}-600 font-medium text-sm`}>{label}</span>
                                            <span className="text-gray-500 text-xs">— {data[key].name}</span>
                                        </div>
                                        <button type="button" onClick={() => setData(key, null)} className="text-gray-400 hover:text-red-500 text-lg">&times;</button>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>

                    <div className="flex flex-col space-y-2">
                        <TitleInput title="Mês/ano de referência dos recibos" />
                        <div className="flex items-end gap-6">
                            <div className="flex flex-col">
                                <label className="font-medium text-primary text-sm">Mês</label>
                                <DatePicker
                                    selected={data.month}
                                    onChange={(date) => setData("month", date)}
                                    dateFormat="MMMM"
                                    showMonthYearPicker
                                    locale="pt"
                                    className="border p-2 rounded-md text-black text-sm w-28 focus:border-primary"
                                />
                            </div>
                            <div className="flex flex-col">
                                <label className="font-medium text-primary text-sm">Ano</label>
                                <DatePicker
                                    selected={data.year}
                                    onChange={(date) => setData("year", date)}
                                    dateFormat="yyyy"
                                    showYearPicker
                                    locale="pt"
                                    className="border p-2 rounded-md text-sm w-20 focus:border-primary"
                                />
                            </div>
                        </div>
                    </div>

                    <div className="flex justify-end">
                        <PrimaryButton type="submit" disabled={isProcessing || !hasAnyFile}>
                            {isProcessing ? "A sincronizar..." : "Sincronizar RVS"}
                        </PrimaryButton>
                    </div>

                    {result && (
                        <div className="bg-green-50 border border-green-200 rounded-lg p-4">
                            <p className="text-green-800 font-medium">{result.message}</p>
                            {result.newly_at_risk > 0 && (
                                <p className="text-sm text-amber-700 mt-1">
                                    {result.newly_at_risk} apólice(s) entraram em risco de cancelamento nesta sincronização.
                                </p>
                            )}
                            {result.unmatched?.length > 0 && (
                                <p className="text-sm text-gray-600 mt-1">
                                    {result.unmatched.length} apólice(s) dos ficheiros não foram encontradas no sistema.
                                </p>
                            )}
                        </div>
                    )}
                </div>
            </form>

            <div className="mt-10 bg-white rounded-3xl p-8">
                <h2 className="text-xl font-bold text-primary mb-4">Sincronizações recentes</h2>
                {recentSyncs.length === 0 ? (
                    <p className="text-gray-500 text-sm">Ainda não há sincronizações registadas.</p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm border-collapse">
                            <thead>
                                <tr className="bg-gray-100 text-gray-700 text-left">
                                    <th className="p-2 border">Data</th>
                                    <th className="p-2 border">Por</th>
                                    <th className="p-2 border">Período</th>
                                    <th className="p-2 border text-right">Apólices</th>
                                    <th className="p-2 border text-right">Recibos</th>
                                    <th className="p-2 border text-right">Não encontradas</th>
                                    <th className="p-2 border text-right">Em risco notif.</th>
                                </tr>
                            </thead>
                            <tbody>
                                {recentSyncs.map((s) => (
                                    <tr key={s.id} className="odd:bg-white even:bg-gray-50">
                                        <td className="p-2 border">{s.created_at ? new Date(s.created_at).toLocaleString("pt-PT") : "—"}</td>
                                        <td className="p-2 border">{s.user_name}</td>
                                        <td className="p-2 border">{String(s.month).padStart(2, "0")}/{s.year}</td>
                                        <td className="p-2 border text-right">{s.policies_matched}</td>
                                        <td className="p-2 border text-right">{s.payments_written}</td>
                                        <td className="p-2 border text-right">{s.unmatched_count}</td>
                                        <td className="p-2 border text-right">{s.at_risk_notified}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </GenericResponsibilityLayout>
    );
}
