// ClientSubmittedDocsCard.jsx
//
// Painel "Documentos Submetidos pelo Cliente" — tabela única, agrupada por
// categoria, com:
//   • seleção múltipla (por documento) + ações em massa (Aprovar / Rejeitar /
//     Download / Enviar para bancos);
//   • estado POR documento e POR categoria (Por validar / Aprovado / Rejeitado /
//     Não submetido);
//   • cabeçalho com contador "X/Y Categorias Validadas", última submissão e
//     histórico;
//   • lembrete de submissão para categorias ainda não entregues.
//
// + OtherDocumentsCard: "Outros Documentos" — upload livre com escolha de
//   categoria e titular + zona drag-drop.
import React, { useMemo, useState, useRef } from 'react';
import { router } from '@inertiajs/react';
import { FaChevronDown, FaEye, FaExclamationTriangle, FaEnvelope, FaSpinner, FaPlus } from 'react-icons/fa';
import { Trash2 } from 'lucide-react';
import axios from 'axios';
import { handleToast } from '@/Components/toast';

// Cores da marca: accent (#EAB849, dourado), primary (#333, escuro).
const STATUS = {
    pending:       { label: 'Por validar',   dot: 'bg-cyan-400',  badge: 'bg-blue-100 text-blue-600' },
    approved:      { label: 'Aprovado',      dot: 'bg-green-500', badge: 'bg-green-100 text-green-700' },
    rejected:      { label: 'Rejeitado',     dot: 'bg-red-500',   badge: 'bg-red-100 text-red-500' },
    nao_submetido: { label: 'Não submetido', dot: 'bg-amber-400', badge: 'bg-red-500 text-white' },
};

function StatusBadge({ status }) {
    const s = STATUS[status] || STATUS.pending;
    return (
        <span className={`inline-flex items-center rounded-full px-3 py-1 text-xs font-semibold ${s.badge}`}>
            {s.label}
        </span>
    );
}

