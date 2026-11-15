import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import React, { useState } from "react";
import PrimaryButton from "@/Components/PrimaryButton";
import { router } from "@inertiajs/react";
import { FiUploadCloud } from "react-icons/fi";
import { handleToast } from "@/Components/toast";

const MAX_BYTES = 16 * 1024 * 1024;

/** "1 recibo" / "2 recibos" — "(s)" reads as sloppy in a manager-facing panel. */
const plural = (n, singular, plural_) => `${n} ${n === 1 ? singular : plural_}`;

export default function RvsSync({ auth, recentSyncs = [] }) {
    const [files, setFiles] = useState([]);
    const [isProcessing, setIsProcessing] = useState(false);
    const [result, setResult] = useState(null);

    // Files are not classified here: RVS exports every report under the same
    // name ("ListaDeRecibos.xls"), so only the content tells them apart — the
    // server identifies them, by columns and by Situacao.
    //
    // File identity = name + size + date. NEVER the name alone: RVS exports all
    // five reports as "ListaDeRecibos.xls", so de-duplicating by name silently
    // dropped four of them, and removing one row removed them all.
    const fileKey = (f) => `${f.name}|${f.size}|${f.lastModified}`;

    const addFiles = (incoming) => {
        const valid = incoming.filter((file) => {
            if (file.size > MAX_BYTES) {
                handleToast({ type: "error", message: `O ficheiro «${file.name}» excede o limite de 16 MB.` });
                return false;
            }
            return true;
        });
        if (valid.length === 0) return;

        setFiles((current) => {
            const seen = new Set(current.map(fileKey));
            const fresh = valid.filter((f) => !seen.has(fileKey(f)));
            const repeated = valid.length - fresh.length;
            if (repeated > 0) {
                handleToast({
                    type: "warning",
                    message: repeated === 1
                        ? "Um ficheiro já tinha sido adicionado e foi ignorado."
                        : `${repeated} ficheiros já tinham sido adicionados e foram ignorados.`,
                });
            }
            return [...current, ...fresh];
        });
    };

    const removeFile = (key) => setFiles((current) => current.filter((f) => fileKey(f) !== key));

    const handleSubmit = async (event) => {
        event.preventDefault();
        if (files.length === 0) {
            handleToast({ type: "error", message: "Carregue pelo menos um ficheiro RVS." });
            return;
        }
        setIsProcessing(true);
        setResult(null);

        const formData = new FormData();
        files.forEach((file) => formData.append("files[]", file));

        try {
            const response = await window.axios.post(route("rvs.sync.store"), formData);
            setResult(response.data);
            setFiles([]);
            // An unidentified or superseded file does not block the sync, but
            // announcing a plain "concluída" would let the user believe all five
            // reports landed when only four did.
            const withCaveats = (response.data.unknown?.length || 0) + (response.data.superseded?.length || 0) > 0;
            handleToast({
                type: withCaveats ? "warning" : "success",
                message: withCaveats ? "Sincronização concluída com ressalvas" : "Sincronização concluída",
                description: response.data.message,
            });
            // The POST goes through axios, outside the Inertia cycle, so the sync
            // history would otherwise keep showing the pre-upload state.
            router.reload({ only: ["recentSyncs"] });
        } catch (error) {
            if (error.response?.status === 419) {
                handleToast({ type: "warning", message: "Sessão expirada — a recarregar..." });
                setTimeout(() => window.location.reload(), 1500);
                return;
            }
            setResult(error.response?.data ?? null);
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
            <form onSubmit={handleSubmit} className="mt-10 py-8 lg:py-12 px-4 sm:px-8 lg:px-20 bg-white rounded-2xl rounded-tr-none relative">
                {isProcessing && (
                    <div className="absolute inset-0 bg-white bg-opacity-90 flex items-center justify-center rounded-2xl z-50">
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
                            Atualiza o quadro da carteira com os relatórios da Real Vida. Cada ficheiro é identificado
                            pelo conteúdo, por isso não interessa o nome nem a ordem — arraste os cinco de uma vez.
                        </p>
                        <ul className="text-sm text-blue-800 list-disc list-inside mt-2 space-y-0.5">
                            <li>Apólices com recibos em cobrança</li>
                            <li>Apólices com atraso de pagamento</li>
                            <li>Apólices em processo de anulação</li>
                            <li>Recibos cobrados</li>
                            <li>Recibos anulados</li>
                        </ul>
                        <p className="text-xs text-blue-600 mt-2">
                            Cada relatório <strong>substitui</strong> o anterior, tal como na Real Vida, onde o quadro
                            mostra sempre a posição atual. Só os relatórios incluídos neste envio são substituídos — os
                            restantes mantêm os dados da sincronização anterior. Esta página{" "}
                            <strong>não gera nem altera comissões</strong>.
                        </p>
                    </div>

                    <div className="flex flex-col space-y-6">
                        <div className="border-b pb-2">
                            <h2 className="text-xl font-bold text-primary">Ficheiros Real Vida Seguros</h2>
                            <p className="text-sm text-neutral-700 mt-1">
                                Arraste os ficheiros para a zona abaixo. Não é preciso indicar mês nem separar por tipo.
                            </p>
                        </div>

                        {/* <label> instead of <div onClick>, and sr-only instead of
                            hidden: display:none drops the input out of the tab order,
                            which made the page impossible to use with a keyboard —
                            there was no way at all to upload a file. */}
                        <label
                            htmlFor="rvs_sync_input"
                            className="block border-2 border-dashed border-neutral-200 rounded-2xl p-8 text-center hover:border-primary hover:bg-blue-50 focus-within:border-primary focus-within:ring-2 focus-within:ring-primary/30 transition cursor-pointer"
                            onDragOver={(e) => { e.preventDefault(); e.currentTarget.classList.add("border-primary", "bg-blue-50"); }}
                            onDragLeave={(e) => e.currentTarget.classList.remove("border-primary", "bg-blue-50")}
                            onDrop={(e) => {
                                e.preventDefault();
                                e.currentTarget.classList.remove("border-primary", "bg-blue-50");
                                addFiles(Array.from(e.dataTransfer.files));
                            }}
                        >
                            <FiUploadCloud size={48} className="text-neutral-600 mx-auto mb-3" />
                            <p className="text-neutral-700 font-medium">Arraste os ficheiros RVS aqui ou clique para selecionar</p>
                            <p className="text-xs text-neutral-600 mt-1">Aceita .xls, .xlsx e .csv (máx. 16 MB por ficheiro)</p>
                            <input
                                type="file"
                                id="rvs_sync_input"
                                accept=".csv,.xls,.xlsx"
                                multiple
                                aria-label="Ficheiros de recibos da Real Vida"
                                className="sr-only"
                                onChange={(e) => { addFiles(Array.from(e.target.files)); e.target.value = ""; }}
                            />
                        </label>

                        {files.length > 0 && (
                            <div className="space-y-2">
                                {files.map((file) => (
                                    <div key={fileKey(file)} className="flex items-center justify-between px-4 py-2 bg-neutral-50 border border-neutral-100 rounded-lg">
                                        <span className="text-neutral-800 text-sm">
                                            {file.name}
                                            <span className="text-neutral-600"> — {(file.size / 1024).toFixed(0)} KB</span>
                                        </span>
                                        <button
                                            type="button"
                                            onClick={() => removeFile(fileKey(file))}
                                            className="text-neutral-600 hover:text-red-500 text-lg"
                                            aria-label={`Remover ${file.name} (${(file.size / 1024).toFixed(0)} KB)`}
                                        >
                                            &times;
                                        </button>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>

                    <div className="flex justify-end">
                        <PrimaryButton type="submit" disabled={isProcessing || files.length === 0}>
                            {isProcessing ? "A sincronizar..." : "Sincronizar RVS"}
                        </PrimaryButton>
                    </div>

                    {result && (
                        <div
                            role="status"
                            aria-live="polite"
                            className={`border rounded-lg p-4 ${result.success ? "bg-green-50 border-green-200" : "bg-red-50 border-red-200"}`}
                        >
                            <p className={`font-medium ${result.success ? "text-green-800" : "text-red-800"}`}>{result.message}</p>
                            {result.imported?.length > 0 && (
                                <ul className="text-sm text-neutral-800 mt-2 list-disc list-inside">
                                    {result.imported.map((r) => (
                                        <li key={r.label}>
                                            {r.label}: {plural(r.receipts, "recibo", "recibos")} em{" "}
                                            {plural(r.policies, "apólice", "apólices")}
                                            {/* LF-1140 — not stored, so those receipts show
                                                «sem referência MB»; named so they can be checked. */}
                                            {r.mb_invalid?.length > 0 && (
                                                <span className="block ml-5 text-amber-700">
                                                    Referência Multibanco com formato inválido (não guardada) em{" "}
                                                    {plural(r.mb_invalid.length, "recibo", "recibos")}: {r.mb_invalid.join(", ")}
                                                </span>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {result.superseded?.length > 0 && (
                                <p className="text-sm text-amber-700 mt-2">
                                    Foi carregado mais do que um ficheiro do mesmo relatório
                                    ({result.superseded.join(", ")}). Só o último de cada foi considerado.
                                </p>
                            )}
                            {result.unknown?.length > 0 && (
                                <p className="text-sm text-amber-700 mt-1">
                                    Ignorado por não corresponder a nenhum relatório: {result.unknown.join(", ")}
                                </p>
                            )}
                            {result.unmatched?.length > 0 && (
                                <p className="text-sm text-neutral-700 mt-1">
                                    Não foi possível associar {plural(result.unmatched.length, "apólice", "apólices")}{" "}
                                    a registos do sistema. Aparecem no quadro em «Sem consultor atribuído».
                                </p>
                            )}
                        </div>
                    )}
                </div>
            </form>

            <div className="mt-10 bg-white rounded-2xl p-8">
                <h2 className="text-xl font-bold text-primary mb-4">Sincronizações recentes</h2>
                {recentSyncs.length === 0 ? (
                    <p className="text-neutral-600 text-sm">Ainda não há sincronizações registadas.</p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm border-collapse">
                            <thead>
                                <tr className="bg-neutral-50 text-neutral-800 text-left">
                                    <th scope="col" className="p-2 border">Data</th>
                                    <th scope="col" className="p-2 border">Origem</th>
                                    <th scope="col" className="p-2 border">Por</th>
                                    <th scope="col" className="p-2 border">Relatórios</th>
                                    <th scope="col" className="p-2 border text-right">Apólices</th>
                                    <th scope="col" className="p-2 border text-right">Recibos</th>
                                    <th scope="col" className="p-2 border text-right">Sem consultor</th>
                                </tr>
                            </thead>
                            <tbody>
                                {recentSyncs.map((s) => (
                                    <tr key={s.id} className="odd:bg-white even:bg-neutral-50">
                                        <td className="p-2 border">{s.created_at ? new Date(s.created_at).toLocaleString("pt-PT") : "—"}</td>
                                        <td className="p-2 border">{s.origin || "—"}</td>
                                        <td className="p-2 border">{s.user_name}</td>
                                        <td className="p-2 border">{Array.isArray(s.files) ? s.files.join(", ") : "—"}</td>
                                        <td className="p-2 border text-right">{s.policies_matched}</td>
                                        <td className="p-2 border text-right">{s.payments_written}</td>
                                        <td className="p-2 border text-right">{s.unmatched_count}</td>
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