export default function ClientSubmittedDocsCard({
    groups: groupsProp = null,
    categories = [],
    proposalId,
    canManage = false,
    canDelete = false,
    lastSubmission = null,
    submissionHistory = [],
    onSendToBanks = null,
}) {
    // Aceita `groups` [{label, categories}] (dividido por titular) ou, em
    // retrocompatibilidade, `categories` (lista única → um grupo sem rótulo).
    const groups = useMemo(() => {
        const src = (groupsProp && groupsProp.length) ? groupsProp : [{ label: null, categories }];
        return src.map((g) => ({
            label: g.label,
            categories: (g.categories || []).map((c) => ({ ...c, activeFiles: (c.files || []).filter((f) => !f.purged) })),
        }));
    }, [groupsProp, categories]);

    const allCats = useMemo(() => groups.flatMap((g) => g.categories), [groups]);
    const totalCats = allCats.length;
    const validatedCats = allCats.filter((c) => c.category_status === 'approved').length;
    const allFiles = useMemo(() => allCats.flatMap((c) => c.activeFiles), [allCats]);
    const totalFiles = allFiles.length;

    const [selected, setSelected] = useState(() => new Set());
    const [collapsed, setCollapsed] = useState(() => new Set());
    const [busy, setBusy] = useState(false);
    const [showHistory, setShowHistory] = useState(false);
    const [reminding, setReminding] = useState(false);

    const toggleFile = (id) => setSelected((prev) => {
        const next = new Set(prev);
        next.has(id) ? next.delete(id) : next.add(id);
        return next;
    });

    const toggleCategory = (cat) => {
        const ids = cat.activeFiles.map((f) => f.id);
        const allSel = ids.length > 0 && ids.every((id) => selected.has(id));
        setSelected((prev) => {
            const next = new Set(prev);
            ids.forEach((id) => (allSel ? next.delete(id) : next.add(id)));
            return next;
        });
    };

    const allSelected = totalFiles > 0 && allFiles.every((f) => selected.has(f.id));
    const toggleAll = () => setSelected(allSelected ? new Set() : new Set(allFiles.map((f) => f.id)));

    const toggleGroupSel = (ids, allSel) => setSelected((prev) => {
        const next = new Set(prev);
        ids.forEach((id) => (allSel ? next.delete(id) : next.add(id)));
        return next;
    });

    const toggleCollapse = (title) => setCollapsed((prev) => {
        const next = new Set(prev);
        next.has(title) ? next.delete(title) : next.add(title);
        return next;
    });

    const selectedIds = [...selected];
    const clearSelection = () => setSelected(new Set());

    const bulkApprove = () => {
        if (!selectedIds.length) return;
        setBusy(true);
        router.post(route('process.docs.approve-selected', { proposalId }), { document_ids: selectedIds }, {
            preserveScroll: true,
            onSuccess: () => { clearSelection(); handleToast({ message: 'Documentos aprovados', type: 'success' }); },
            onError: () => handleToast({ message: 'Erro ao aprovar', type: 'error' }),
            onFinish: () => setBusy(false),
        });
    };

    const bulkReject = () => {
        if (!selectedIds.length) return;
        const note = window.prompt('Motivo da rejeição (opcional) — será visível ao cliente:', '') ?? '';
        setBusy(true);
        router.post(route('process.docs.reject-selected', { proposalId }), { document_ids: selectedIds, note }, {
            preserveScroll: true,
            onSuccess: () => { clearSelection(); handleToast({ message: 'Documentos rejeitados', type: 'success' }); },
            onError: () => handleToast({ message: 'Erro ao rejeitar', type: 'error' }),
            onFinish: () => setBusy(false),
        });
    };

    const bulkDownload = () => {
        if (!selectedIds.length) return;
        window.location.href = route('process.docs.download-selected', { proposalId }) + '?ids=' + selectedIds.join(',');
    };

    const bulkSendToBanks = () => {
        if (!selectedIds.length) return;
        if (onSendToBanks) { onSendToBanks(selectedIds); return; }
        handleToast({ message: 'Selecione os bancos na secção respetiva', type: 'info' });
    };

    const deleteFile = (id) => {
        if (!window.confirm('Eliminar este documento?')) return;
        router.delete(route('process.delete-document', { documentId: id }), {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'Documento eliminado', type: 'success' }),
        });
    };

    const sendReminder = () => {
        setReminding(true);
        router.post(route('process.docs-request.resend', { proposalId }), {}, {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'Lembrete de submissão enviado ao cliente', type: 'success' }),
            onError: () => handleToast({ message: 'Erro ao enviar lembrete', type: 'error' }),
            onFinish: () => setReminding(false),
        });
    };

    const btnGold = 'rounded-full bg-accent px-4 py-2 text-xs font-bold text-white hover:bg-accent-hover disabled:opacity-60 transition-colors';

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
            {/* Cabeçalho */}
            <div className="flex flex-wrap items-start justify-between gap-3 mb-4">
                <div>
                    <h3 className="text-primary font-extrabold text-lg sm:text-xl">Documentos Submetidos pelo Cliente</h3>
                    <p className="text-accent font-bold text-sm mt-1">{validatedCats}/{totalCats} Categorias Validadas</p>
                </div>
                <div className="text-right">
                    {lastSubmission && (
                        <p className="text-sm text-gray-500">Última submissão em <span className="font-bold text-gray-800">{lastSubmission}</span></p>
                    )}
                    <button type="button" onClick={() => setShowHistory((v) => !v)} className={`mt-2 ${btnGold}`}>
                        Histórico de Submissões
                    </button>
                </div>
            </div>

            {showHistory && (
                <div className="mb-4 rounded-xl border border-gray-100 bg-gray-50 p-3">
                    {submissionHistory.length > 0 ? (
                        <ul className="space-y-1.5">
                            {submissionHistory.map((h, i) => (
                                <li key={i} className="flex items-center gap-2 text-xs text-gray-600">
                                    <span className="w-1.5 h-1.5 rounded-full bg-accent" />
                                    <span className="font-semibold">{h.date}</span>
                                    {h.label ? <span className="text-gray-400">— {h.label}</span> : null}
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <p className="text-xs text-gray-400 italic">
                            {lastSubmission ? `Submissão registada em ${lastSubmission}.` : 'Sem histórico de submissões registado.'}
                        </p>
                    )}
                </div>
            )}

            {/* Barra de ações em massa (sempre visível para quem valida) */}
            {canManage && (
                <div className="rounded-t-xl bg-neutral-700 px-4 py-3 flex flex-wrap items-center gap-2">
                    <span className="text-white font-semibold text-sm mr-2">{selectedIds.length}/{totalFiles} Selecionados</span>
                    <div className="flex flex-wrap gap-2 sm:ml-auto">
                        <button type="button" onClick={bulkApprove} disabled={busy || !selectedIds.length} className={btnGold}>
                            {busy ? <FaSpinner className="animate-spin inline" /> : 'Aprovar Seleção'}
                        </button>
                        <button type="button" onClick={bulkReject} disabled={busy || !selectedIds.length} className={btnGold}>Rejeitar Seleção</button>
                        <button type="button" onClick={bulkDownload} disabled={!selectedIds.length} className={btnGold}>Download Seleção</button>
                        <button type="button" onClick={bulkSendToBanks} disabled={!selectedIds.length} className={btnGold}>Enviar seleção para bancos</button>
                    </div>
                </div>
            )}

            {/* Cabeçalho de colunas */}
            <div className={`flex items-center gap-3 px-4 py-3 border-b border-gray-200 ${canManage ? '' : 'rounded-t-xl bg-white'}`}>
                {canManage && (
                    <input type="checkbox" checked={allSelected} onChange={toggleAll} className="w-4 h-4 rounded accent-[#EAB849] cursor-pointer" />
                )}
                <span className="font-bold text-primary text-sm flex-1 min-w-0">Selecionar todos</span>
                <span className="w-24 shrink-0 text-sm font-bold text-primary">Estado</span>
                <span className="w-[168px] shrink-0 text-sm font-bold text-primary">Ações</span>
            </div>

            {/* Grupos (por titular) → categorias → documentos */}
            <div className="space-y-3 pt-2">
                {groups.map((group, gi) => {
                    const groupKey = `group::${group.label ?? '_'}::${gi}`;
                    const groupCollapsed = collapsed.has(groupKey);
                    const groupIds = group.categories.flatMap((c) => c.activeFiles.map((f) => f.id));
                    const groupAllSel = groupIds.length > 0 && groupIds.every((id) => selected.has(id));

                    return (
                        <div key={groupKey} className="space-y-2">
                            {/* Barra do titular (dourada) — só quando há rótulo (2 titulares) */}
                            {group.label && (
                                <div className="flex items-center gap-3 bg-accent px-3 sm:px-4 py-2.5 text-white rounded-lg">
                                    {canManage && groupIds.length > 0 && (
                                        <input
                                            type="checkbox"
                                            checked={groupAllSel}
                                            onChange={() => toggleGroupSel(groupIds, groupAllSel)}
                                            className="w-4 h-4 rounded accent-white cursor-pointer"
                                        />
                                    )}
                                    <button type="button" onClick={() => toggleCollapse(groupKey)} className="flex flex-1 items-center gap-2 text-left min-w-0">
                                        <span className="font-bold text-sm truncate">{group.label}</span>
                                    </button>
                                    <FaChevronDown className={`text-xs transition-transform ${groupCollapsed ? '-rotate-90' : ''}`} />
                                </div>
                            )}

                            {!groupCollapsed && group.categories.map((cat) => {
                    const s = STATUS[cat.category_status] || STATUS.nao_submetido;
                    const catKey = `${group.label ?? '_'}::${cat.title}`;
                    const isCollapsed = collapsed.has(catKey);
                    const notSubmitted = cat.category_status === 'nao_submetido';

                    return (
                        <div key={catKey} className="rounded-xl overflow-hidden border border-gray-100">
                            {/* Barra da categoria */}
                            <div className="flex items-center gap-3 bg-neutral-700 px-3 sm:px-4 py-3 text-white">
                                {notSubmitted ? (
                                    <FaExclamationTriangle className="text-amber-400 text-sm shrink-0" />
                                ) : (
                                    <span className={`w-2.5 h-2.5 rounded-full shrink-0 ${s.dot}`} />
                                )}
                                <button
                                    type="button"
                                    onClick={() => !notSubmitted && toggleCollapse(catKey)}
                                    className="flex flex-1 items-center gap-2 text-left min-w-0"
                                >
                                    <span className="font-semibold text-sm truncate">
                                        {cat.title}{!notSubmitted && cat.activeFiles.length > 0 ? ` (${cat.activeFiles.length})` : ''}
                                    </span>
                                </button>

                                {notSubmitted ? (
                                    <div className="flex items-center gap-2 shrink-0">
                                        <StatusBadge status="nao_submetido" />
                                        {canManage && (
                                            <button
                                                type="button"
                                                onClick={sendReminder}
                                                disabled={reminding}
                                                className="inline-flex items-center gap-1.5 rounded-full bg-accent px-3 py-1.5 text-xs font-bold text-white hover:bg-accent-hover disabled:opacity-60"
                                            >
                                                {reminding ? <FaSpinner className="animate-spin" /> : <FaEnvelope />} Lembrete de submissão
                                            </button>
                                        )}
                                    </div>
                                ) : (
                                    <button type="button" onClick={() => toggleCollapse(catKey)} className="shrink-0 p-1">
                                        <FaChevronDown className={`text-xs text-gray-300 transition-transform ${isCollapsed ? '-rotate-90' : ''}`} />
                                    </button>
                                )}
                            </div>

                            {/* Documentos */}
                            {!isCollapsed && !notSubmitted && (
                                <div className="divide-y divide-gray-100 bg-white">
                                    {cat.activeFiles.map((f) => (
                                        <div key={f.id} className="flex items-center gap-3 px-3 sm:px-4 py-3 hover:bg-gray-50">
                                            {canManage && (
                                                <input
                                                    type="checkbox"
                                                    checked={selected.has(f.id)}
                                                    onChange={() => toggleFile(f.id)}
                                                    className="w-4 h-4 rounded accent-[#EAB849] cursor-pointer"
                                                />
                                            )}
                                            <span className="flex-1 min-w-0 truncate text-sm text-gray-700 pl-1" title={f.name}>{f.name}</span>
                                            <div className="w-24 shrink-0">
                                                <StatusBadge status={f.review_status || 'pending'} />
                                            </div>
                                            <div className="shrink-0 flex items-center gap-2 justify-end">
                                                <a
                                                    href={route('documents.view', f.id)}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="inline-flex items-center gap-1.5 rounded-full border border-gray-200 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50 shrink-0"
                                                >
                                                    <FaEye className="text-accent" /> Visualizar
                                                </a>
                                                {canDelete && (
                                                    <button
                                                        type="button"
                                                        onClick={() => deleteFile(f.id)}
                                                        className="inline-flex items-center gap-1.5 rounded-full bg-primary px-3 py-1.5 text-xs font-semibold text-white hover:bg-primary-hover shrink-0"
                                                    >
                                                        <Trash2 size={13} className="text-accent" /> Eliminar
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    );
                            })}
                        </div>
                    );
                })}
                {totalCats === 0 && (
                    <p className="text-sm text-gray-400 italic py-6 text-center">Sem documentos pedidos para este processo.</p>
                )}
            </div>
        </div>
    );
}

// ---------------------------------------------------------------------------
// "Outros Documentos" — upload livre de anexos exteriores ao formulário, com
// escolha de categoria e titular + zona de drag-drop.
// ---------------------------------------------------------------------------
export function OtherDocumentsCard({ proposalId, categoryOptions = [], holderOptions = [], existingDocuments = [], canUpload = true, canDelete = true }) {
    const [open, setOpen] = useState(true);
    const [categoryId, setCategoryId] = useState(null);
    const [holderId, setHolderId] = useState(holderOptions[0]?.id ?? null);
    const [uploading, setUploading] = useState(false);
    const [dragOver, setDragOver] = useState(false);
    const inputRef = useRef(null);

    const deleteExisting = (id) => {
        if (!window.confirm('Eliminar este documento?')) return;
        router.delete(route('process.delete-document', { documentId: id }), {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'Documento eliminado', type: 'success' }),
        });
    };

    const doUpload = async (fileList) => {
        const files = [...(fileList || [])];
        if (!files.length || !canUpload) return;
        setUploading(true);
        try {
            for (const file of files) {
                const fd = new FormData();
                fd.append('file', file);
                if (holderId) fd.append('holder_id', holderId);
                if (categoryId) fd.append('funding_required_document_id', categoryId);
                else fd.append('document_type', 'other');
                // eslint-disable-next-line no-await-in-loop
                await axios.post(route('process.upload-document', { proposalId }), fd);
            }
            handleToast({ message: files.length > 1 ? 'Documentos carregados' : 'Documento carregado', type: 'success' });
            router.reload({ preserveScroll: true });
        } catch (e) {
            handleToast({ message: 'Erro ao carregar o documento', type: 'error', description: e?.response?.data?.message });
        } finally {
            setUploading(false);
        }
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
            <div className="flex items-center justify-between">
                <h3 className="text-primary font-extrabold text-lg sm:text-xl">Outros Documentos</h3>
                <button type="button" onClick={() => setOpen((v) => !v)} className="p-1">
                    <FaChevronDown className={`text-accent transition-transform ${open ? '' : '-rotate-90'}`} />
                </button>
            </div>

            {open && (
                <>
                    <p className="text-sm text-gray-500 mt-1 mb-4">Recebeste um documento exterior ao formulário? Adiciona-o aqui:</p>

                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        {/* Categoria */}
                        <div>
                            <div className="rounded-xl border-2 border-accent/40 px-4 py-3 text-sm font-semibold text-gray-700 flex items-center justify-between">
                                <span>Escolhe a categoria onde queres incluir o documento</span>
                                <FaChevronDown className="text-accent shrink-0" />
                            </div>
                            <div className="mt-2 rounded-xl border border-gray-200 max-h-32 overflow-y-auto divide-y divide-gray-50">
                                {categoryOptions.length === 0 && (
                                    <p className="px-3 py-2 text-xs text-gray-400 italic">Sem categorias disponíveis.</p>
                                )}
                                {categoryOptions.map((c) => (
                                    <label key={c.id} className="flex items-center gap-2 px-3 py-2 text-sm text-gray-600 cursor-pointer hover:bg-gray-50">
                                        <input
                                            type="checkbox"
                                            checked={categoryId === c.id}
                                            onChange={() => setCategoryId(categoryId === c.id ? null : c.id)}
                                            className="w-4 h-4 rounded accent-[#EAB849]"
                                        />
                                        {c.title}
                                    </label>
                                ))}
                            </div>
                        </div>

                        {/* Titular */}
                        <div>
                            <div className="rounded-xl border-2 border-accent/40 px-4 py-3 text-sm font-semibold text-gray-700 flex items-center justify-between">
                                <span>Escolhe o titular do documento</span>
                                <FaChevronDown className="text-accent shrink-0" />
                            </div>
                            <div className="mt-2 rounded-xl border border-gray-200 divide-y divide-gray-50">
                                {holderOptions.length === 0 && (
                                    <p className="px-3 py-2 text-xs text-gray-400 italic">Sem titulares.</p>
                                )}
                                {holderOptions.map((h) => (
                                    <label key={h.id} className="flex items-center gap-2 px-3 py-2 text-sm text-gray-600 cursor-pointer hover:bg-gray-50">
                                        <input
                                            type="checkbox"
                                            checked={holderId === h.id}
                                            onChange={() => setHolderId(holderId === h.id ? null : h.id)}
                                            className="w-4 h-4 rounded accent-[#EAB849]"
                                        />
                                        {h.label}
                                    </label>
                                ))}
                            </div>
                        </div>
                    </div>

                    {/* Zona de drag-drop — desativada quando não é possível carregar
                        (ex.: documentos já aprovados). */}
                    {canUpload ? (
                        <div
                            onDragOver={(e) => { e.preventDefault(); setDragOver(true); }}
                            onDragLeave={() => setDragOver(false)}
                            onDrop={(e) => { e.preventDefault(); setDragOver(false); doUpload(e.dataTransfer.files); }}
                            onClick={() => !uploading && inputRef.current?.click()}
                            className={`mt-4 rounded-2xl border-2 border-dashed px-4 py-10 text-center cursor-pointer transition-colors ${dragOver ? 'border-accent bg-accent/5' : 'border-gray-300 hover:border-accent/60'}`}
                        >
                            <input
                                ref={inputRef}
                                type="file"
                                multiple
                                accept=".pdf,.jpg,.jpeg,.png"
                                className="hidden"
                                onChange={(e) => { doUpload(e.target.files); e.target.value = ''; }}
                            />
                            {uploading ? (
                                <FaSpinner className="animate-spin mx-auto text-2xl text-accent" />
                            ) : (
                                <FaPlus className="mx-auto text-2xl text-gray-700" />
                            )}
                            <p className="mt-2 text-sm font-bold text-gray-700">Arrasta para aqui o teu documento</p>
                            <p className="text-xs text-gray-400">Ou clica para fazer upload</p>
                        </div>
                    ) : (
                        <div className="mt-4 rounded-2xl border-2 border-dashed border-gray-200 bg-gray-50 px-4 py-10 text-center cursor-not-allowed">
                            <FaPlus className="mx-auto text-2xl text-gray-300" />
                            <p className="mt-2 text-sm font-bold text-gray-400">Não é possível carregar documentos</p>
                            <p className="text-xs text-gray-400">Os documentos deste processo já foram aprovados.</p>
                        </div>
                    )}

                    {/* Documentos já carregados como "outros" (anexos livres). */}
                    {existingDocuments.length > 0 && (
                        <div className="mt-5">
                            <p className="text-xs font-bold text-gray-400 uppercase tracking-wide mb-2">Documentos carregados</p>
                            <div className="rounded-xl border border-gray-100 divide-y divide-gray-100">
                                {existingDocuments.map((d) => (
                                    <div key={d.id} className="flex items-center gap-3 px-3 sm:px-4 py-2.5 hover:bg-gray-50">
                                        <span className="flex-1 min-w-0 truncate text-sm text-gray-700" title={d.name}>{d.name}</span>
                                        {d.holderLabel && <span className="text-xs text-gray-400 shrink-0">{d.holderLabel}</span>}
                                        <a
                                            href={route('documents.view', d.id)}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="inline-flex items-center gap-1.5 rounded-full border border-gray-200 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50 shrink-0"
                                        >
                                            <FaEye className="text-accent" /> Visualizar
                                        </a>
                                        {canDelete && (
                                            <button
                                                type="button"
                                                onClick={() => deleteExisting(d.id)}
                                                className="inline-flex items-center gap-1.5 rounded-full bg-primary px-3 py-1.5 text-xs font-semibold text-white hover:bg-primary-hover shrink-0"
                                            >
                                                <Trash2 size={13} className="text-accent" /> Eliminar
                                            </button>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                </>
            )}
        </div>
    );
}
