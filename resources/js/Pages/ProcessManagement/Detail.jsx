import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router } from "@inertiajs/react";
import { PersonIcon } from "@/Components/Icons";
import { useCallback, useState, useEffect, useRef } from "react";
import { createPortal } from "react-dom";
import { FaCheck, FaBars, FaFile, FaPlus, FaSpinner, FaArrowLeft, FaTimes, FaEye, FaGlobe, FaChevronDown, FaEnvelope } from "react-icons/fa";
import { Trash2 } from "lucide-react";
import ProcessManagementSideMenu from "@/Components/ProcessManagement/ProcessManagementSideMenu";
import { useSimulationMapPdfGenerator } from "@/Components/ProcessManagement/SimulationMapPdfGenerator";
import { handleToast } from "@/Components/toast";
import DeleteConfirmationDialog from "@/Components/DeleteConfirmationDialog";
import { maybeCompressImage } from "@/lib/compressImage";
import { processZipFile, processFolderFiles } from "@/lib/zipProcessor";
import ZipProcessingModal from "@/Components/ProcessManagement/ZipProcessingModal";
import CancelReasonModal from "@/Components/ProcessManagement/CancelReasonModal";
import CCDocumentDisplay from "@/Components/Proposals/CCDocumentDisplay";
import AssignmentCard from "@/Components/AssignmentCard";
import axios from "axios";

// RGPD per-holder status pill shown next to each holder card.
// Data-driven: the consent prop is null when no record exists yet (legacy case
// for a 2nd holder of an old proposal — we never backfill those).
function RgpdHolderStatusPill({ consent, onResend, resending, onShowProof }) {
    if (!consent || consent.status === 'missing') {
        return (
            <div className="flex items-center gap-2 px-3 py-2 rounded-lg bg-gray-100 text-gray-600 text-xs sm:text-sm">
                <span>⚠️</span>
                <span>Sem pedido de RGPD — processo antigo, anterior ao fluxo online (a tratar manualmente com o cliente).</span>
            </div>
        );
    }

    if (consent.status === 'signed') {
        // Clickable when proof is available so the gestor can see exactly which
        // data the client consented to (RGPD Art. 7.1 — burden of proof on us).
        const canOpenProof = !!(consent.proof && onShowProof);
        return (
            <button
                type="button"
                onClick={canOpenProof ? onShowProof : undefined}
                disabled={!canOpenProof}
                title={canOpenProof ? 'Ver dados consentidos' : undefined}
                className={`flex w-full items-center justify-between gap-2 px-3 py-2 rounded-lg bg-green-50 text-green-700 text-xs sm:text-sm text-left ${
                    canOpenProof ? 'hover:bg-green-100 cursor-pointer' : 'cursor-default'
                }`}
            >
                <span className="flex items-center gap-2">
                    <span>✅</span>
                    <span>RGPD aceite em <strong>{consent.signed_at_formatted}</strong></span>
                </span>
                {canOpenProof && (
                    <span className="text-green-700/70 font-semibold whitespace-nowrap">
                        Ver prova →
                    </span>
                )}
            </button>
        );
    }

    if (consent.status === 'rejected') {
        return (
            <div className="flex items-center gap-2 px-3 py-2 rounded-lg bg-red-50 text-red-700 text-xs sm:text-sm">
                <span>🔴</span>
                <span>
                    RGPD {consent.rejected_explicit ? 'recusado' : 'expirado'} em
                    {' '}<strong>{consent.rejected_at_formatted}</strong>
                </span>
            </div>
        );
    }

    const isEmailInvalid = consent.status === 'email_invalid';
    const isSuperseded = consent.status === 'superseded';

    return (
        <div className={`flex flex-col sm:flex-row sm:items-center justify-between gap-2 px-3 py-2 rounded-lg text-xs sm:text-sm ${
            isEmailInvalid || isSuperseded ? 'bg-amber-50 text-amber-800' : 'bg-yellow-50 text-yellow-800'
        }`}>
            <div className="flex items-center gap-2">
                <span>{isEmailInvalid || isSuperseded ? '⚠️' : '🟡'}</span>
                {isEmailInvalid ? (
                    <span>Email inválido — corrige os dados acima e reenvia.</span>
                ) : isSuperseded ? (
                    <span>Email alterado — pedido anterior obsoleto.</span>
                ) : (
                    <span>Aguarda assinatura desde <strong>{consent.sent_at_formatted}</strong></span>
                )}
            </div>
            {onResend && (
                <button
                    type="button"
                    onClick={onResend}
                    disabled={resending}
                    className="px-3 py-1 rounded-md bg-primary text-white text-xs font-semibold hover:opacity-90 disabled:opacity-50 whitespace-nowrap"
                >
                    {resending ? 'A enviar…' : (isSuperseded || isEmailInvalid ? 'Enviar novo pedido' : 'Reenviar pedido')}
                </button>
            )}
        </div>
    );
}

// Proof-of-consent modal. Opens when the gestor clicks the green "RGPD aceite"
// pill. Surfaces exactly the data the client confirmed when signing, plus the
// technical evidence (timestamp + IP) so it can serve as record-keeping per
// RGPD Art. 7.1 (burden of proof). "Imprimir" uses the browser's native print
// dialog so the gestor can save a PDF locally without server-side generation.
function RgpdConsentProofModal({ consent, onClose }) {
    if (!consent?.proof) return null;
    const { proof, holder_name, is_first_holder } = consent;
    const holderLabel = is_first_holder ? '1º titular' : '2º titular';

    const handlePrint = () => {
        window.print();
    };

    // Rendered through a portal to <body> (sibling of Inertia's #app) so the
    // print stylesheet can collapse the whole app to a single proof page.
    return createPortal(
        <div
            className="rgpd-print-overlay fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4"
            onClick={onClose}
        >
            {/* Print-only CSS: hide the entire app (the multi-page process
                detail behind this modal) and neutralise the fixed overlay so
                the output is a single clean proof page — not 5 repeats of it. */}
            <style>{`
                @media print {
                    #app { display: none !important; }
                    .rgpd-print-overlay {
                        position: static !important;
                        background: none !important;
                        padding: 0 !important;
                        display: block !important;
                    }
                    #rgpd-proof-printable {
                        box-shadow: none !important;
                        border-radius: 0 !important;
                        max-width: none !important;
                        width: 100% !important;
                    }
                }
            `}</style>
            <div
                className="bg-white rounded-xl max-w-lg w-full shadow-xl"
                onClick={(e) => e.stopPropagation()}
                id="rgpd-proof-printable"
            >
                <div className="p-6 sm:p-8">
                    <div className="flex items-start justify-between gap-4 mb-4">
                        <div>
                            <h3 className="text-lg font-bold text-gray-900">
                                Prova de consentimento RGPD
                            </h3>
                            <p className="text-sm text-gray-600 mt-1">
                                {holderLabel}{holder_name ? ` — ${holder_name}` : ''}
                            </p>
                        </div>
                        <button
                            type="button"
                            onClick={onClose}
                            className="text-gray-400 hover:text-gray-600 print:hidden"
                            aria-label="Fechar"
                        >
                            <FaTimes className="w-4 h-4" />
                        </button>
                    </div>

                    <div className="rounded-lg bg-gray-50 p-4 mb-4">
                        <p className="text-xs font-bold text-gray-700 mb-3 uppercase tracking-wide">
                            Dados que o cliente autorizou a tratar
                        </p>
                        <dl className="space-y-2 text-sm text-gray-900">
                            {proof.client_name && (
                                <div className="flex justify-between gap-3">
                                    <dt className="font-semibold text-gray-700">Nome</dt>
                                    <dd className="text-right break-all">{proof.client_name}</dd>
                                </div>
                            )}
                            {proof.client_email && (
                                <div className="flex justify-between gap-3">
                                    <dt className="font-semibold text-gray-700">Email</dt>
                                    <dd className="text-right break-all">{proof.client_email}</dd>
                                </div>
                            )}
                            {proof.client_nif && (
                                <div className="flex justify-between gap-3">
                                    <dt className="font-semibold text-gray-700">NIF</dt>
                                    <dd className="text-right">{proof.client_nif}</dd>
                                </div>
                            )}
                            {proof.client_phone && (
                                <div className="flex justify-between gap-3">
                                    <dt className="font-semibold text-gray-700">Contacto telefónico</dt>
                                    <dd className="text-right">{proof.client_phone}</dd>
                                </div>
                            )}
                        </dl>
                    </div>

                    {/* Documentos abrangidos por este consentimento. Antes da
                        submissão mostra o âmbito (docs exigidos do tipo) marcado
                        "a submeter"; depois mostra os ficheiros reais entregues. */}
                    {Array.isArray(proof.documents) && proof.documents.length > 0 && (
                        <div className="rounded-lg bg-gray-50 p-4 mb-4">
                            <p className="text-xs font-bold text-gray-700 mb-3 uppercase tracking-wide">
                                Documentos abrangidos por este consentimento
                            </p>
                            {!proof.docs_submitted ? (
                                <>
                                    <p className="text-xs text-gray-500 mb-2">
                                        ⏳ A submeter (ainda não entregues):
                                    </p>
                                    <ul className="space-y-1 text-sm text-gray-900">
                                        {proof.documents.map((doc, i) => (
                                            <li key={i} className="flex items-start gap-2">
                                                <span className="text-gray-400">•</span>
                                                <span>{doc.title}</span>
                                            </li>
                                        ))}
                                    </ul>
                                </>
                            ) : (
                                <>
                                    <ul className="space-y-2 text-sm text-gray-900">
                                        {proof.documents.map((doc, i) => (
                                            <li key={i} className="flex items-start gap-2">
                                                <span>{doc.satisfied ? '✅' : '⚠️'}</span>
                                                <span>
                                                    <strong>{doc.title}</strong>
                                                    {doc.files && doc.files.length > 0 ? (
                                                        <span className="text-gray-600"> — {doc.files.join(', ')}</span>
                                                    ) : doc.satisfied ? (
                                                        <span className="text-gray-500"> — entregue</span>
                                                    ) : (
                                                        <span className="text-gray-500"> — em falta</span>
                                                    )}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                    {proof.docs_submitted_at_formatted && (
                                        <p className="text-xs text-gray-500 mt-3">
                                            Documentos submetidos em <strong>{proof.docs_submitted_at_formatted}</strong>
                                        </p>
                                    )}
                                </>
                            )}
                        </div>
                    )}

                    <p className="text-sm text-gray-700 mb-4">
                        Aceite em <strong>{proof.signed_at_formatted}</strong>
                    </p>

                    <p className="text-xs text-gray-500 leading-relaxed">
                        Este registo serve como prova do consentimento dado pelo cliente
                        ao abrigo do RGPD (Art. 7.1). Os dados pessoais foram confirmados
                        pelo cliente no momento da assinatura; os documentos indicados são
                        os abrangidos por este consentimento.
                    </p>

                    <div className="flex justify-end gap-2 mt-6 print:hidden">
                        <button
                            type="button"
                            onClick={onClose}
                            className="px-4 py-2 rounded-md border border-gray-300 text-gray-700 text-sm font-semibold hover:bg-gray-50"
                        >
                            Fechar
                        </button>
                        <button
                            type="button"
                            onClick={handlePrint}
                            className="px-4 py-2 rounded-md bg-primary text-white text-sm font-semibold hover:opacity-90"
                        >
                            Imprimir / Guardar PDF
                        </button>
                    </div>
                </div>
            </div>
        </div>,
        document.body
    );
}

// Contact Card Component
function ContactCard({ title, name, phone, email, emissionDate }) {
    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below w-full lg:w-auto lg:min-w-[200px] xl:min-w-[240px]">
            <h3 className="text-primary font-extrabold text-sm sm:text-base mb-4">{title}</h3>
            <div className="flex items-start gap-3">
                <div className="bg-accent rounded-full w-10 h-10 sm:w-12 sm:h-12 flex items-center justify-center flex-shrink-0">
                    <PersonIcon className="w-6 h-6 text-black" />
                </div>
                <div className="flex flex-col gap-1">
                    <p className="text-black font-medium text-sm sm:text-base">{name}</p>
                    <p className="text-gray-600 text-xs sm:text-sm">{phone}</p>
                    <p className="text-gray-600 text-xs sm:text-sm">{email}</p>
                    {emissionDate && (
                        <p className="text-gray-500 text-xs mt-1">
                            Emitido em: {emissionDate}
                        </p>
                    )}
                </div>
            </div>
        </div>
    );
}

// Website Submission Card Component
function WebsiteSubmissionCard() {
    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below w-full lg:w-auto lg:min-w-[200px] xl:min-w-[240px]">
            <h3 className="text-primary font-extrabold text-sm sm:text-base mb-4">Origem do pedido</h3>
            <div className="flex items-start gap-3">
                <div className="bg-accent rounded-full w-10 h-10 sm:w-12 sm:h-12 flex items-center justify-center flex-shrink-0">
                    <FaGlobe className="w-5 h-5 text-black" />
                </div>
                <div className="flex flex-col gap-1">
                    <p className="text-black font-medium text-sm sm:text-base">Formulário público do website</p>
                    <p className="text-gray-500 text-xs">Pedido submetido pelo próprio cliente — sem consultor associado.</p>
                </div>
            </div>
        </div>
    );
}

// Responsible Person Card Component
// When isAlsoSubmitter is true, combines "Responsável" and "Submetido por" into one card
function ResponsibleCard({ responsible, isAlsoSubmitter = false, emissionDate }) {
    if (!responsible) return null;
    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below w-full lg:w-auto lg:min-w-[200px] xl:min-w-[240px]">
            <h3 className="text-primary font-extrabold text-sm sm:text-base mb-4">
                {isAlsoSubmitter ? 'Responsável / Submetido por' : 'Responsável pelo Processo'}
            </h3>
            <div className="flex items-start gap-3">
                <div className="bg-accent rounded-full w-10 h-10 sm:w-12 sm:h-12 flex items-center justify-center flex-shrink-0">
                    <PersonIcon className="w-6 h-6 text-black" />
                </div>
                <div className="flex flex-col gap-1">
                    <p className="text-black font-medium text-sm sm:text-base">{responsible.name || 'N/A'}</p>
                    <p className="text-gray-600 text-xs sm:text-sm">{responsible.phone || 'N/A'}</p>
                    <p className="text-gray-600 text-xs sm:text-sm">{responsible.email || 'N/A'}</p>
                    {responsible.assigned_at && (
                        <p className="text-gray-500 text-xs mt-1">
                            Responsável desde: {responsible.assigned_at}
                        </p>
                    )}
                    {isAlsoSubmitter && emissionDate && (
                        <p className="text-gray-500 text-xs mt-1">
                            Emitido em: {emissionDate}
                        </p>
                    )}
                </div>
            </div>
        </div>
    );
}

// Gestor(a) de Crédito Card (LF-148 — assignment-based model)
// Shows the GC assigned to this process; unassigned ones render "Por atribuir"
// and sit in the triage queue. Assigner roles (CEO/CreditManager anywhere, DDJ
// in his structure — permissions.canAssignGc) get a select to (re)assign;
// everyone else sees the name read-only. The assignment history (who changed
// what, when) is collapsible under the card.
function GcManagerCard({ gcManager, canAssign = false, gcOptions = [], proposalId, history = [], hasResponsible = true, canReassign = false }) {
    const [isEditing, setIsEditing] = useState(false);
    const [isSaving, setIsSaving] = useState(false);
    const [historyExpanded, setHistoryExpanded] = useState(false);
    const [selectedId, setSelectedId] = useState(gcManager?.id ? String(gcManager.id) : "");
    // Offer to make the freshly assigned GC the process responsible too — only
    // when nobody holds that role yet and the current user may actually set it.
    const [offerResponsible, setOfferResponsible] = useState(null);
    const [savingResponsible, setSavingResponsible] = useState(false);

    const handleSave = () => {
        // Bail out when nothing is picked: an empty credit_manager_id is read by
        // the backend as "hand it back to the Super Gestor(a)", so saving the
        // untouched placeholder would silently reassign the process instead of
        // leaving it in the "Por atribuir" queue.
        if (!proposalId || !selectedId) return;
        setIsSaving(true);
        const assignedGc = gcOptions.find((gc) => String(gc.id) === String(selectedId)) || null;
        router.post(route('process.update-credit-manager', { id: proposalId }), {
            credit_manager_id: selectedId ? Number(selectedId) : null,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setIsEditing(false);
                handleToast({ message: 'Gestor(a) de Crédito atualizada', type: 'success' });
                if (assignedGc && !hasResponsible && canReassign) {
                    setOfferResponsible(assignedGc);
                }
            },
            onError: (errors) => {
                const firstError = Object.values(errors)[0];
                handleToast({
                    type: 'error',
                    message: 'Não foi possível atribuir',
                    description: firstError || 'Tente novamente.',
                });
            },
            onFinish: () => setIsSaving(false),
        });
    };

    const confirmResponsible = () => {
        if (!proposalId || !offerResponsible) return;
        setSavingResponsible(true);
        router.patch(route('process.update-assignment', { id: proposalId }), {
            assigned_id: offerResponsible.id,
        }, {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'Responsável definido', type: 'success' }),
            onError: () => handleToast({ type: 'error', message: 'Não foi possível definir o responsável' }),
            onFinish: () => {
                setSavingResponsible(false);
                setOfferResponsible(null);
            },
        });
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below w-full lg:w-auto lg:min-w-[200px] xl:min-w-[240px]">
            {offerResponsible && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" role="dialog" aria-modal="true">
                    <div className="bg-white rounded-2xl shadow-lg max-w-md w-full p-5 sm:p-6">
                        <h4 className="text-primary font-extrabold text-base sm:text-lg mb-2">Definir também como responsável?</h4>
                        <p className="text-gray-700 text-sm sm:text-base">
                            Este processo ainda não tem responsável atribuído. Queres que <strong>{offerResponsible.name}</strong> fique também como responsável pelo acompanhamento?
                        </p>
                        <div className="flex justify-end gap-2 mt-5">
                            <button
                                type="button"
                                onClick={() => setOfferResponsible(null)}
                                disabled={savingResponsible}
                                className="px-4 py-2 rounded-lg text-sm font-medium text-gray-700 hover:bg-gray-100 disabled:opacity-50"
                            >
                                Agora não
                            </button>
                            <button
                                type="button"
                                onClick={confirmResponsible}
                                disabled={savingResponsible}
                                className="px-4 py-2 rounded-lg text-sm font-bold bg-primary text-white hover:opacity-90 disabled:opacity-50"
                            >
                                {savingResponsible ? 'A guardar…' : 'Sim, definir'}
                            </button>
                        </div>
                    </div>
                </div>
            )}
            <div className="flex items-center justify-between gap-2 mb-4">
                <h3 className="text-primary font-extrabold text-sm sm:text-base">Gestor(a) de Crédito</h3>
                {canAssign && !isEditing && (
                    <button
                        type="button"
                        onClick={() => {
                            setSelectedId(gcManager?.id ? String(gcManager.id) : "");
                            setIsEditing(true);
                        }}
                        className="text-xs font-bold text-accent hover:underline whitespace-nowrap"
                    >
                        {gcManager ? 'Alterar' : 'Atribuir'}
                    </button>
                )}
            </div>
            {isEditing ? (
                <div className="flex flex-col gap-2">
                    <select
                        value={selectedId}
                        onChange={(e) => setSelectedId(e.target.value)}
                        className="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-primary bg-white"
                    >
                        {/* No "unassign" option: assigning is a one-way triage step, so
                            handing a process back means picking the Super Gestor(a)
                            explicitly — she heads the list. The placeholder is disabled
                            and gates the save button, because posting an empty value
                            would reassign to her silently. */}
                        <option value="" disabled>Selecionar…</option>
                        {gcOptions.map((gc) => (
                            <option key={gc.id} value={String(gc.id)}>{gc.name}</option>
                        ))}
                    </select>
                    <div className="flex gap-2">
                        <button
                            type="button"
                            onClick={handleSave}
                            disabled={isSaving || !selectedId}
                            className="bg-accent text-black px-3 py-1.5 rounded-lg text-xs font-medium hover:bg-accent/90 transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
                        >
                            {isSaving ? 'A guardar...' : 'Guardar'}
                        </button>
                        <button
                            type="button"
                            onClick={() => setIsEditing(false)}
                            disabled={isSaving}
                            className="bg-gray-100 text-gray-700 px-3 py-1.5 rounded-lg text-xs font-medium hover:bg-gray-200 transition-colors disabled:opacity-50"
                        >
                            Cancelar
                        </button>
                    </div>
                </div>
            ) : (
                <div className="flex items-start gap-3">
                    <div className="bg-accent rounded-full w-10 h-10 sm:w-12 sm:h-12 flex items-center justify-center flex-shrink-0">
                        <PersonIcon className="w-6 h-6 text-black" />
                    </div>
                    {/* min-w-0 lets the long email wrap instead of forcing the card wider */}
                    <div className="flex flex-col gap-1 min-w-0">
                        {gcManager ? (
                            <>
                                <p className="text-black font-medium text-sm sm:text-base break-words">{gcManager.name}</p>
                                <p className="text-gray-600 text-xs sm:text-sm">{gcManager.phone}</p>
                                <p className="text-gray-600 text-xs sm:text-sm break-words">{gcManager.email}</p>
                            </>
                        ) : (
                            /* Empty means "not triaged yet" — website submissions, plus
                               any legacy process created before assignment-on-create. */
                            <p className="text-black font-medium text-sm sm:text-base">Por atribuir</p>
                        )}
                    </div>
                </div>
            )}
            {history.length > 0 && (
                <div className="mt-4 pt-3 border-t border-gray-100">
                    <button
                        type="button"
                        onClick={() => setHistoryExpanded((v) => !v)}
                        aria-expanded={historyExpanded}
                        className="w-full flex items-center justify-between text-left text-xs font-bold text-gray-700 hover:text-gray-900"
                    >
                        <span>Histórico de atribuições ({history.length})</span>
                        <FaChevronDown className={`w-3 h-3 text-gray-400 transition-transform ${historyExpanded ? 'rotate-180' : ''}`} />
                    </button>
                    {historyExpanded && (
                        // Timeline rather than a flat list: the entries are a sequence,
                        // and the rule keeps them readable once there are several.
                        //
                        // The card is shrink-to-fit, so whatever is widest inside it
                        // sets its width. The "de X → para Y" lines are far longer than
                        // the contact block, so before this cap opening the history
                        // stretched the card and re-flowed the whole row. Capping the
                        // list (not the card) keeps the collapsed card at its natural
                        // width and wraps the history inside it. max-h scrolls a long
                        // history instead of growing past the sibling cards.
                        //
                        // The cap is lg-only: below that the card is w-full and the
                        // history should use all of it, not sit in a narrow strip.
                        <ul className="mt-3 space-y-3 w-full lg:max-w-[240px] max-h-52 overflow-y-auto pr-1">
                            {history.map((h, i) => (
                                <li key={i} className="border-l-2 border-gray-200 pl-3">
                                    {/* An automatic row is labelled "Automático" rather
                                        than carrying a name: nobody chose this GC, so
                                        putting a person there would read as a decision
                                        they never made. The reason it fired is not
                                        repeated here — an agent's default names the
                                        creator, and a website submission names the
                                        origin, both already on the adjacent cards. The
                                        full sentence stays on the status-history record. */}
                                    <p className="text-[11px] text-gray-400 leading-tight break-words">
                                        {h.at_formatted}
                                        {!h.automatic && h.by_name ? ` · ${h.by_name}` : ''}
                                    </p>
                                    {/* "Automático" was a grey suffix on the timestamp,
                                        the same weight as the "de" line right below it.
                                        Stacked, the eye read the origin as the label of
                                        the entry and the badge went unnoticed — client
                                        feedback 2026-07-29: "aparece Por atribuir, mas
                                        devia aparecer Automático". A badge makes it a
                                        property of the entry rather than more grey text.
                                        Same green pill the pending-side card uses, so
                                        "Automático" looks the same wherever it appears. */}
                                    {h.automatic && (
                                        <span className="inline-block mt-1 text-[11px] font-semibold px-2 py-0.5 rounded-full bg-green-100 text-green-800">
                                            Automático
                                        </span>
                                    )}
                                    {/* Origin and destination on their own lines: the
                                        column is narrow, and an inline arrow ends up
                                        stranded mid-wrap. Both are now labelled — the
                                        bare arrow left the first line looking like a
                                        state rather than where the process came from.
                                        The destination carries the weight, it is the
                                        part being read.

                                        An empty origin says "Sem gestor(a) atribuído(a)"
                                        and no longer "Por atribuir": that phrase is what
                                        the card prints for the *current* state, and
                                        seeing it inside the history is what made the
                                        entry ambiguous in the first place. */}
                                    <p className="mt-1 text-xs text-gray-500 leading-snug break-words">
                                        <span className="text-gray-400">De: </span>
                                        {h.from || 'Sem gestor(a) atribuído(a)'}
                                    </p>
                                    <p className="text-xs font-semibold text-gray-900 leading-snug break-words">
                                        <span className="font-normal text-gray-400">Para: </span>
                                        {h.to || 'Sem gestor(a) atribuído(a)'}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}

// Parceiro(a) de Negócio Card (LF-242 / decisão de 13/08)
// The partner is a reusable CONTACT (memória de contactos, como os bancos) —
// not a platform user. When none is associated the card renders "Sem parceiro
// associado". The credit team (permissions.canAssignPartner) can pick an
// existing contact from the memory OR add a new one inline (nome/email/
// telefone); everyone else sees the current partner read-only. The channel note
// composer can then direct a note (email) to this partner.
function BusinessPartnerCard({ partner, canAssign = false, partnerOptions = [], proposalId }) {
    const [isEditing, setIsEditing] = useState(false);
    const [isSaving, setIsSaving] = useState(false);
    const [selectedId, setSelectedId] = useState(partner?.id ? String(partner.id) : "");
    // "Novo contacto" inline mode — mirrors the bank contacts flow: the new
    // partner is persisted in the contacts memory (updateOrCreate by email) so
    // it can be reused on other processes.
    const [isNew, setIsNew] = useState(false);
    const [newPartner, setNewPartner] = useState({ name: "", email: "", phone: "", nif: "" });

    const startEditing = () => {
        setSelectedId(partner?.id ? String(partner.id) : "");
        setIsNew(false);
        setNewPartner({ name: "", email: "", phone: "", nif: "" });
        setIsEditing(true);
    };

    const handleSave = () => {
        if (!proposalId) return;
        const payload = isNew
            ? { new_partner: { name: newPartner.name.trim(), email: newPartner.email.trim(), phone: newPartner.phone.trim() || null, nif: newPartner.nif.trim() || null } }
            // Empty string clears the association (allowed — a process may have
            // no partner).
            : { business_partner_id: selectedId ? Number(selectedId) : null };
        setIsSaving(true);
        router.post(route('process.update-business-partner', { id: proposalId }), payload, {
            preserveScroll: true,
            onSuccess: () => {
                setIsEditing(false);
                handleToast({ message: 'Parceiro de Negócio atualizado', type: 'success' });
            },
            onError: (errors) => {
                const firstError = Object.values(errors)[0];
                handleToast({
                    type: 'error',
                    message: 'Não foi possível associar',
                    description: firstError || 'Tente novamente.',
                });
            },
            onFinish: () => setIsSaving(false),
        });
    };

    const newInvalid = isNew && (!newPartner.name.trim() || !newPartner.email.trim());

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below w-full lg:w-auto lg:min-w-[200px] xl:min-w-[240px]">
            <div className="flex items-center justify-between gap-2 mb-4">
                <h3 className="text-primary font-extrabold text-sm sm:text-base">Parceiro de Negócio</h3>
                {canAssign && !isEditing && (
                    <button
                        type="button"
                        onClick={startEditing}
                        className="text-xs font-bold text-accent hover:underline whitespace-nowrap"
                    >
                        {partner ? 'Alterar' : 'Associar'}
                    </button>
                )}
            </div>
            {isEditing ? (
                <div className="flex flex-col gap-2">
                    {isNew ? (
                        <>
                            <input
                                type="text"
                                value={newPartner.name}
                                onChange={(e) => setNewPartner((p) => ({ ...p, name: e.target.value }))}
                                placeholder="Nome"
                                className="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-primary bg-white"
                            />
                            <input
                                type="email"
                                value={newPartner.email}
                                onChange={(e) => setNewPartner((p) => ({ ...p, email: e.target.value }))}
                                placeholder="Email"
                                className="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-primary bg-white"
                            />
                            <input
                                type="tel"
                                value={newPartner.phone}
                                onChange={(e) => setNewPartner((p) => ({ ...p, phone: e.target.value }))}
                                placeholder="Telefone (opcional)"
                                className="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-primary bg-white"
                            />
                            <input
                                type="text"
                                value={newPartner.nif}
                                onChange={(e) => setNewPartner((p) => ({ ...p, nif: e.target.value }))}
                                placeholder="NIF (opcional)"
                                className="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-primary bg-white"
                            />
                            <button
                                type="button"
                                onClick={() => setIsNew(false)}
                                className="text-xs font-bold text-accent hover:underline self-start"
                            >
                                Escolher contacto existente
                            </button>
                        </>
                    ) : (
                        <>
                            <select
                                value={selectedId}
                                onChange={(e) => setSelectedId(e.target.value)}
                                className="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-primary bg-white"
                            >
                                <option value="">Sem parceiro</option>
                                {partnerOptions.map((p) => (
                                    <option key={p.id} value={String(p.id)}>{p.name}{p.email ? ` — ${p.email}` : ''}</option>
                                ))}
                            </select>
                            <button
                                type="button"
                                onClick={() => setIsNew(true)}
                                className="text-xs font-bold text-accent hover:underline self-start"
                            >
                                + Novo contacto
                            </button>
                        </>
                    )}
                    <div className="flex gap-2">
                        <button
                            type="button"
                            onClick={handleSave}
                            disabled={isSaving || newInvalid}
                            className="bg-accent text-black px-3 py-1.5 rounded-lg text-xs font-medium hover:bg-accent/90 transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
                        >
                            {isSaving ? 'A guardar...' : 'Guardar'}
                        </button>
                        <button
                            type="button"
                            onClick={() => setIsEditing(false)}
                            disabled={isSaving}
                            className="bg-gray-100 text-gray-700 px-3 py-1.5 rounded-lg text-xs font-medium hover:bg-gray-200 transition-colors disabled:opacity-50"
                        >
                            Cancelar
                        </button>
                    </div>
                </div>
            ) : (
                <div className="flex items-start gap-3">
                    <div className="bg-accent rounded-full w-10 h-10 sm:w-12 sm:h-12 flex items-center justify-center flex-shrink-0">
                        <PersonIcon className="w-6 h-6 text-black" />
                    </div>
                    <div className="flex flex-col gap-1 min-w-0">
                        {partner ? (
                            <>
                                <p className="text-black font-medium text-sm sm:text-base break-words">{partner.name}</p>
                                <p className="text-gray-600 text-xs sm:text-sm">{partner.phone}</p>
                                <p className="text-gray-600 text-xs sm:text-sm break-words">{partner.email}</p>
                            </>
                        ) : (
                            <p className="text-black font-medium text-sm sm:text-base">Sem parceiro associado</p>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}

// Pending Side Card Component
// Automatic by default — the side follows the stage (Proposal::STAGE_TO_PENDING_SIDE
// on the backend). A manual override is always respected: clicking a side pins it
// (pending_side_manual = true) so the auto-sync stops touching it; "Voltar a
// automático" clears the lock. Read-only when the user lacks edit permission.
function PendingSideCard({ pendingSide, isManual = false, canEdit = false, onSelect, onAuto }) {
    const allSides = [
        { id: "Cliente", label: "Cliente", fullLabel: "Cliente",            icon: PersonIcon },
        { id: "GC",      label: "GC",      fullLabel: "Gestão de Crédito",  icon: PersonIcon },
        { id: "Banco",   label: "Banco",   fullLabel: "Banco",              icon: PersonIcon },
        { id: "C",       label: "C",       fullLabel: "Consultor",          icon: PersonIcon },
    ];

    const activeSide = allSides.find(s => s.id === pendingSide) || allSides[0];
    const otherSides = allSides.filter(s => s.id !== pendingSide);

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below w-full h-full flex flex-col">
            <div className="flex items-start justify-between gap-2 mb-2">
                <h3 className="text-primary font-extrabold text-base sm:text-lg">
                    De que lado estão as pendências?
                </h3>
                <span className={`shrink-0 text-[11px] font-semibold px-2 py-0.5 rounded-full ${isManual ? 'bg-amber-100 text-amber-800' : 'bg-green-100 text-green-800'}`}>
                    {isManual ? 'Manual' : 'Automático'}
                </span>
            </div>
            <p className="text-gray-500 text-xs sm:text-sm mb-4">
                {isManual
                    ? 'Definida manualmente — não muda automaticamente com a etapa.'
                    : 'Atualizada automaticamente conforme a etapa do processo.'}
            </p>
            <div className="flex flex-col items-center flex-1">
                {/* Active side on top */}
                <div
                    className="bg-accent rounded-full w-24 h-24 sm:w-28 sm:h-28 md:w-32 md:h-32 flex items-center justify-center mb-4"
                    title={activeSide.fullLabel}
                >
                    <PersonIcon className="w-12 h-12 sm:w-16 sm:h-16 text-black" />
                </div>
                <p className="text-black font-medium text-base sm:text-lg mb-6">{activeSide.fullLabel}</p>

                {/* Other sides — clickable to pin manually when the user can edit */}
                <div className="flex gap-3 sm:gap-4">
                    {otherSides.map((side) => {
                        const content = (
                            <>
                                <div className="bg-accent rounded-full w-10 h-10 sm:w-12 sm:h-12 flex items-center justify-center">
                                    <side.icon className="w-6 h-6 text-black" />
                                </div>
                                <span className="mt-2 text-xs sm:text-sm text-black">{side.label}</span>
                            </>
                        );
                        return canEdit ? (
                            <button
                                key={side.id}
                                type="button"
                                onClick={() => onSelect?.(side.id)}
                                className="flex flex-col items-center opacity-60 hover:opacity-100 transition-opacity cursor-pointer"
                                title={`Definir manualmente: ${side.fullLabel}`}
                            >
                                {content}
                            </button>
                        ) : (
                            <div key={side.id} className="flex flex-col items-center opacity-50" title={side.fullLabel}>
                                {content}
                            </div>
                        );
                    })}
                </div>

                {canEdit && isManual && (
                    <button
                        type="button"
                        onClick={() => onAuto?.()}
                        className="mt-5 text-xs sm:text-sm font-semibold text-primary hover:underline"
                    >
                        Voltar a automático
                    </button>
                )}

                {/* Legend so new gestores don't have to hover to decode GC / C. */}
                <p className="mt-6 text-[11px] sm:text-xs text-gray-500 text-center leading-relaxed">
                    <span className="font-semibold text-gray-700">GC</span> = Gestão de Crédito
                    {' · '}
                    <span className="font-semibold text-gray-700">C</span> = Consultor
                </p>
                {canEdit && !isManual && (
                    <p className="mt-2 text-[11px] text-gray-400 text-center">
                        Clique num lado para o definir manualmente.
                    </p>
                )}
            </div>
        </div>
    );
}

// Process Stage Card Component
function ProcessStageCard({ stages, currentStage, persistedStage, onStageChange, onSave, isSaving = false, canEdit = true, canSetFinalStage = false, isLegacyProcess = false }) {
    // "Novo" and "RGPD Submetido" are transient/legacy under the new flow
    // (fresh proposals never rest at those stages — see ProposalStatusHistory
    // for the RGPD-complete audit instead). We hide them as DESTINATIONS, but
    // keep them visible while they're the proposal's persisted stage so the
    // consultor of a legacy process can see what's selected. Anchored to the
    // PERSISTED stage (not the live selection) so clicking another option
    // doesn't make the original disappear mid-edit.
    const hiddenWhenNotCurrent = ["Novo", "RGPD Submetido"];
    const anchorStage = persistedStage ?? currentStage;
    const allStages = [
        "Novo",
        "RGPD enviado",
        "RGPD Submetido",
        "Documentos requisitados",
        "Documentos em validação",
        "Documentos Aprovados",
        "Simulação banco",
        "Simulação de Bancos Enviada",
        "Banco Selecionado",
        "Crédito Aprovado",
        "Escrituras Agendada",
        "Escriturado",
        "Cancelado",
        "Descontinuado"
    ].filter(s => !hiddenWhenNotCurrent.includes(s) || s === anchorStage);

    const finalStages = ["Escriturado", "Cancelado", "Descontinuado"];

    // Stages whose value is owned by the system, not by the gestor:
    //   - "Documentos requisitados" is set by FundingDocumentRequestService::dispatch
    //     when all holders accept RGPD (it also generates the upload token and
    //     emails the client). Setting it manually leaves the workflow silently
    //     broken — no token, no email.
    //   - "Documentos em validação" is set by FundingDocumentRequestService::submitForReview
    //     when the client finishes the public upload flow. Moves to
    //     "Documentos Aprovados" on staff approval.
    //   - "Documentos Aprovados" is set by FundingDocumentRequestService::approve
    //     when the gestor de crédito approves the submitted documentation.
    // We surface them in the list (so the consultor sees the current state when
    // the proposta IS in one of them), but disable selection and explain why.
    const autoManagedStages = {
        "Documentos requisitados": "Definido automaticamente quando todos os titulares aceitam o RGPD. Não pode ser setado manualmente.",
        "Documentos em validação": "Definido automaticamente quando o cliente termina a submissão dos documentos. Move-se quando o gestor de crédito aprova ou rejeita.",
        "Documentos Aprovados": "Definido automaticamente quando o gestor de crédito aprova a documentação submetida pelo cliente.",
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below w-full h-full flex flex-col">
            <h3 className="text-primary font-extrabold text-base sm:text-lg mb-6">
                Em que etapa se encontra o processo?
            </h3>
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4 mb-6 flex-1">
                {allStages.map((stage) => {
                    const isFinalStage = finalStages.includes(stage);
                    // Auto-managed stages are only locked for processes driven by
                    // the online flow. Legacy processes (no token/RGPD) are managed
                    // manually, so these stages stay selectable for them.
                    const isAutoManaged = (stage in autoManagedStages) && !isLegacyProcess;
                    const isCurrent = currentStage === stage;
                    // Auto-managed stages remain non-selectable even when the
                    // current value (you can't manually re-confirm them either).
                    const canSelectStage = canEdit
                        && (!isFinalStage || canSetFinalStage)
                        && !isAutoManaged;

                    return (
                        <label
                            key={stage}
                            title={isAutoManaged ? autoManagedStages[stage] : undefined}
                            className={`flex items-center gap-2 ${canSelectStage ? 'cursor-pointer' : 'cursor-not-allowed opacity-50'}`}
                        >
                            <div className="relative">
                                <input
                                    type="checkbox"
                                    checked={isCurrent}
                                    onChange={() => canSelectStage && onStageChange(stage)}
                                    disabled={!canSelectStage}
                                    className="sr-only"
                                />
                                <div className={`w-5 h-5 border-2 rounded ${
                                    isCurrent
                                        ? 'bg-primary border-primary'
                                        : 'border-gray-300'
                                } flex items-center justify-center`}>
                                    {isCurrent && (
                                        <FaCheck className="w-3 h-3 text-white" />
                                    )}
                                </div>
                            </div>
                            <span className="text-sm sm:text-base text-black flex items-center gap-1">
                                {stage}
                                {isAutoManaged && (
                                    <span className="text-[10px] text-gray-500 font-normal" aria-hidden="true">🔒</span>
                                )}
                            </span>
                        </label>
                    );
                })}
            </div>
            {canEdit && (
                <button
                    onClick={onSave}
                    disabled={isSaving}
                    className="w-full lg:w-auto lg:self-start lg:px-8 bg-accent text-black text-sm py-3 rounded-lg font-medium hover:bg-accent/90 transition-colors mt-auto disabled:opacity-50"
                >
                    {isSaving ? "A guardar..." : "Guardar"}
                </button>
            )}
        </div>
    );
}

// Document Item Component
function DocumentItem({ document, isAddNew = false, onUpload, onDelete, isUploading = false, canDelete = true }) {
    const fileInputRef = useRef(null);
    const [localIsUploading, setLocalIsUploading] = useState(false);
    const [showDeleteDialog, setShowDeleteDialog] = useState(false);
    const [isDeleting, setIsDeleting] = useState(false);

    const handleFileSelect = async (e) => {
        const file = e.target.files?.[0];
        if (!file) return;

        // Validate file type
        const allowedTypes = ['application/pdf', 'image/jpeg', 'image/jpg', 'image/png'];
        if (!allowedTypes.includes(file.type)) {
            handleToast({ type: 'error', message: 'Tipo de ficheiro inválido', description: 'Apenas PDF, JPG e PNG são permitidos.' });
            return;
        }

        // Validate file size (16MB max) for non-image files only.
        // Images are compressed before upload so any size is acceptable here.
        if (!file.type.startsWith('image/')) {
            const maxSize = 16 * 1024 * 1024; // 16MB
            if (file.size > maxSize) {
                handleToast({ type: 'error', message: 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.' });
                return;
            }
        }

        if (onUpload) {
            setLocalIsUploading(true);
            try {
                await onUpload(file);
            } catch (error) {
                console.error('Error uploading file:', error);
                handleToast({ type: 'error', message: 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.' });
            } finally {
                setLocalIsUploading(false);
                // Reset input
                if (e.target) {
                    e.target.value = '';
                }
            }
        }
    };

    const handleDeleteClick = (e) => {
        e.stopPropagation();
        setShowDeleteDialog(true);
    };

    const handleDeleteConfirm = async () => {
        if (!document || !onDelete) return;
        setIsDeleting(true);
        try {
            await onDelete(document.id);
            setShowDeleteDialog(false);
        } catch (error) {
            console.error('Error deleting document:', error);
            handleToast({ type: 'error', message: 'Erro ao eliminar', description: 'Tente novamente.' });
        } finally {
            setIsDeleting(false);
        }
    };

    if (isAddNew) {
        return (
            <div className="flex flex-col items-center gap-2 flex-shrink-0 w-28 sm:w-36">
                <label className="bg-white border-2 border-accent rounded-lg w-20 h-20 sm:w-24 sm:h-24 flex items-center justify-center cursor-pointer hover:bg-accent/5 transition-colors relative">
                    <input
                        type="file"
                        ref={fileInputRef}
                        onChange={handleFileSelect}
                        accept=".pdf,.jpg,.jpeg,.png"
                        className="hidden"
                        disabled={localIsUploading || isUploading}
                    />
                    {localIsUploading || isUploading ? (
                        <FaSpinner className="w-6 h-6 sm:w-8 sm:h-8 text-primary animate-spin" />
                    ) : (
                        <FaPlus className="w-6 h-6 sm:w-8 sm:h-8 text-primary" />
                    )}
                </label>
                <div className="text-center">
                    <p className="text-xs sm:text-sm text-black font-medium leading-tight">Adicionar</p>
                    <p className="text-xs text-gray-500">Documento</p>
                </div>
            </div>
        );
    }

    // Identity documents (CC/passaporte/etc.) are sensitive: they open via the
    // encrypted route, show a lock and can't be deleted here — deletion stays in
    // the dedicated "Documentos de Identificação" section.
    const isSensitive = !!document.is_sensitive;
    // Sensitive identity docs still open via the encrypted route, but render
    // exactly like any other document (no special colour / "Sensível" tag).
    const viewHref = isSensitive
        ? route('documents.cc.view', { id: document.id })
        : route('documents.view', document.id);
    const displayTitle = document.label || document.name;
    const displaySubtitle = document.name.split('.').pop().toUpperCase();

    // Purged after an RGPD withdrawal — the actual file no longer exists on
    // disk. Show a disabled tile instead of an inviting card that would 404.
    if (document.purged) {
        return (
            <div
                className="flex flex-col items-center gap-2 flex-shrink-0 w-28 sm:w-36 relative opacity-60"
                title="Documento removido após retirada de consentimento RGPD"
            >
                <div className="relative rounded-lg w-20 h-20 sm:w-24 sm:h-24 flex items-center justify-center bg-gray-100 border border-dashed border-gray-300">
                    <span className="text-2xl">🗑️</span>
                </div>
                <div className="text-center w-full">
                    <p className="text-xs sm:text-sm text-gray-600 font-medium leading-tight italic">
                        Documento removido
                    </p>
                    <p className="text-[10px] text-gray-400">RGPD</p>
                </div>
            </div>
        );
    }

    return (
        <div className="flex flex-col items-center gap-2 flex-shrink-0 w-28 sm:w-36 relative group">
            <a
                href={viewHref}
                target="_blank"
                rel="noopener noreferrer"
                className="relative rounded-lg w-20 h-20 sm:w-24 sm:h-24 flex items-center justify-center shadow-below transition-colors cursor-pointer bg-white hover:bg-accent"
            >
                <FaFile className="w-6 h-6 sm:w-8 sm:h-8 text-accent group-hover:text-black transition-colors" />
            </a>
            {canDelete && !isSensitive && (
                <button
                    onClick={handleDeleteClick}
                    className="absolute -top-1 -right-1 bg-red-500 text-black rounded-full w-5 h-5 flex items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity hover:bg-red-600"
                    title="Eliminar documento"
                >
                    <FaTimes className="w-3 h-3" />
                </button>
            )}
            <div className="text-center w-full">
                <p
                    className="text-xs sm:text-sm text-black font-medium leading-tight w-full break-words"
                    title={displayTitle}
                    style={{ display: '-webkit-box', WebkitLineClamp: 3, WebkitBoxOrient: 'vertical', overflow: 'hidden' }}
                >
                    {displayTitle}
                </p>
                <p className="text-xs text-gray-500">
                    {displaySubtitle}
                </p>
            </div>

            <DeleteConfirmationDialog
                isOpen={showDeleteDialog}
                onClose={() => setShowDeleteDialog(false)}
                onConfirm={handleDeleteConfirm}
                title="Eliminar Documento"
                description={`Tem a certeza que deseja eliminar "${document.name}"? Esta ação não pode ser desfeita.`}
                confirmText="Eliminar"
                loading={isDeleting}
            />
        </div>
    );
}

// One row of the "Documentos pedidos" checklist: a required document with its
// status, uploaded files (open/remove) and a per-slot upload control.
function RequiredDocChecklistRow({ row, proposalId, holderId, canUpload, canDelete }) {
    const inputRef = useRef(null);
    const [isUploading, setIsUploading] = useState(false);
    const [removingId, setRemovingId] = useState(null);
    // Adding/removing here touches the client's submitted documentation, so both
    // actions go through a confirmation warning.
    const [confirm, setConfirm] = useState(null);

    const handleConfirm = () => {
        if (confirm?.kind === 'add') {
            setConfirm(null);
            inputRef.current?.click();
        } else if (confirm?.kind === 'remove') {
            const id = confirm.id;
            setConfirm(null);
            removeFile(id);
        }
    };

    const uploadFiles = async (fileList) => {
        const files = Array.from(fileList || []);
        if (!files.length) return;
        setIsUploading(true);
        for (const file of files) {
            let toUpload = file;
            try { toUpload = await maybeCompressImage(file); } catch { toUpload = file; }
            await new Promise((resolve) => {
                const fd = new FormData();
                fd.append('file', toUpload);
                fd.append('funding_required_document_id', row.required_document_id);
                if (holderId) fd.append('holder_id', holderId);
                router.post(route('process.upload-document', { proposalId }), fd, {
                    forceFormData: true,
                    preserveScroll: true,
                    preserveState: false,
                    onError: (errors) => handleToast({ message: errors?.file || 'Falha ao carregar o documento', type: 'error' }),
                    onFinish: resolve,
                });
            });
        }
        setIsUploading(false);
        if (inputRef.current) inputRef.current.value = '';
    };

    const removeFile = (id) => {
        setRemovingId(id);
        router.delete(route('process.delete-document', { documentId: id }), {
            preserveScroll: true,
            preserveState: false,
            onSuccess: () => handleToast({ message: 'Documento removido', type: 'success' }),
            onError: () => handleToast({ message: 'Falha ao remover o documento', type: 'error' }),
            onFinish: () => setRemovingId(null),
        });
    };

    const hasFiles = row.files.length > 0;

    return (
        <div className="border border-gray-200 rounded-lg p-3 bg-white">
            <div className="flex items-center justify-between gap-2 mb-2">
                <div className="flex items-center gap-2 min-w-0">
                    <span className={row.satisfied ? 'text-green-600' : (row.is_required === false ? 'text-gray-400' : 'text-orange-500')}>
                        {row.satisfied ? '✓' : (row.is_required === false ? '○' : '⚠')}
                    </span>
                    <span className="text-sm font-semibold text-gray-800 truncate" title={row.title}>
                        {row.title}
                        {row.is_required === false && (
                            <span className="ml-1.5 text-xs font-normal text-gray-400">(opcional)</span>
                        )}
                    </span>
                </div>
                {!row.satisfied && row.is_required !== false && (
                    <span className="text-xs text-orange-600 font-medium whitespace-nowrap">Em falta</span>
                )}
            </div>

            <>
                    {hasFiles && (
                        <div className="flex flex-col gap-1 mb-2">
                            {row.files.map((f) => f.purged ? (
                                // Document was purged after RGPD withdrawal — file no longer
                                // exists on disk; show a disabled marker instead of an invite
                                // to view/download something the server can't serve.
                                <div
                                    key={f.id}
                                    className="flex items-center justify-between gap-2 bg-gray-100 border border-gray-200 rounded px-2 py-1 text-gray-500"
                                    title="Documento removido após retirada de consentimento RGPD"
                                >
                                    <span className="flex items-center gap-1.5 min-w-0 text-xs italic">
                                        <span className="flex-shrink-0">🗑️</span>
                                        <span className="truncate">Documento removido (RGPD)</span>
                                    </span>
                                </div>
                            ) : (
                                <div key={f.id} className="flex items-center justify-between gap-2 bg-green-50 border border-green-200 rounded px-2 py-1">
                                    <a
                                        href={route('documents.view', f.id)}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="flex items-center gap-1.5 min-w-0 text-xs text-green-800 hover:underline"
                                        title={`Ver ${f.name}`}
                                    >
                                        <FaEye className="flex-shrink-0" size={12} />
                                        <span className="truncate">{f.label}</span>
                                    </a>
                                    {canDelete && (
                                        <button
                                            type="button"
                                            onClick={() => setConfirm({ kind: 'remove', id: f.id })}
                                            disabled={removingId === f.id}
                                            className="text-xs text-red-600 hover:text-red-700 whitespace-nowrap disabled:opacity-50"
                                            title="Remover documento"
                                        >
                                            {removingId === f.id ? '…' : '✕'}
                                        </button>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}
                    {canUpload && (
                        <>
                            <input
                                ref={inputRef}
                                type="file"
                                multiple
                                accept=".pdf,.jpg,.jpeg,.png"
                                className="hidden"
                                onChange={(e) => uploadFiles(e.target.files)}
                            />
                            <button
                                type="button"
                                onClick={() => setConfirm({ kind: 'add' })}
                                disabled={isUploading}
                                className={`text-xs font-semibold rounded px-3 py-1.5 disabled:opacity-50 ${
                                    hasFiles
                                        ? 'border border-dashed border-gray-300 text-gray-600 hover:border-primary hover:text-primary'
                                        : 'bg-[#E2A90C] text-white hover:opacity-90'
                                }`}
                            >
                                {isUploading ? 'A enviar…' : hasFiles ? '+ Adicionar' : 'Carregar'}
                            </button>
                        </>
                    )}
                </>

            <DeleteConfirmationDialog
                isOpen={!!confirm}
                onClose={() => setConfirm(null)}
                onConfirm={handleConfirm}
                title={confirm?.kind === 'remove' ? 'Remover documento da submissão do cliente' : 'Adicionar documento à submissão do cliente'}
                description={confirm?.kind === 'remove'
                    ? 'Este ficheiro faz parte da documentação que o cliente submeteu. Se estiver errado ou ilegível, o normal é Rejeitar e devolver ao cliente com uma nota. Remove só em casos excecionais (ex.: duplicado ou carregado por engano). Esta ação não pode ser desfeita.'
                    : 'Vais juntar um ficheiro à documentação que o cliente submeteu. Para pedir um documento em falta, o normal é Rejeitar com uma nota. Usa isto só em casos excecionais (ex.: documento recebido por email/presencialmente).'}
                confirmText={confirm?.kind === 'remove' ? 'Remover' : 'Adicionar'}
                loading={false}
            />
        </div>
    );
}

// "Documentos pedidos" checklist — the documents the financing type requires,
// shown only after the client has submitted (gated by the caller).
function RequiredDocsChecklist({ title, subtitle = null, documents = [], proposalId, holderId = null, canUpload = false, canDelete = false, downloadUrl = null }) {
    if (!documents.length) return null;
    // Optional documents (is_required === false) don't count towards the
    // "entregues" progress — they still render, just labelled "(opcional)".
    const requiredDocs = documents.filter((d) => d.is_required !== false);
    const done = requiredDocs.filter((d) => d.satisfied).length;
    return (
        <div className="mb-6">
            <div className="flex items-start justify-between gap-2 mb-3">
                <div>
                    <h4 className="text-primary font-extrabold text-base sm:text-lg">{title}</h4>
                    {subtitle && <p className="text-xs font-normal text-gray-500 mt-0.5">{subtitle}</p>}
                </div>
                <div className="flex items-center gap-3 shrink-0">
                    {requiredDocs.length > 0 && (
                        <span className="text-xs font-semibold text-gray-500">{done}/{requiredDocs.length} entregues</span>
                    )}
                    {downloadUrl && (
                        <a
                            href={downloadUrl}
                            download
                            title="Descarregar todos os documentos"
                            className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg text-xs font-medium bg-green-100 text-green-700 hover:bg-green-200 transition-colors"
                        >
                            Descarregar todos
                        </a>
                    )}
                </div>
            </div>
            {(canUpload || canDelete) && (
                <div className="bg-amber-50 border-l-4 border-[#E2A90C] rounded-md p-3 mb-3 text-xs text-amber-900">
                    ⚠️ Estes documentos foram submetidos pelo cliente. Se algo estiver errado ou em falta, o normal é <strong>Rejeitar</strong> e devolver ao cliente com uma nota. Só adiciona/remove aqui em casos excecionais (ex.: documento recebido por outro meio).
                </div>
            )}
            <div className="grid sm:grid-cols-2 gap-3">
                {documents.map((row) => (
                    <RequiredDocChecklistRow
                        key={row.required_document_id}
                        row={row}
                        proposalId={proposalId}
                        // Shared (non-per-holder) rows always upload unscoped
                        // (holder_id null), even when shown inside a holder's
                        // checklist — so their slot keeps matching.
                        holderId={row.is_per_holder === false ? null : holderId}
                        canUpload={canUpload}
                        canDelete={canDelete}
                    />
                ))}
            </div>
        </div>
    );
}

// Holder Card Component
function HolderCard({ holderNumber, holderName, email, phone, nif, birthDate, holderId, proposalId, documents = [], requiredDocuments = [], docsSubmitted = false, docsApproved = false, hasDocuments = false, docsHasToken = false, docsReturnedAt = null, docsReturnedNote = null, canEdit = true, canDeleteDocuments = true, canUpload = true, canViewDocuments = true, includeSharedInDownload = false }) {
    const [isEditing, setIsEditing] = useState(false);
    const [collapsed, setCollapsed] = useState(false);
    const [nameValue, setNameValue] = useState(holderName);
    const [emailValue, setEmailValue] = useState(email);
    const [phoneValue, setPhoneValue] = useState(phone);
    const [isSaving, setIsSaving] = useState(false);
    const [holderDocuments, setHolderDocuments] = useState(documents);
    const [isUploading, setIsUploading] = useState(false);
    const [zipProcessingState, setZipProcessingState] = useState(null);
    const [isProcessingZip, setIsProcessingZip] = useState(false);
    const abortControllerRef = useRef(null);
    const zipInputRef = useRef(null);
    const folderInputRef = useRef(null);
    const filesInputRef = useRef(null);
    const [showUploadMenu, setShowUploadMenu] = useState(false);
    const uploadMenuRef = useRef(null);

    // Close upload menu when clicking outside
    useEffect(() => {
        const handleClickOutside = (e) => {
            if (uploadMenuRef.current && !uploadMenuRef.current.contains(e.target)) {
                setShowUploadMenu(false);
            }
        };
        if (showUploadMenu) {
            document.addEventListener('mousedown', handleClickOutside);
            return () => document.removeEventListener('mousedown', handleClickOutside);
        }
    }, [showUploadMenu]);

    // Fetch documents on mount and when holderId changes
    useEffect(() => {
        if (proposalId && holderId) {
            // Documents are passed as props, but we can also fetch them if needed
            setHolderDocuments(documents);
        }
    }, [proposalId, holderId, documents]);

    // Update name, email, phone when props change
    useEffect(() => {
        setNameValue(holderName);
        setEmailValue(email);
        setPhoneValue(phone);
    }, [holderName, email, phone]);

    const handleDocumentUpload = async (file) => {
        if (!proposalId) return;

        setIsUploading(true);
        try {
            // Compress images client-side before upload
            let fileToUpload;
            try {
                fileToUpload = await maybeCompressImage(file);
            } catch (err) {
                if (err?.imageTooLarge) {
                    // Image exceeds browser decode limits (e.g. ultra-high-res panoramas).
                    // Uploading the original would be rejected by the server anyway.
                    handleToast({
                        type: 'error',
                        message: 'Imagem demasiado grande',
                        description: 'A imagem excede os limites de processamento do browser. Por favor, redimensione-a para menos de 25 megapixéis antes de carregar.',
                    });
                    setIsUploading(false);
                    return;
                }
                fileToUpload = file;
            }

            const formData = new FormData();
            formData.append('file', fileToUpload);
            if (holderId) {
                formData.append('holder_id', holderId);
            }
            formData.append('document_type', 'other');

            await router.post(route('process.upload-document', { proposalId }), formData, {
                forceFormData: true,
                preserveScroll: true,
                preserveState: false, // Reload the page data
                onSuccess: () => {
                    handleToast({ message: 'Documento carregado', type: 'success' });
                },
                onError: (errors) => {
                    console.error('Error uploading document:', errors);
                    throw new Error('Failed to upload document');
                },
                onFinish: () => {
                    setIsUploading(false);
                }
            });
        } catch (error) {
            setIsUploading(false);
            throw error;
        }
    };

    const handleDocumentDelete = async (documentId) => {
        try {
            await router.delete(route('process.delete-document', { documentId }), {
                preserveScroll: true,
                onSuccess: () => {
                    // Remove from local state
                    setHolderDocuments(prev => prev.filter(doc => doc.id !== documentId));
                    // Reload to get updated list
                    router.reload({ only: ['proposal'] });
                    handleToast({ message: 'Documento eliminado', type: 'success' });
                },
                onError: (errors) => {
                    console.error('Error deleting document:', errors);
                    throw new Error('Failed to delete document');
                }
            });
        } catch (error) {
            throw error;
        }
    };

    const uploadProcessedFiles = async (processedFiles, filesMeta) => {
        // Filter out excluded files — only upload images and PDFs
        const uploadableFiles = processedFiles.filter(pf => {
            const meta = filesMeta.find(f => f.name === pf.path);
            return meta && meta.status !== 'excluded';
        });

        if (uploadableFiles.length === 0) {
            setZipProcessingState(prev => ({ ...prev, stage: 'done', overallProgress: 100 }));
            return;
        }

        // --- Stage: Upload files individually ---
        const cancelledRef = { current: false };
        abortControllerRef.current = { abort: () => { cancelledRef.current = true; } };

        const createdIds = [];
        const failedFiles = [];

        for (let i = 0; i < uploadableFiles.length; i++) {
            if (cancelledRef.current) break;

            const pf = uploadableFiles[i];
            const fileInfo = filesMeta.find(f => f.name === pf.path);

            // Mark file as uploading
            if (fileInfo) fileInfo.status = 'uploading';
            setZipProcessingState(prev => ({
                ...prev,
                stage: 'uploading',
                files: [...filesMeta],
                overallProgress: 80 + Math.round((i / uploadableFiles.length) * 20),
                currentUpload: i + 1,
                totalUploads: uploadableFiles.length,
            }));

            try {
                const uploadFile = new File([pf.blob], pf.filename, { type: pf.blob.type || 'application/octet-stream' });
                const formData = new FormData();
                formData.append('file', uploadFile);
                if (holderId) formData.append('holder_id', holderId);

                const response = await axios.post(route('process.upload-document', { proposalId }), formData);
                const data = response.data;

                createdIds.push(data.document?.id);

                // Update file info with server response
                if (fileInfo) {
                    if (data.pdfCompression) {
                        fileInfo.originalSize = data.pdfCompression.originalSize;
                        fileInfo.compressedSize = data.pdfCompression.compressedSize;
                    }
                    fileInfo.status = 'uploaded';
                }

                // Release blob to free memory
                pf.blob = null;

                setZipProcessingState(prev => ({
                    ...prev,
                    files: [...filesMeta],
                    overallProgress: 80 + Math.round(((i + 1) / uploadableFiles.length) * 20),
                }));
            } catch (err) {
                const responseData = err?.response?.data;
                const errors = responseData?.errors;
                let reason;

                if (errors?.file) {
                    reason = Array.isArray(errors.file) ? errors.file[0] : errors.file;
                } else if (err?.response?.status === 413) {
                    reason = 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.';
                } else {
                    reason = responseData?.message || 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.';
                }

                if (fileInfo) {
                    fileInfo.status = 'upload_failed';
                    fileInfo.error = reason;
                }
                failedFiles.push({ name: pf.filename, reason });

                // Atomic rollback: delete all previously created documents
                for (const id of createdIds) {
                    try { await axios.delete(route('process.delete-document', { documentId: id })); } catch {}
                }

                setZipProcessingState(prev => ({
                    ...prev,
                    stage: 'upload_error',
                    overallProgress: 100,
                    files: [...filesMeta],
                    uploadError: 'Não foi possível importar todos os ficheiros.',
                    failedFiles,
                }));
                router.reload({ preserveScroll: true });
                return;
            }
        }

        // If user cancelled mid-loop, silently clean up created documents.
        // UI reset and toast are already handled by handleCancelZipProcessing.
        if (cancelledRef.current) {
            for (const id of createdIds) {
                try { await axios.delete(route('process.delete-document', { documentId: id })); } catch {}
            }
            router.reload({ preserveScroll: true });
            return;
        }

        // All files uploaded successfully
        setZipProcessingState(prev => ({
            ...prev,
            stage: 'done',
            overallProgress: 100,
            files: [...filesMeta],
        }));
        router.reload({ preserveScroll: true });
    };

    const handleZipUpload = async (e) => {
        const file = e.target.files?.[0];
        if (!file || !proposalId) return;

        // Reset input immediately so the same file can be re-selected
        if (e.target) e.target.value = '';

        setIsProcessingZip(true);
        setZipProcessingState({ uploadType: 'zip' });

        const onProgress = (state) => setZipProcessingState(prev => ({ ...state, uploadType: prev?.uploadType ?? 'zip' }));

        const abortController = new AbortController();
        abortControllerRef.current = abortController;

        let result;
        try {
            result = await processZipFile(file, onProgress, abortController.signal);

            if (result.tooLarge) {
                return;
            }
        } catch (err) {
            if (err.name === 'AbortError') {
                setIsProcessingZip(false);
                setZipProcessingState(null);
                handleToast({ type: 'info', message: 'Upload cancelado' });
                return;
            }
            setZipProcessingState(prev => ({ ...prev, stage: 'error', overallProgress: 100 }));
            return;
        }

        await uploadProcessedFiles(result.processedFiles, result.files);
    };

    const handleFolderUpload = async (e, uploadType = 'folder') => {
        const files = e.target.files;
        if (!files || files.length === 0 || !proposalId) return;

        // Copy FileList to array BEFORE resetting input (resetting clears the live FileList)
        const fileArray = Array.from(files);

        // Reset input immediately so the same folder can be re-selected
        if (e.target) e.target.value = '';

        setIsProcessingZip(true);
        setZipProcessingState({ uploadType });

        const onProgress = (state) => setZipProcessingState(prev => ({ ...state, uploadType: prev?.uploadType ?? uploadType }));

        const abortController = new AbortController();
        abortControllerRef.current = abortController;

        let result;
        try {
            result = await processFolderFiles(fileArray, onProgress, abortController.signal);

            if (result.tooLarge) {
                return;
            }
        } catch (err) {
            if (err.name === 'AbortError') {
                setIsProcessingZip(false);
                setZipProcessingState(null);
                handleToast({ type: 'info', message: 'Upload cancelado' });
                return;
            }
            setZipProcessingState(prev => ({ ...prev, stage: 'error', overallProgress: 100 }));
            return;
        }

        await uploadProcessedFiles(result.processedFiles, result.files);
    };

    const handleCancelZipProcessing = () => {
        const isFinished = ['done', 'too_large', 'error', 'upload_error'].includes(zipProcessingState?.stage);
        abortControllerRef.current?.abort();
        setIsProcessingZip(false);
        setZipProcessingState(null);
        if (!isFinished) {
            handleToast({ type: 'info', message: 'Upload cancelado' });
        }
    };

    const handleSave = async () => {
        if (!holderId || !proposalId) return;

        setIsSaving(true);
        try {
            await router.patch(route('process.update-holder', { proposalId, holderId }), {
                name: nameValue,
                email: emailValue,
                phone: phoneValue
            }, {
                preserveScroll: true,
                onSuccess: () => {
                    setIsEditing(false);
                    handleToast({ message: 'Titular guardado', type: 'success' });
                },
                onError: (errors) => {
                    handleToast({
                        message: 'Não foi possível guardar o titular',
                        description: Object.values(errors)[0] || 'Verifique os dados e tente novamente.',
                        type: 'error',
                    });
                },
                onFinish: () => {
                    setIsSaving(false);
                }
            });
        } catch (error) {
            handleToast({
                message: 'Não foi possível guardar o titular',
                description: 'Ocorreu um erro inesperado. Tente novamente.',
                type: 'error',
            });
            setIsSaving(false);
        }
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
            {/* Header: Title and Edit Button */}
            <div className="flex justify-between items-center mb-6">
                <h3 className="text-primary font-extrabold text-base sm:text-lg">
                    Nome do {holderNumber}° Titular
                </h3>
                <div className="flex items-center gap-2">
                    {canEdit && (
                        <button
                            onClick={() => {
                                if (isEditing) {
                                    handleSave();
                                } else {
                                    setIsEditing(true);
                                }
                            }}
                            disabled={isSaving}
                            className="bg-accent text-black px-4 py-2 rounded-lg text-sm font-medium hover:bg-accent/90 transition-colors disabled:opacity-50"
                        >
                            {isSaving ? "A guardar..." : (isEditing ? "Guardar" : "Editar")}
                        </button>
                    )}
                    <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent p-1" title={collapsed ? "Expandir" : "Recolher"}>
                        <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                    </button>
                </div>
            </div>

            {/* Conteúdo colapsável */}
            <div className={collapsed ? 'hidden' : ''}>
            {/* Contact Information */}
            <div className="mb-6 space-y-4">
                {/* Name Field */}
                <div>
                    <label className="block text-sm font-bold text-gray-700 mb-2">Nome</label>
                    <input
                        type="text"
                        value={nameValue}
                        onChange={(e) => setNameValue(e.target.value)}
                        disabled={!isEditing}
                        className={`w-full px-4 py-2 border rounded-lg text-sm ${
                            isEditing
                                ? 'bg-white border-gray-300 text-gray-700'
                                : 'bg-gray-100 border-gray-300 text-gray-700'
                        }`}
                        placeholder="Nome completo"
                    />
                </div>

                {/* Birth Date + NIF - Side by Side */}
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label className="block text-sm font-bold text-gray-700 mb-2">Data de Nascimento</label>
                        <input
                            type="date"
                            value={birthDate || ''}
                            disabled
                            className="w-full px-4 py-2 border rounded-lg text-sm bg-gray-100 border-gray-300 text-gray-700"
                        />
                    </div>
                    <div>
                        <label className="block text-sm font-bold text-gray-700 mb-2">NIF</label>
                        <input
                            type="text"
                            value={nif || ''}
                            disabled
                            placeholder="Por preencher pelo cliente"
                            className="w-full px-4 py-2 border rounded-lg text-sm bg-gray-100 border-gray-300 text-gray-700"
                        />
                    </div>
                </div>

                {/* Email and Phone - Side by Side */}
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    {/* Email Field */}
                    <div>
                        <label className="block text-sm font-bold text-gray-700 mb-2">Email</label>
                        <input
                            type="email"
                            value={emailValue}
                            onChange={(e) => setEmailValue(e.target.value)}
                            disabled={!isEditing}
                            className={`w-full px-4 py-2 border rounded-lg text-sm ${
                                isEditing
                                    ? 'bg-white border-gray-300 text-gray-700'
                                    : 'bg-gray-100 border-gray-300 text-gray-700'
                            }`}
                            placeholder="cliente@email.pt"
                        />
                    </div>

                    {/* Phone Contact Field */}
                    <div>
                        <label className="block text-sm font-bold text-gray-700 mb-2">
                            Contacto Telefónico do Cliente
                        </label>
                        <input
                            type="tel"
                            value={phoneValue}
                            onChange={(e) => setPhoneValue(e.target.value)}
                            disabled={!isEditing}
                            className={`w-full px-4 py-2 border rounded-lg text-sm ${
                                isEditing
                                    ? 'bg-white border-gray-300 text-gray-700'
                                    : 'bg-gray-100 border-gray-300 text-gray-700'
                            }`}
                            placeholder="+351 911 111 111"
                        />
                    </div>
                </div>
            </div>

            {/* Documentos pedidos — checklist após submissão; antes disso, uma
                mensagem contextual a explicar o estado (a aguardar / devolvido). */}
            {canViewDocuments && docsSubmitted ? (
                <RequiredDocsChecklist
                    title="Documentos pedidos"
                    documents={requiredDocuments}
                    proposalId={proposalId}
                    holderId={holderId}
                    canUpload={canUpload && !docsApproved}
                    canDelete={canDeleteDocuments && !docsApproved}
                    downloadUrl={
                        includeSharedInDownload
                            ? (requiredDocuments.some((d) => (d.files?.length || 0) > 0)
                                ? route('process.download-all', { proposalId, holder_id: holderId, include_shared: 1 })
                                : null)
                            : (hasDocuments ? route('process.download-all', { proposalId, holder_id: holderId }) : null)
                    }
                />
            ) : (canViewDocuments && docsHasToken) ? (
                <div className="border border-gray-200 rounded-xl p-4 mb-6 bg-gray-50 text-sm text-gray-700">
                    <h4 className="text-primary font-extrabold text-base sm:text-lg mb-2">Documentos pedidos</h4>
                    {docsReturnedAt ? (
                        <p>
                            <span className="font-semibold text-orange-700">↩️ Documentação devolvida ao cliente</span> em <strong>{docsReturnedAt}</strong>
                            {docsReturnedNote ? <> (nota: “{docsReturnedNote}”)</> : null}. Aguarda o reenvio — a checklist de validação reaparece quando o cliente voltar a submeter.
                        </p>
                    ) : (
                        <p>
                            <span className="font-semibold">⏳ A aguardar a submissão dos documentos pelo cliente.</span> A checklist de validação aparece assim que ele submeter.
                        </p>
                    )}
                </div>
            ) : null}

            {/* Outros documentos — anexos livres (não pertencem a um documento pedido). */}
            {canViewDocuments && (
            <div>
                <div className="flex items-center justify-between mb-4">
                    <h4 className="text-primary font-extrabold text-base sm:text-lg">Outros documentos</h4>
                    <div className="flex gap-2">
                        {/* "Descarregar todos" lives in the "Documentos pedidos"
                            header when the checklist is shown; for processes without
                            it (legacy / not-yet-submitted) it falls back here so the
                            button is never lost. */}
                        {!docsSubmitted && holderDocuments.length > 0 && (
                            <a
                                href={route('process.download-all', { proposalId, holder_id: holderId })}
                                download
                                title="Descarregar todos os documentos deste titular"
                                className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg text-xs font-medium bg-green-100 text-green-700 hover:bg-green-200 transition-colors"
                            >
                                Descarregar todos
                            </a>
                        )}
                        {/* Upload Folder (ZIP or Folder) */}
                        {canUpload && (
                            <div className="relative" ref={uploadMenuRef}>
                                <button
                                    type="button"
                                    onClick={() => !isProcessingZip && setShowUploadMenu(!showUploadMenu)}
                                    className={`inline-flex items-center gap-1 px-3 py-1.5 rounded-lg text-xs font-medium transition-colors ${isProcessingZip ? 'bg-gray-300 text-gray-500 cursor-not-allowed' : 'bg-blue-100 text-blue-700 hover:bg-blue-200 cursor-pointer'}`}
                                    disabled={isProcessingZip}
                                >
                                    Upload
                                    <svg className="w-3 h-3 ml-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M19 9l-7 7-7-7" /></svg>
                                </button>
                                {showUploadMenu && (
                                    <div className="absolute right-0 mt-1 w-48 bg-white rounded-lg shadow-lg border border-gray-200 z-50 py-1">
                                        <label className="flex items-center gap-2 px-3 py-2 text-xs text-gray-700 hover:bg-blue-50 cursor-pointer">
                                            <input
                                                ref={filesInputRef}
                                                type="file"
                                                className="hidden"
                                                accept="image/*,.pdf"
                                                multiple
                                                onChange={(e) => { setShowUploadMenu(false); handleFolderUpload(e, 'files'); }}
                                                disabled={isProcessingZip}
                                            />
                                            Selecionar Ficheiros
                                        </label>
                                        <label className="flex items-center gap-2 px-3 py-2 text-xs text-gray-700 hover:bg-blue-50 cursor-pointer">
                                            <input
                                                ref={folderInputRef}
                                                type="file"
                                                className="hidden"
                                                onChange={(e) => { setShowUploadMenu(false); handleFolderUpload(e, 'folder'); }}
                                                disabled={isProcessingZip}
                                                webkitdirectory=""
                                                directory=""
                                            />
                                            Selecionar Pasta
                                        </label>
                                        <label className="flex items-center gap-2 px-3 py-2 text-xs text-gray-700 hover:bg-blue-50 cursor-pointer">
                                            <input
                                                ref={zipInputRef}
                                                type="file"
                                                accept=".zip"
                                                className="hidden"
                                                onChange={(e) => { setShowUploadMenu(false); handleZipUpload(e); }}
                                                disabled={isProcessingZip}
                                            />
                                            Selecionar ZIP
                                        </label>
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                </div>
                <div className="flex flex-wrap gap-3 sm:gap-4 p-2">
                    {holderDocuments.map((doc) => (
                        <DocumentItem
                            key={doc.id}
                            document={doc}
                            onDelete={handleDocumentDelete}
                            isUploading={isUploading}
                            canDelete={canDeleteDocuments}
                        />
                    ))}
                    {canUpload && (
                        <DocumentItem
                            isAddNew={true}
                            onUpload={handleDocumentUpload}
                            isUploading={isUploading}
                        />
                    )}
                </div>
            </div>
            )}
            </div>

            <ZipProcessingModal
                isOpen={isProcessingZip}
                onClose={handleCancelZipProcessing}
                processingState={zipProcessingState}
            />
        </div>
    );
}

// Process Notes Card Component (Comment List)
function ProcessNotesCard({ proposalId, initialNotes = [], auth, canAdd = false, hasPartner = false }) {
    const [notes, setNotes] = useState(initialNotes || []);
    const [newNote, setNewNote] = useState("");
    const [isSaving, setIsSaving] = useState(false);
    const [collapsed, setCollapsed] = useState(false);
    // Atribuição da nota + canais de entrega do alerta.
    const [assign, setAssign] = useState({ consultor: false, cliente: false, parceiro: false });
    const [assignOpen, setAssignOpen] = useState(true);
    const [channels, setChannels] = useState({ email: false, site: false });
    const [channelsOpen, setChannelsOpen] = useState(true);

    // O "outro" interlocutor interno depende de quem escreve a nota: se o autor
    // é o Consultor, o destinatário interno é a Gestora de Crédito; se é a
    // Gestora/CEO, é o Consultor. O valor gravado mantém-se "consultor" (o slot
    // do interlocutor interno); só muda o rótulo e, no backend, o encaminhamento.
    const authorRoleNames = (auth?.user?.roles || []).map((r) => (typeof r === 'string' ? r : r?.name));
    const authorIsConsultant = authorRoleNames.includes('Consultant');
    const counterpartLabel = authorIsConsultant ? 'Gestora de Crédito' : 'Consultor';

    // Update notes when initialNotes changes (after reload)
    useEffect(() => {
        setNotes(initialNotes || []);
    }, [initialNotes]);

    // O canal "Site" (sino in-app) só faz sentido para destinatários com conta
    // na app — o Gestor(a) de Crédito (token "consultor"). Nem o cliente nem o
    // Parceiro de Negócio têm login (o parceiro é um contacto, não um
    // utilizador), por isso sem o Gestor(a) de Crédito na atribuição o Site é
    // desativado e desmarcado.
    const siteDisabled = !assign.consultor;
    useEffect(() => {
        if (siteDisabled) {
            setChannels((c) => (c.site ? { ...c, site: false } : c));
        }
    }, [siteDisabled]);

    // Sem Parceiro de Negócio associado ao processo não há para quem enviar —
    // a opção fica desativada e desmarcada.
    useEffect(() => {
        if (!hasPartner && assign.parceiro) {
            setAssign((a) => ({ ...a, parceiro: false }));
        }
    }, [hasPartner]);

    const resetForm = () => {
        setNewNote("");
        setAssign({ consultor: false, cliente: false, parceiro: false });
        setChannels({ email: false, site: false });
    };

    const assignedTo = () => {
        const tokens = [];
        if (assign.consultor) tokens.push("consultor");
        if (assign.cliente) tokens.push("cliente");
        if (assign.parceiro) tokens.push("parceiro");
        return tokens.length ? tokens.join(",") : null;
    };
    const selectedChannels = () => Object.entries(channels).filter(([, v]) => v).map(([k]) => k);

    const handleAddNote = async () => {
        if (!proposalId || !newNote.trim()) return;

        setIsSaving(true);
        try {
            await router.post(route('process.add-note', { id: proposalId }), {
                note: newNote,
                assigned_to: assignedTo(),
                delivery_channels: selectedChannels(),
            }, {
                preserveScroll: true,
                preserveState: false, // Reload the page data
                onSuccess: () => {
                    resetForm();
                    handleToast({ message: 'Nota adicionada', type: 'success' });
                },
                onError: (errors) => {
                    handleToast({
                        message: 'Não foi possível adicionar a nota',
                        description: Object.values(errors)[0] || 'Tente novamente.',
                        type: 'error',
                    });
                },
                onFinish: () => {
                    setIsSaving(false);
                }
            });
        } catch (error) {
            handleToast({
                message: 'Não foi possível adicionar a nota',
                description: 'Ocorreu um erro inesperado. Tente novamente.',
                type: 'error',
            });
            setIsSaving(false);
        }
    };

    const formatDatePt = (dateString) => {
        const date = new Date(dateString);
        const day = String(date.getDate()).padStart(2, '0');
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const year = date.getFullYear();
        const hours = String(date.getHours()).padStart(2, '0');
        const minutes = String(date.getMinutes()).padStart(2, '0');
        return `${day}/${month}/${year} às ${hours}h${minutes}`;
    };

    const CHANNEL_LABELS = { email: "Email", site: "Site" };
    const channelsSummary = (list) => (list && list.length ? list.map((c) => CHANNEL_LABELS[c] || c).join(", ") : null);
    // O slot "consultor" representa o interlocutor interno (#159 chat): se o
    // autor da nota é o Consultor (role_code "CO"), esse interlocutor é a
    // Gestora de Crédito; caso contrário, é o Consultor. "ambos" é o valor
    // legado (= consultor + cliente); notas novas guardam uma lista de tokens
    // separada por vírgulas (LF-242, que acrescenta "parceiro").
    const assignedLabel = (a, noteUser = null) => {
        if (!a) return null;
        const cp = noteUser?.role_code === "CO" ? "Gestora de Crédito" : "Consultor";
        const LABELS = { consultor: cp, cliente: "Cliente", parceiro: "Parceiro de Negócio" };
        const tokens = a === "ambos" ? ["consultor", "cliente"] : String(a).split(",");
        const labels = tokens.map((t) => LABELS[t?.trim()]).filter(Boolean);
        if (!labels.length) return null;
        // Lista em PT: "A", "A e B", "A, B e C" (sem "e" repetido).
        if (labels.length === 1) return labels[0];
        return `${labels.slice(0, -1).join(", ")} e ${labels[labels.length - 1]}`;
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
            {/* Header */}
            <div className="flex items-center justify-between mb-6">
                <h3 className="text-primary font-extrabold text-base sm:text-lg">Notas sobre o processo</h3>
                <div className="flex items-center gap-2">
                    <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent p-1" title={collapsed ? "Expandir" : "Recolher"}>
                        <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                    </button>
                </div>
            </div>

            {!collapsed && (
                <>
                    {/* Lista de notas */}
                    <div className="space-y-4 max-h-[400px] overflow-y-auto">
                        {notes.length === 0 ? (
                            <p className="text-gray-500 text-sm py-4">Ainda não há notas. Adiciona a primeira abaixo.</p>
                        ) : (
                            notes.map((note) => (
                                <div key={note.id}>
                                    <span className="block text-sm font-bold text-gray-900 mb-1">{note.user.role_label || note.user.name}</span>
                                    <div className="flex items-center gap-3">
                                        <div className="bg-accent text-black text-xs font-black w-11 h-11 rounded-full flex items-center justify-center flex-shrink-0">
                                            {note.user.role_code || (note.user.name?.[0] || "?").toUpperCase()}
                                        </div>
                                        <div className="flex-1 bg-gray-100 rounded-full px-4 py-2.5 text-sm text-gray-700 min-w-0">
                                            <span className="whitespace-pre-wrap break-words">{note.note}</span>
                                        </div>
                                        <span className="text-xs text-gray-500 whitespace-nowrap">{formatDatePt(note.created_at)}</span>
                                    </div>
                                    {(note.assigned_to || (note.delivery_channels && note.delivery_channels.length > 0)) && (
                                        <div className="ml-14 mt-1 text-[11px] text-gray-400">
                                            {assignedLabel(note.assigned_to, note.user) && <span>Para: {assignedLabel(note.assigned_to, note.user)}</span>}
                                            {channelsSummary(note.delivery_channels) && <span>{assignedLabel(note.assigned_to, note.user) ? " · " : ""}Via: {channelsSummary(note.delivery_channels)}</span>}
                                        </div>
                                    )}
                                </div>
                            ))
                        )}
                    </div>

                    {/* Nova nota */}
                    {canAdd && (
                        <div className="border-t border-gray-100 pt-5 mt-5 space-y-4">
                            <textarea
                                value={newNote}
                                onChange={(e) => setNewNote(e.target.value)}
                                rows={4}
                                placeholder="Insere aqui as tuas observações…"
                                className="w-full px-4 py-3 bg-gray-100 rounded-xl text-sm text-gray-700 placeholder-gray-400 min-h-[110px] resize-none border-0 focus:outline-none focus:ring-2 focus:ring-accent"
                            />

                            {/* Atribuição */}
                            <div>
                                <button type="button" onClick={() => setAssignOpen((v) => !v)} className="w-full flex items-center justify-between bg-gray-100 rounded-xl px-4 py-3 text-sm text-gray-600">
                                    <span>A quem queres atribuir esta nota?</span>
                                    <FaChevronDown className={`text-accent transition-transform ${assignOpen ? "rotate-180" : ""}`} />
                                </button>
                                {assignOpen && (
                                    <div className="bg-gray-100 rounded-xl px-4 py-3 mt-2 space-y-2.5">
                                        {/* #159: o slot "consultor" é o interlocutor interno
                                            e o rótulo depende de quem escreve — Gestora de
                                            Crédito (autor Consultor) ou Consultor (autor GC/CEO). */}
                                        <label className="flex items-center gap-2 text-sm text-gray-700 cursor-pointer">
                                            <input type="checkbox" checked={assign.consultor} onChange={(e) => setAssign((a) => ({ ...a, consultor: e.target.checked }))} className="w-5 h-5 rounded-md border-gray-300 text-accent focus:ring-accent" /> {counterpartLabel}
                                        </label>
                                        <label className="flex items-center gap-2 text-sm text-gray-700 cursor-pointer">
                                            <input type="checkbox" checked={assign.cliente} onChange={(e) => setAssign((a) => ({ ...a, cliente: e.target.checked }))} className="w-5 h-5 rounded-md border-gray-300 text-accent focus:ring-accent" /> Cliente
                                        </label>
                                        <label className={`flex items-center gap-2 text-sm ${hasPartner ? "text-gray-700 cursor-pointer" : "text-gray-400 cursor-not-allowed"}`} title={hasPartner ? undefined : "Associe um Parceiro de Negócio ao processo para o poder incluir."}>
                                            <input type="checkbox" disabled={!hasPartner} checked={hasPartner && assign.parceiro} onChange={(e) => setAssign((a) => ({ ...a, parceiro: e.target.checked }))} className="w-5 h-5 rounded-md border-gray-300 text-accent focus:ring-accent disabled:opacity-50" /> Parceiro de Negócio
                                        </label>
                                    </div>
                                )}
                            </div>

                            {/* Canais de entrega */}
                            <div>
                                <button type="button" onClick={() => setChannelsOpen((v) => !v)} className="w-full flex items-center justify-between bg-gray-100 rounded-xl px-4 py-3 text-sm text-gray-600 text-left gap-2">
                                    <span>Por que via queres que seja entregue um alerta desta nota?</span>
                                    <FaChevronDown className={`text-accent transition-transform flex-shrink-0 ${channelsOpen ? "rotate-180" : ""}`} />
                                </button>
                                {channelsOpen && (
                                    <div className="bg-gray-100 rounded-xl px-4 py-3 mt-2 space-y-2.5">
                                        {[["email", "Email"], ["site", `Site (apenas ${counterpartLabel.toLowerCase()})`]].map(([k, lbl]) => {
                                            const disabled = k === "site" && siteDisabled;
                                            return (
                                                <label key={k} className={`flex items-center gap-2 text-sm ${disabled ? "text-gray-400 cursor-not-allowed" : "text-gray-700 cursor-pointer"}`} title={disabled ? `O Site só se aplica ao interlocutor interno — inclui ${counterpartLabel} na atribuição para o ativar.` : undefined}>

                                                    <input type="checkbox" disabled={disabled} checked={disabled ? false : channels[k]} onChange={(e) => setChannels((c) => ({ ...c, [k]: e.target.checked }))} className="w-5 h-5 rounded-md border-gray-300 text-accent focus:ring-accent disabled:opacity-50" /> {lbl}
                                                </label>
                                            );
                                        })}
                                        <label className="flex items-center gap-2 text-sm text-gray-700 cursor-pointer">
                                            <input type="checkbox" checked={channels.email && (siteDisabled || channels.site)} onChange={(e) => setChannels({ email: e.target.checked, site: siteDisabled ? false : e.target.checked })} className="w-5 h-5 rounded-md border-gray-300 text-accent focus:ring-accent" /> Todos
                                        </label>
                                    </div>
                                )}
                            </div>

                            {/* Ações */}
                            <div className="flex justify-end gap-3">
                                <button type="button" onClick={resetForm} disabled={isSaving} className="bg-accent/80 text-white px-8 py-2.5 rounded-full text-sm font-bold hover:bg-accent disabled:opacity-50">Anular</button>
                                <button type="button" onClick={handleAddNote} disabled={!newNote.trim() || isSaving} className="bg-accent text-white px-8 py-2.5 rounded-full text-sm font-bold hover:bg-accent/90 disabled:opacity-50 inline-flex items-center gap-2">
                                    {isSaving ? (<><FaSpinner className="animate-spin" /> A guardar...</>) : "Adicionar Nota"}
                                </button>
                            </div>
                        </div>
                    )}
                </>
            )}
        </div>
    );
}

// ---- Simulation Map helpers (shared with the PDF generator) ----
const SIM_DEFAULT_BANKS = ["CGD", "BPI", "SANTANDER", "UCI", "CA", "BANKINTER"];

// Expense rows. kind:
//  - 'principal' → money, unchanged across views, NOT in Despesas Totais (Valor do crédito)
//  - 'duration'  → years, unchanged across views, NOT in Despesas Totais
//  - 'monthly'   → recurring money, ×12 (anual) / ×12×duração (final)
//  - 'onetime'   → one-off escritura cost (Outras Obrigações / Custos da operação):
//                  só aparece/conta na vista "1º Mês" (a escritura); zero nas restantes.
// A prestação (Mensalidade) não é paga no 1º mês (só começa depois da escritura).
const SIM_EXPENSE_ROWS = [
    { key: "valorAquisicao", label: "Valor de Aquisição", kind: "principal" },
    { key: "valorEmprestimo", label: "Valor do empréstimo", kind: "principal" },
    { key: "prestacao", label: "Mensalidade", kind: "monthly" },
    { key: "duracao", label: "Duração", kind: "duration" },
    { key: "seguroVida", label: "Seguro de Vida", kind: "monthly" },
    { key: "multirriscos", label: "Multirriscos", kind: "monthly" },
    { key: "outrasObrigacoes", label: "Custos Contratuais", kind: "onetime" },
    { key: "custosOperacao", label: "DPA (Documento particular autenticado)", kind: "onetime" },
];
const SIM_EXPENSE_KEYS = SIM_EXPENSE_ROWS.map(r => r.key);
// Despesas mensais recorrentes (mensalidade + seguros) e custos únicos da escritura.
const SIM_TOTAL_KEYS = SIM_EXPENSE_ROWS.filter(r => r.kind === "monthly").map(r => r.key);
const SIM_ONETIME_KEYS = SIM_EXPENSE_ROWS.filter(r => r.kind === "onetime").map(r => r.key);
const SIM_RATE_ROWS = [
    { key: "spread", label: "Spread" },
    { key: "euribor", label: "TAN" },
];
const SIM_VIEWS = [
    { key: "primeiroMes", label: "1º Mês", title: "Custos de escritura — a pagar no início do processo" },
    { key: "mensal", label: "Mensal", title: "Poupança Mensal" },
    { key: "anual", label: "Anual", title: "Poupança Anual" },
    { key: "final", label: "Até fim do empréstimo", title: "Poupança Até ao Fim do Empréstimo" },
];

// Linhas de despesa visíveis em cada vista:
//  - 1º mês  → esconde as recorrentes (Mensalidade / seguros); mostra valores, duração e os custos únicos
//  - período → mostra tudo (os custos únicos reaparecem, "uma vez, na escritura")
//  - mensal/anual → escondem os custos únicos da escritura
function simRowsForView(viewKey) {
    if (viewKey === "primeiroMes") return SIM_EXPENSE_ROWS.filter(r => r.kind !== "monthly");
    if (viewKey === "final") return SIM_EXPENSE_ROWS;
    return SIM_EXPENSE_ROWS.filter(r => r.kind !== "onetime");
}

// Parse a PT-formatted number ("1.234,56 €", "3", "3,5") into a float.
function simParseNum(v) {
    if (v == null || v === "") return 0;
    if (typeof v === "number") return v;
    let s = String(v).trim().replace(/[€\s]/g, "");
    if (s.includes(",") && s.includes(".")) {
        s = s.replace(/\./g, "").replace(",", ".");
    } else if (s.includes(",")) {
        s = s.replace(",", ".");
    }
    const n = parseFloat(s.replace(/[^0-9.\-]/g, ""));
    return isNaN(n) ? 0 : n;
}

function simFmtMoney(n) {
    return `${(Math.round(n * 100) / 100).toFixed(2).replace(".", ",")}€`;
}

// Append "%" to a rate, preserving whatever decimals the user typed.
function simFmtPct(v) {
    if (v == null) return "";
    const raw = String(v).replace(/%/g, "").trim();
    return raw === "" ? "" : `${raw}%`;
}

// Computed value of an expense cell for a given view (1º mês / mensal / anual / final).
function simCellValue(scenario, key, kind, bankIdx, view) {
    const base = simParseNum(scenario.expenses[key][bankIdx]);
    // Principal, duração e custos únicos da escritura não escalam com a vista
    // (o custo único é sempre o valor simples — uma vez, na escritura).
    if (kind === "principal" || kind === "duration" || kind === "onetime") return base;
    // Despesas mensais recorrentes (prestação + seguros):
    if (view === "anual") return base * 12;
    if (view === "final") return base * 12 * simParseNum(scenario.expenses.duracao[bankIdx]);
    return base; // mensal
}

// Total das despesas recorrentes, escalado conforme a vista.
function simRecurringTotal(scenario, bankIdx, view) {
    const num = (k) => simParseNum(scenario.expenses[k][bankIdx]);
    const recurring = SIM_TOTAL_KEYS.reduce((acc, k) => acc + num(k), 0);
    if (view === "anual") return recurring * 12;
    if (view === "final") return recurring * 12 * num("duracao");
    return recurring; // mensal
}

// Soma dos custos únicos da escritura (uma vez — nunca ×12/duração).
function simOnetimeTotal(scenario, bankIdx) {
    return SIM_ONETIME_KEYS.reduce((acc, k) => acc + simParseNum(scenario.expenses[k][bankIdx]), 0);
}

// "Grand total" de uma vista (quando é preciso um único número):
//  - 1º mês  → só custos de escritura
//  - período → recorrentes (período completo) + custos de escritura
//  - mensal/anual → só recorrentes
function simTotalValue(scenario, bankIdx, view) {
    if (view === "primeiroMes") return simOnetimeTotal(scenario, bankIdx);
    if (view === "final") return simRecurringTotal(scenario, bankIdx, "final") + simOnetimeTotal(scenario, bankIdx);
    return simRecurringTotal(scenario, bankIdx, view);
}

// Build a fully-computed, string-formatted table for one view (used by the PDF).
function simBuildView(scenario, viewKey) {
    const view = SIM_VIEWS.find(v => v.key === viewKey) || SIM_VIEWS[0];
    const rows = simRowsForView(viewKey);
    const expenseRows = rows.map(row => ({
        label: viewKey === "final" && row.kind === "onetime"
            ? `${row.label} (uma vez, na escritura)`
            : row.label,
        values: scenario.banks.map((_, i) => {
            const val = simCellValue(scenario, row.key, row.kind, i, viewKey);
            return row.kind === "duration" ? (val ? String(val) : "") : simFmtMoney(val);
        }),
    }));
    // Total(s). No "período completo" a decomposição vem em 3 linhas.
    const totalRows = viewKey === "final"
        ? [
            { label: "Despesas recorrentes (período completo)", values: scenario.banks.map((_, i) => simFmtMoney(simRecurringTotal(scenario, i, "final"))), highlight: false },
            { label: "Custos de escritura (uma vez)", values: scenario.banks.map((_, i) => simFmtMoney(simOnetimeTotal(scenario, i))), highlight: false },
            { label: "Custo total da operação", values: scenario.banks.map((_, i) => simFmtMoney(simTotalValue(scenario, i, "final"))), highlight: true },
        ]
        : [
            { label: "Despesas Totais", values: scenario.banks.map((_, i) => simFmtMoney(simTotalValue(scenario, i, viewKey))), highlight: true },
        ];
    // Backward-compat: totalRow = grand-total values (última linha).
    const totalRow = totalRows[totalRows.length - 1].values;
    const rateRows = SIM_RATE_ROWS.map(row => ({
        label: row.label,
        values: scenario.banks.map((_, i) => scenario.rates[row.key][i] || ""),
    }));
    return { title: view.title, banks: scenario.banks, expenseRows, totalRows, totalRow, rateRows };
}

// Map a backend scenario (simulationScenarios prop) into editor state shape.
function simScenarioFromBackend(sc, capital, acquisition = "") {
    const banks = (sc.banks || []).map(b => b.bank_name);
    const col = (getter) => banks.map((_, i) => getter(sc.banks[i]) || "");
    const acqFmt = acquisition ? simFmtMoney(simParseNum(acquisition)) : "";
    return {
        name: sc.name || "",
        banks,
        expenses: {
            // "Valor de Aquisição" por banco — pré-preenchido com o valor submetido
            // no processo, editável pela GC.
            valorAquisicao: col(b => (b.valor_aquisicao ?? acqFmt)),
            // "Valor do empréstimo" por banco — guardado na coluna loan_amount de
            // cada linha (pode diferir entre bancos: propostas de empréstimo diferentes).
            valorEmprestimo: col(b => (b.loan_amount ?? (sc.loan_amount || capital))),
            prestacao: col(b => b.prestacao),
            duracao: col(b => b.duracao),
            seguroVida: col(b => b.seguro_vida),
            multirriscos: col(b => b.multirriscos),
            outrasObrigacoes: col(b => b.outras_obrigacoes),
            custosOperacao: col(b => b.custos_operacao),
        },
        rates: {
            spread: col(b => b.spread),
            euribor: col(b => b.euribor),
        },
    };
}

function simBlankScenario(indexForName, capital, isTransfer = false, acquisition = "") {
    const cap = capital ? simFmtMoney(simParseNum(capital)) : "";
    const acq = acquisition ? simFmtMoney(simParseNum(acquisition)) : "";
    // Transferência: 1ª coluna "ATUAL" (situação atual do empréstimo do cliente)
    // + os bancos-opção para onde ele pode transferir.
    const banks = isTransfer ? ["ATUAL", ...SIM_DEFAULT_BANKS] : [...SIM_DEFAULT_BANKS];
    const n = banks.length;
    return {
        name: `Cenário ${indexForName + 1}`,
        banks,
        expenses: {
            valorAquisicao: Array(n).fill(acq),
            valorEmprestimo: Array(n).fill(cap),
            prestacao: Array(n).fill(""),
            duracao: Array(n).fill(""),
            seguroVida: Array(n).fill(""),
            multirriscos: Array(n).fill(""),
            outrasObrigacoes: Array(n).fill(""),
            custosOperacao: Array(n).fill(""),
        },
        rates: { spread: Array(n).fill(""), euribor: Array(n).fill("") },
    };
}

// Simulation Map Card Component
function SimulationMapCard({ processId, proposalId, initialScenarios = [], canEdit = false, defaultLoanCapital = "", financingType = "", defaultAcquisition = "", onRegisterPdf = null }) {
    // Multiopções (cenários) + coluna "ATUAL" só nas Transferências: o cliente já
    // tem um empréstimo e quer comparar a situação atual com as opções de mudança.
    const isTransfer = financingType === 'Transferência';
    const [isSaving, setIsSaving] = useState(false);
    const [collapsed, setCollapsed] = useState(false);
    const [view, setView] = useState("primeiroMes");
    const [activeIdx, setActiveIdx] = useState(0);

    const buildScenarios = (scen, capital, acquisition) => {
        if (scen && scen.length > 0) return scen.map(s => simScenarioFromBackend(s, capital, acquisition));
        return [simBlankScenario(0, capital, isTransfer, acquisition)];
    };

    const [scenarios, setScenarios] = useState(() => buildScenarios(initialScenarios, defaultLoanCapital, defaultAcquisition));

    // Reload from backend when props change (after save / navigation).
    useEffect(() => {
        setScenarios(buildScenarios(initialScenarios, defaultLoanCapital, defaultAcquisition));
        setActiveIdx(0);
    }, [initialScenarios, defaultLoanCapital, defaultAcquisition]);

    const activeScenario = scenarios[activeIdx] || scenarios[0];
    const banks = activeScenario.banks;
    const editableInputs = canEdit && view === "mensal";
    // Linhas visíveis dependem da vista (1º mês esconde recorrentes; mensal/anual
    // escondem os custos únicos; período mostra tudo). Os custos únicos editam-se
    // na aba "1º Mês"; as restantes linhas editam-se no "Mensal".
    const visibleExpenseRows = simRowsForView(view);
    const rowEditable = (expense) =>
        canEdit && (expense.kind === "onetime" ? view === "primeiroMes" : view === "mensal");

    // Mutate the active scenario immutably (data is tiny — clone is cheap).
    const setActive = (mutator) => {
        setScenarios(prev => prev.map((s, i) => {
            if (i !== activeIdx) return s;
            const clone = JSON.parse(JSON.stringify(s));
            mutator(clone);
            return clone;
        }));
    };

    const handleBankNameChange = (index, value) => {
        setActive(s => { s.banks[index] = value.toUpperCase(); });
    };

    const handleAddBank = () => {
        setActive(s => {
            s.banks.push("");
            for (const key in s.expenses) s.expenses[key].push("");
            for (const key in s.rates) s.rates[key].push("");
        });
    };

    const handleRemoveBank = (index) => {
        if (banks.length <= 1) return;
        setActive(s => {
            s.banks.splice(index, 1);
            for (const key in s.expenses) s.expenses[key].splice(index, 1);
            for (const key in s.rates) s.rates[key].splice(index, 1);
        });
    };

    const handleAddScenario = () => {
        setScenarios(prev => {
            const next = [...prev, simBlankScenario(prev.length, defaultLoanCapital, isTransfer, defaultAcquisition)];
            setActiveIdx(next.length - 1);
            return next;
        });
    };

    const handleRemoveScenario = (index) => {
        if (scenarios.length <= 1) return;
        setScenarios(prev => prev.filter((_, i) => i !== index));
        setActiveIdx(prev => (index <= prev && prev > 0 ? prev - 1 : prev));
    };

    const handleSave = async () => {
        if (!proposalId) return;

        setIsSaving(true);
        try {
            const scenariosData = scenarios.map(s => ({
                name: s.name || null,
                banks: s.banks.map((bankName, index) => ({
                    name: bankName,
                    // Valor do empréstimo por banco (guardado na coluna loan_amount).
                    loan_amount: s.expenses.valorEmprestimo[index] || "",
                    expenses: {
                        valorAquisicao: s.expenses.valorAquisicao[index] || "",
                        valorEmprestimo: s.expenses.valorEmprestimo[index] || "",
                        prestacao: s.expenses.prestacao[index] || "",
                        duracao: s.expenses.duracao[index] || "",
                        seguroVida: s.expenses.seguroVida[index] || "",
                        multirriscos: s.expenses.multirriscos[index] || "",
                        outrasObrigacoes: s.expenses.outrasObrigacoes[index] || "",
                        custosOperacao: s.expenses.custosOperacao[index] || "",
                        despesasTotais: simFmtMoney(simTotalValue(s, index, "mensal")),
                    },
                    rates: {
                        spread: s.rates.spread[index] || "",
                        euribor: s.rates.euribor[index] || "",
                    },
                })),
            }));

            await router.patch(route('process.update-simulation-map', { id: proposalId }), {
                scenarios: scenariosData
            }, {
                preserveScroll: true,
                onSuccess: () => {
                    handleToast({ message: 'Mapa de simulação guardado', type: 'success' });
                },
                onError: (errors) => {
                    handleToast({
                        message: 'Não foi possível guardar o mapa de simulação',
                        description: Object.values(errors)[0] || 'Tente novamente.',
                        type: 'error',
                    });
                },
                onFinish: () => {
                    setIsSaving(false);
                }
            });
        } catch (error) {
            handleToast({
                message: 'Não foi possível guardar o mapa de simulação',
                description: 'Ocorreu um erro inesperado. Tente novamente.',
                type: 'error',
            });
            setIsSaving(false);
        }
    };

    // No PDF a ordem é diferente do ecrã: Mensal primeiro, depois 1º Mês, Anual e Período.
    const SIM_PDF_VIEW_ORDER = ["mensal", "primeiroMes", "anual", "final"];
    // Use the PDF generator hook — one PDF per scenario, with the 3 views.
    const { handleDownloadPdf, getPdfBlob, isGenerating } = useSimulationMapPdfGenerator({
        processId,
        scenarioName: activeScenario.name,
        views: SIM_PDF_VIEW_ORDER.map(key => simBuildView(activeScenario, key)),
    });

    // Expõe ao componente-pai a função que gera o PDF do mapa (Blob), para o
    // relatório ao cliente o poder anexar. Reregista a cada render para usar
    // sempre o estado atual (cenário/edições).
    useEffect(() => {
        if (onRegisterPdf) onRegisterPdf(getPdfBlob);
    });

    const gridStyle = { gridTemplateColumns: `1fr repeat(${banks.length}, 1fr)` };

    return (
        <div className="p-4 sm:p-6">
            {/* Title */}
            <div className="flex justify-between items-center mb-4">
                <h3 className="text-primary font-extrabold text-base sm:text-lg">
                    Mapa de simulações
                </h3>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>

            <div className={collapsed ? 'hidden' : ''}>
            {/* Scenario tabs ("multiopções") — só em Transferência */}
            {isTransfer && (
            <div className="flex flex-wrap items-center gap-2 mb-4">
                {scenarios.map((sc, idx) => (
                    <div
                        key={idx}
                        className={`flex items-center gap-1 rounded-lg px-3 py-1.5 text-xs sm:text-sm font-medium cursor-pointer transition-colors ${
                            idx === activeIdx ? 'bg-primary text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200'
                        }`}
                        onClick={() => setActiveIdx(idx)}
                    >
                        <span>{sc.name || `Cenário ${idx + 1}`}</span>
                        {canEdit && scenarios.length > 1 && (
                            <button
                                onClick={(e) => { e.stopPropagation(); handleRemoveScenario(idx); }}
                                title="Remover cenário"
                                className={`text-base font-bold leading-none ${idx === activeIdx ? 'text-white/80 hover:text-white' : 'text-red-400 hover:text-red-600'}`}
                            >
                                ×
                            </button>
                        )}
                    </div>
                ))}
                {canEdit && (
                    <button
                        onClick={handleAddScenario}
                        className="rounded-lg px-3 py-1.5 text-xs sm:text-sm font-medium bg-gray-100 text-gray-700 hover:bg-gray-200 transition-colors"
                    >
                        + Cenário
                    </button>
                )}
            </div>
            )}

            {/* Header: nome do cenário (só Transferência) + seletor de vista.
                O valor do empréstimo passou a ser editável por banco (linha na tabela). */}
            <div className="flex flex-wrap items-center gap-3 mb-6">
                {isTransfer && canEdit && (
                    <input
                        type="text"
                        value={activeScenario.name}
                        onChange={(e) => setActive(s => { s.name = e.target.value; })}
                        placeholder="Nome do cenário"
                        className="rounded-lg px-3 py-2 text-xs sm:text-sm text-gray-700 bg-gray-100 border-none focus:outline-none focus:ring-2 focus:ring-primary w-40"
                    />
                )}
                <div className="flex items-center gap-1 ml-auto bg-gray-100 rounded-lg p-1">
                    {SIM_VIEWS.map(v => (
                        <button
                            key={v.key}
                            onClick={() => setView(v.key)}
                            className={`rounded-md px-3 py-1 text-[10px] sm:text-xs font-medium transition-colors ${
                                view === v.key ? 'bg-primary text-white' : 'text-gray-600 hover:text-gray-900'
                            }`}
                        >
                            {v.label}
                        </button>
                    ))}
                </div>
            </div>
            {view !== 'mensal' && (
                <p className="text-[10px] sm:text-xs text-gray-400 mb-3 -mt-3">
                    Valores calculados automaticamente a partir da vista Mensal. Para editar, muda para “Mensal”.
                </p>
            )}

            {/* Expenses Table */}
            <div className="mb-6 overflow-x-auto -mx-4 sm:-mx-6 px-4 sm:px-6">
                <div className="min-w-[600px] sm:min-w-full">
                    {/* Table Header */}
                    <div className="grid gap-2 sm:gap-3 lg:gap-4 mb-3 pt-1" style={gridStyle}>
                        <div className="text-xs sm:text-sm md:text-base font-bold text-gray-700 flex items-center">Bancos</div>
                        {banks.map((bank, index) => (
                            <div key={index} className="flex items-center justify-center">
                                {canEdit ? (
                                    <div className="flex items-center gap-1 w-full">
                                        <input
                                            type="text"
                                            value={bank}
                                            onChange={(e) => handleBankNameChange(index, e.target.value)}
                                            className="rounded-lg px-2 py-1 text-[10px] sm:text-xs md:text-sm font-medium text-gray-700 bg-gray-100 border-none focus:outline-none focus:ring-2 focus:ring-primary w-full text-center"
                                            placeholder="Banco"
                                        />
                                        {banks.length > 1 && (
                                            <button
                                                onClick={() => handleRemoveBank(index)}
                                                title="Remover banco"
                                                className="text-red-400 hover:text-red-600 text-base font-bold leading-none flex-shrink-0"
                                            >
                                                ×
                                            </button>
                                        )}
                                    </div>
                                ) : (
                                    <span className="text-[10px] sm:text-xs md:text-sm font-medium text-gray-700 text-center">
                                        {bank}
                                    </span>
                                )}
                            </div>
                        ))}
                    </div>

                    {/* Expense Rows */}
                    {visibleExpenseRows.map((expense) => (
                        <div key={expense.key} className="grid gap-2 sm:gap-3 lg:gap-4 mb-2" style={gridStyle}>
                            <div className="text-[10px] sm:text-xs md:text-sm font-medium text-gray-700 flex items-center flex-wrap">
                                {expense.label}
                                {view === "final" && expense.kind === "onetime" && (
                                    <span className="text-[9px] sm:text-[10px] text-gray-400 ml-1">(uma vez, na escritura)</span>
                                )}
                            </div>
                            {banks.map((bank, bankIndex) => (
                                rowEditable(expense) ? (
                                    <input
                                        key={bankIndex}
                                        type="text"
                                        value={activeScenario.expenses[expense.key][bankIndex]}
                                        onChange={(e) => setActive(s => { s.expenses[expense.key][bankIndex] = e.target.value; })}
                                        onBlur={expense.kind === 'duration' ? undefined : () => setActive(s => {
                                            const v = s.expenses[expense.key][bankIndex];
                                            if (v !== '' && v != null) s.expenses[expense.key][bankIndex] = simFmtMoney(simParseNum(v));
                                        })}
                                        className="rounded-lg px-2 sm:px-3 py-1.5 sm:py-2 text-[10px] sm:text-xs md:text-sm text-gray-700 border-none focus:outline-none focus:ring-2 focus:ring-primary w-full bg-gray-100"
                                    />
                                ) : (
                                    <div
                                        key={bankIndex}
                                        className="rounded-lg px-2 sm:px-3 py-1.5 sm:py-2 text-[10px] sm:text-xs md:text-sm text-gray-700 w-full bg-gray-200 min-h-[30px] sm:min-h-[36px] flex items-center"
                                    >
                                        {expense.kind === 'duration'
                                            ? (activeScenario.expenses.duracao[bankIndex] || '')
                                            : simFmtMoney(simCellValue(activeScenario, expense.key, expense.kind, bankIndex, view))}
                                    </div>
                                )
                            ))}
                        </div>
                    ))}

                    {/* Totais. No "período completo" a decomposição vem em 3 linhas:
                        recorrentes + custos de escritura (uma vez) = custo total da operação. */}
                    {view === "final" ? (
                        <>
                            <div className="grid gap-2 sm:gap-3 lg:gap-4 mt-4" style={gridStyle}>
                                <div className="text-[10px] sm:text-xs md:text-sm font-semibold text-gray-600 flex items-center">
                                    Despesas recorrentes (período completo)
                                </div>
                                {banks.map((bank, bankIndex) => (
                                    <div key={bankIndex} className="rounded-lg px-2 sm:px-3 lg:px-4 py-2 sm:py-3 text-[10px] sm:text-xs md:text-sm font-semibold text-center flex items-center justify-center min-h-[32px] sm:min-h-[40px] w-full bg-gray-200 text-gray-800">
                                        {simFmtMoney(simRecurringTotal(activeScenario, bankIndex, "final"))}
                                    </div>
                                ))}
                            </div>
                            <div className="grid gap-2 sm:gap-3 lg:gap-4 mt-2" style={gridStyle}>
                                <div className="text-[10px] sm:text-xs md:text-sm font-semibold text-gray-600 flex items-center">
                                    Custos de escritura (uma vez)
                                </div>
                                {banks.map((bank, bankIndex) => (
                                    <div key={bankIndex} className="rounded-lg px-2 sm:px-3 lg:px-4 py-2 sm:py-3 text-[10px] sm:text-xs md:text-sm font-semibold text-center flex items-center justify-center min-h-[32px] sm:min-h-[40px] w-full bg-gray-200 text-gray-800">
                                        {simFmtMoney(simOnetimeTotal(activeScenario, bankIndex))}
                                    </div>
                                ))}
                            </div>
                            <div className="grid gap-2 sm:gap-3 lg:gap-4 mt-2" style={gridStyle}>
                                <div className="text-[10px] sm:text-xs md:text-sm font-bold text-gray-700 flex items-center">
                                    Custo total da operação
                                </div>
                                {banks.map((bank, bankIndex) => (
                                    <div key={bankIndex} className="rounded-lg px-2 sm:px-3 lg:px-4 py-2 sm:py-3 lg:py-4 text-[10px] sm:text-xs md:text-sm font-bold text-center flex items-center justify-center min-h-[36px] sm:min-h-[44px] md:min-h-[48px] w-full bg-accent text-black">
                                        {simFmtMoney(simTotalValue(activeScenario, bankIndex, "final"))}
                                    </div>
                                ))}
                            </div>
                        </>
                    ) : (
                        <div className="grid gap-2 sm:gap-3 lg:gap-4 mt-4" style={gridStyle}>
                            <div className="text-[10px] sm:text-xs md:text-sm font-bold text-gray-700 flex items-center">
                                Despesas Totais
                            </div>
                            {banks.map((bank, bankIndex) => (
                                <div
                                    key={bankIndex}
                                    className="rounded-lg px-2 sm:px-3 lg:px-4 py-2 sm:py-3 lg:py-4 text-[10px] sm:text-xs md:text-sm font-bold text-center flex items-center justify-center min-h-[36px] sm:min-h-[44px] md:min-h-[48px] w-full bg-accent text-black"
                                >
                                    {simFmtMoney(simTotalValue(activeScenario, bankIndex, view))}
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            </div>

            {/* Rates Table */}
            <div className="mb-6 overflow-x-auto -mx-4 sm:-mx-6 px-4 sm:px-6">
                <div className="min-w-[600px] sm:min-w-full">
                    {SIM_RATE_ROWS.map((rate) => (
                        <div key={rate.key} className="grid gap-2 sm:gap-3 lg:gap-4 mb-2" style={gridStyle}>
                            <div className="text-[10px] sm:text-xs md:text-sm font-medium text-gray-700 flex items-center">
                                {rate.label}
                            </div>
                            {banks.map((bank, bankIndex) => (
                                editableInputs ? (
                                    <input
                                        key={bankIndex}
                                        type="text"
                                        value={activeScenario.rates[rate.key][bankIndex]}
                                        onChange={(e) => setActive(s => { s.rates[rate.key][bankIndex] = e.target.value; })}
                                        onBlur={() => setActive(s => { s.rates[rate.key][bankIndex] = simFmtPct(s.rates[rate.key][bankIndex]); })}
                                        className="rounded-lg px-2 sm:px-3 py-1.5 sm:py-2 text-[10px] sm:text-xs md:text-sm text-gray-700 border-none focus:outline-none focus:ring-2 focus:ring-primary w-full bg-gray-100"
                                    />
                                ) : (
                                    <div
                                        key={bankIndex}
                                        className="rounded-lg px-2 sm:px-3 py-1.5 sm:py-2 text-[10px] sm:text-xs md:text-sm text-gray-700 w-full bg-gray-200 min-h-[30px] sm:min-h-[36px] flex items-center"
                                    >
                                        {activeScenario.rates[rate.key][bankIndex] || ''}
                                    </div>
                                )
                            ))}
                        </div>
                    ))}
                </div>
            </div>

            {/* Action Buttons */}
            <div className="flex flex-wrap gap-3">
                {canEdit && (
                    <button
                        onClick={handleAddBank}
                        className="bg-gray-100 text-gray-700 px-4 py-2 rounded-lg text-sm font-medium hover:bg-gray-200 transition-colors"
                    >
                        + Adicionar banco
                    </button>
                )}
                {canEdit && proposalId && (
                    <button
                        onClick={handleSave}
                        disabled={isSaving}
                        className="bg-accent text-black px-6 py-2 rounded-lg text-sm font-medium hover:bg-accent/90 transition-colors disabled:opacity-50 disabled:cursor-not-allowed flex items-center gap-2"
                    >
                        {isSaving ? (
                            <>
                                <FaSpinner className="animate-spin" />
                                A guardar...
                            </>
                        ) : (
                            "Guardar"
                        )}
                    </button>
                )}
                <button
                    onClick={handleDownloadPdf}
                    disabled={isGenerating}
                    className="bg-primary text-white px-6 py-2 rounded-lg text-sm font-medium hover:bg-primary/90 transition-colors disabled:opacity-50 disabled:cursor-not-allowed flex items-center gap-2"
                >
                    {isGenerating ? (
                        <>
                            <FaSpinner className="animate-spin" />
                            A gerar PDF...
                        </>
                    ) : (
                        "Faz Download do PDF"
                    )}
                </button>
            </div>
            </div>
        </div>
    );
}

// Details Card Component
const FINANCING_TYPES = ['Financiamento a 100%', 'Nova Aquisição', 'Transferência', 'Crédito Pessoal'];

function DetailsCard({ details, onEdit, proposalId, canEdit = false, canEditAcquisition = false, docsRequest = {}, typeChangeHistory = [], currentStage = null }) {
    const [isEditing, setIsEditing] = useState(false);
    const [isSaving, setIsSaving] = useState(false);
    const [collapsed, setCollapsed] = useState(false);
    const [resendModalOpen, setResendModalOpen] = useState(false);
    const [isResending, setIsResending] = useState(false);
    const [historyExpanded, setHistoryExpanded] = useState(false);
    // The financing type as it was BEFORE this save — captured so the resend
    // history note records the real previous value (Inertia refreshes props on
    // save success, so `details.financingType` is already the new value by the
    // time the modal's resend fires).
    const [prevTypeForResend, setPrevTypeForResend] = useState("");
    const [formData, setFormData] = useState({
        financingType: details.financingType || "",
        notes: details.notes || "",
        downPayment: details.downPayment ? details.downPayment.replace('€', '').trim() : "",
        loanCapital: details.loanCapital ? details.loanCapital.replace('€', '').trim() : "",
        acquisitionValue: details.acquisitionValue ? details.acquisitionValue.replace('€', '').trim() : ""
    });

    // Whether the client had already submitted (or had docs approved) for the
    // previous type — drives the reinforced modal copy and the reopen behaviour.
    const docsAlreadySubmitted = !!(docsRequest?.submitted_at_formatted || docsRequest?.approved_at_formatted);

    // Legacy process in the docs phase but without the online docs-request system
    // (no token). Here a type change can't auto-resend — staff must contact the
    // client manually. We surface a note while editing so it's not a surprise.
    const isLegacyDocsNoResend = currentStage === 'Documentos requisitados' && !docsRequest?.has_token;

    const handleEdit = () => {
        setIsEditing(true);
    };

    // Format numbers to max 2 decimal places (shared by save and revert).
    const formatToTwoDecimals = (value) => {
        if (!value) return null;
        const num = parseFloat(value.toString().replace(/\s/g, '').replace(',', '.'));
        if (isNaN(num)) return null;
        return Math.round(num * 100) / 100;
    };

    // Confirm: reopen + resend the documents request with the new type's list.
    const handleResendForTypeChange = () => {
        if (!proposalId) return;
        setIsResending(true);
        router.post(route('process.docs-request.resend-type-change', { proposalId }), {
            old_financing_type: prevTypeForResend,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setResendModalOpen(false);
                handleToast({ message: 'Pedido de documentos reenviado ao cliente.', type: 'success' });
            },
            onError: (errors) => {
                const firstError = Object.values(errors)[0];
                handleToast({
                    type: 'error',
                    message: 'Não foi possível reenviar',
                    description: firstError || 'Tente novamente.',
                });
            },
            onFinish: () => setIsResending(false),
        });
    };

    // Cancel: revert ONLY the financing_type to its previous value, so the
    // change is never left half-done (type changed but client not re-notified).
    // Either we change the type AND resend, or nothing changes at all.
    const handleCancelTypeChange = () => {
        // No previous type to revert to (legacy/first-time) — just close; keeping
        // the new type is correct since a type is mandatory anyway.
        if (!proposalId || !prevTypeForResend) {
            setResendModalOpen(false);
            return;
        }
        setIsResending(true);
        router.patch(route('process.update-funding-details', { id: proposalId }), {
            financing_type: prevTypeForResend,
            notes: formData.notes,
            down_payment: formatToTwoDecimals(formData.downPayment),
            loan_capital: formatToTwoDecimals(formData.loanCapital),
            acquisition_value: formatToTwoDecimals(formData.acquisitionValue),
            log_type_change: false, // a revert/cancel is never logged
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setResendModalOpen(false);
                setFormData((f) => ({ ...f, financingType: prevTypeForResend }));
                handleToast({ message: 'Alteração do tipo cancelada', type: 'success' });
            },
            onError: () => {
                handleToast({ type: 'error', message: 'Não foi possível cancelar a alteração do tipo' });
            },
            onFinish: () => setIsResending(false),
        });
    };

    const handleSave = async () => {
        if (!proposalId) return;

        // Financing type is mandatory — there must always be a type so the
        // documents request targets the correct list.
        if (!formData.financingType) {
            handleToast({
                type: 'error',
                message: 'Tipo de financiamento obrigatório',
                description: 'Selecione um tipo de financiamento antes de guardar.',
            });
            return;
        }

        setIsSaving(true);
        // Capture the previous type before the save refreshes the props.
        const previousType = details.financingType || "";
        const typeChanged = previousType !== (formData.financingType || "");
        const willPromptResend = typeChanged && docsRequest?.has_token && docsRequest?.rgpd_accepted;
        try {
            await router.patch(route('process.update-funding-details', { id: proposalId }), {
                financing_type: formData.financingType,
                notes: formData.notes,
                down_payment: formatToTwoDecimals(formData.downPayment),
                loan_capital: formatToTwoDecimals(formData.loanCapital),
                acquisition_value: formatToTwoDecimals(formData.acquisitionValue),
                // Log the change now only if it's final (no resend modal will follow,
                // which would log its own entry).
                log_type_change: typeChanged && !willPromptResend,
            }, {
                preserveScroll: true,
                onSuccess: () => {
                    setIsEditing(false);
                    handleToast({ message: 'Detalhes guardados', type: 'success' });
                    // Only prompt to resend when the documents request already
                    // went out AND RGPD is currently accepted by all holders.
                    // Before acceptance (or if consent was withdrawn) we never
                    // resend/advance — the correct list is sent automatically
                    // when the client (re)accepts RGPD, reading the current type.
                    if (willPromptResend) {
                        setPrevTypeForResend(previousType);
                        setResendModalOpen(true);
                    }
                },
                onError: (errors) => {
                    const firstError = Object.values(errors)[0];
                    handleToast({
                        type: 'error',
                        message: 'Não foi possível guardar',
                        description: firstError || 'Verifique os dados introduzidos e tente novamente.',
                    });
                },
                onFinish: () => {
                    setIsSaving(false);
                }
            });
        } catch (error) {
            handleToast({
                type: 'error',
                message: 'Não foi possível guardar',
                description: 'Ocorreu um erro inesperado. Tente novamente.',
            });
            setIsSaving(false);
        }
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below relative">
            <div className="flex justify-between items-center mb-6">
                <h3 className="text-primary font-extrabold text-base sm:text-lg">Detalhes</h3>
                <div className="flex items-center gap-2">
                    {canEdit && (
                        <button
                            onClick={isEditing ? handleSave : handleEdit}
                            disabled={isSaving}
                            className="bg-accent text-black px-4 py-2 rounded-lg text-sm font-medium hover:bg-accent/90 transition-colors disabled:opacity-50"
                        >
                            {isSaving ? "A guardar..." : (isEditing ? "Guardar" : "Editar")}
                        </button>
                    )}
                    <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent p-1" title={collapsed ? "Expandir" : "Recolher"}>
                        <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                    </button>
                </div>
            </div>

            <div className={`space-y-4 ${collapsed ? 'hidden' : ''}`}>
                <div>
                    <label className="block text-sm font-bold text-gray-700 mb-2">
                        Tipo de Financiamento
                    </label>
                    {isEditing && (
                        <select
                            value={formData.financingType}
                            onChange={(e) => setFormData({ ...formData, financingType: e.target.value })}
                            required
                            className="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary bg-white"
                        >
                            <option value="" disabled>Selecione o tipo de financiamento</option>
                            {FINANCING_TYPES.map((t) => (
                                <option key={t} value={t}>{t}</option>
                            ))}
                        </select>
                    )}
                    {isEditing && isLegacyDocsNoResend && (
                        <p className="mt-2 text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-md px-3 py-2">
                            ⚠️ Processo anterior ao pedido de documentos online. Ao alterar o tipo, o pedido
                            de documentos <strong>não é reenviado automaticamente</strong> — contacte o cliente
                            para atualizar a documentação.
                        </p>
                    )}
                    {!isEditing && (
                        <div className="w-full px-4 py-2 bg-gray-100 rounded-lg text-gray-700 min-h-[38px] flex items-center">
                            {details.financingType || '\u00A0'}
                        </div>
                    )}
                </div>

                <div>
                    <label className="block text-sm font-bold text-gray-700 mb-2">
                        Notas sobre o processo
                    </label>
                    {isEditing ? (
                        <textarea
                            value={formData.notes}
                            onChange={(e) => setFormData({ ...formData, notes: e.target.value })}
                            rows={4}
                            className="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-primary"
                        />
                    ) : (
                        <div className="w-full px-4 py-2 bg-gray-100 rounded-lg text-gray-700 min-h-[100px] flex items-start">
                            {details.notes || '\u00A0'}
                        </div>
                    )}
                </div>

                <div className="mb-4">
                    <label className="block text-sm font-bold text-gray-700 mb-2">
                        Valor de Aquisição
                    </label>
                    {isEditing && canEditAcquisition ? (
                        <input
                            type="number"
                            step="0.01"
                            min="0"
                            value={formData.acquisitionValue}
                            onChange={(e) => {
                                let value = e.target.value;
                                if (value.includes('.')) {
                                    const parts = value.split('.');
                                    if (parts[1] && parts[1].length > 2) {
                                        value = parts[0] + '.' + parts[1].substring(0, 2);
                                    }
                                }
                                setFormData({ ...formData, acquisitionValue: value });
                            }}
                            className="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-accent"
                        />
                    ) : (
                        <div className="w-full px-4 py-2 bg-gray-100 rounded-lg text-gray-700 min-h-[38px] flex items-center">
                            {details.acquisitionValue || ' '}
                        </div>
                    )}
                    {isEditing && !canEditAcquisition && (
                        <p className="text-xs text-gray-400 mt-1">Só editável pela Gestão de Crédito.</p>
                    )}
                    {details.acquisitionValueSubmitted && (
                        <p className="text-xs text-gray-400 mt-1">
                            Submetido pelo consultor: {details.acquisitionValueSubmitted}
                        </p>
                    )}
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label className="block text-sm font-bold text-gray-700 mb-2">
                            Valor de Entrada
                        </label>
                        {isEditing ? (
                            <input
                                type="number"
                                step="0.01"
                                min="0"
                                value={formData.downPayment}
                                onChange={(e) => {
                                    let value = e.target.value;
                                    // Limit to 2 decimal places
                                    if (value.includes('.')) {
                                        const parts = value.split('.');
                                        if (parts[1] && parts[1].length > 2) {
                                            value = parts[0] + '.' + parts[1].substring(0, 2);
                                        }
                                    }
                                    setFormData({ ...formData, downPayment: value });
                                }}
                                className="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-accent"
                            />
                        ) : (
                        <div className="w-full px-4 py-2 bg-gray-100 rounded-lg text-gray-700 min-h-[38px] flex items-center">
                            {details.downPayment || '\u00A0'}
                        </div>
                        )}
                    </div>

                    <div>
                        <label className="block text-sm font-bold text-gray-700 mb-2">
                            Capital de Empréstimo
                        </label>
                        {isEditing ? (
                            <input
                                type="number"
                                step="0.01"
                                min="0"
                                value={formData.loanCapital}
                                onChange={(e) => {
                                    let value = e.target.value;
                                    // Limit to 2 decimal places
                                    if (value.includes('.')) {
                                        const parts = value.split('.');
                                        if (parts[1] && parts[1].length > 2) {
                                            value = parts[0] + '.' + parts[1].substring(0, 2);
                                        }
                                    }
                                    setFormData({ ...formData, loanCapital: value });
                                }}
                                className="w-full px-4 py-2 border border-gray-300 rounded-lg focus:outline-none focus:ring-2 focus:ring-accent"
                            />
                        ) : (
                            <div className="w-full px-4 py-2 bg-gray-100 rounded-lg text-gray-700 min-h-[38px] flex items-center">
                                {details.loanCapital || '\u00A0'}
                            </div>
                        )}
                    </div>
                </div>
            </div>

            {/* History of financing-type changes — kept on the process page so
                there's always a record of when/who changed the type. Collapsed by
                default; only shown when there's at least one change. */}
            {typeChangeHistory.length > 0 && (
                <div className="mt-6 pt-4 border-t border-gray-100">
                    <button
                        type="button"
                        onClick={() => setHistoryExpanded((v) => !v)}
                        aria-expanded={historyExpanded}
                        className="w-full flex items-center justify-between text-left text-sm font-bold text-gray-700 hover:text-gray-900"
                    >
                        <span>Histórico de alterações ({typeChangeHistory.length})</span>
                        <FaChevronDown className={`w-3 h-3 text-gray-400 transition-transform ${historyExpanded ? 'rotate-180' : ''}`} />
                    </button>
                    {historyExpanded && (
                        <ul className="space-y-2 mt-3">
                            {typeChangeHistory.map((h, i) => (
                                <li key={i} className="text-sm text-gray-600 flex flex-col sm:flex-row sm:items-center sm:gap-2">
                                    <span className="text-xs text-gray-400 whitespace-nowrap">
                                        {h.at_formatted}{h.by_name ? ` · ${h.by_name}` : ''}
                                    </span>
                                    <span className="text-gray-800">
                                        {h.label && <span className="text-xs font-semibold text-gray-500 mr-1">{h.label}:</span>}
                                        {(h.from || '—')} <span className="text-gray-400">→</span> <strong>{h.to || '—'}</strong>
                                        {h.resent && (
                                            <span className="ml-2 text-xs text-gray-400">(documentos reenviados)</span>
                                        )}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}

            {/* Confirm resending the docs request after a financing-type change.
                Mandatory outcome: either change the type AND resend, or cancel and
                revert the type — never leave it half-done. Backdrop click does not
                dismiss (must choose). */}
            {resendModalOpen && (
                <div
                    className="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4"
                >
                    <div className="bg-white rounded-xl p-6 sm:p-8 max-w-lg w-full shadow-xl">
                        <h3 className="text-lg font-bold text-gray-900 mb-2">Tipo de financiamento alterado</h3>
                        <p className="text-sm text-gray-600 mb-4">
                            {docsAlreadySubmitted ? (
                                <>O cliente já tinha submetido documentos para o tipo anterior. Ao confirmar,
                                o pedido será <strong>reaberto</strong> e reenviado, e o cliente terá de submeter a
                                lista de documentos atualizada para o novo tipo. Se cancelar, o tipo volta ao valor
                                anterior e nada muda.</>
                            ) : (
                                <>O pedido de documentos já tinha sido enviado ao cliente com a lista do tipo
                                anterior. Ao confirmar, é reenviado com a <strong>lista atualizada</strong> para o
                                novo tipo. Se cancelar, o tipo volta ao valor anterior e nada muda.</>
                            )}
                        </p>
                        <div className="flex justify-end gap-2 mt-4">
                            <button
                                type="button"
                                onClick={handleCancelTypeChange}
                                disabled={isResending}
                                className="px-4 py-2 rounded-md border border-gray-300 text-gray-700 text-sm font-semibold hover:bg-gray-50 disabled:opacity-50"
                            >
                                Cancelar
                            </button>
                            <button
                                type="button"
                                onClick={handleResendForTypeChange}
                                disabled={isResending}
                                className="px-4 py-2 rounded-md bg-accent text-black text-sm font-semibold hover:bg-accent/90 disabled:opacity-50"
                            >
                                {isResending ? 'A processar…' : 'Confirmar e reenviar'}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}

// Registry of every email sent for this process (requests, reminders,
// rejections, approvals — client-facing and internal). Fed by the
// proposal_email_logs ledger; newest first.
function EmailLogCard({ logs = [] }) {
    const [expanded, setExpanded] = useState(false);
    const [collapsed, setCollapsed] = useState(false);
    const visibleLogs = expanded ? logs : logs.slice(0, 5);

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
            <div className="flex items-center justify-between mb-4">
                <h3 className="text-primary font-extrabold text-base sm:text-lg">Emails enviados</h3>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>
            {!collapsed && (logs.length === 0 ? (
                <p className="text-sm text-gray-500">
                    Ainda não foi registado o envio de emails neste processo. (O registo abrange apenas emails enviados após a ativação desta funcionalidade.)
                </p>
            ) : (
                <>
                    <div className="space-y-2">
                        {visibleLogs.map((log) => (
                            <div key={log.id} className="flex flex-col sm:flex-row sm:items-center gap-1 sm:gap-3 bg-gray-50 rounded-lg px-3 py-2">
                                <span className="text-xs text-gray-500 whitespace-nowrap sm:w-28">{log.sent_at_formatted}</span>
                                <div className="flex-1 min-w-0">
                                    <p className="text-sm font-semibold text-gray-800 truncate">{log.type_name}</p>
                                    <p className="text-xs text-gray-500 truncate">
                                        Para: {log.recipient_name ? `${log.recipient_name} — ` : ''}{log.recipient_email}
                                    </p>
                                </div>
                                {log.reminder_day != null && (
                                    <span className={`text-[11px] font-bold px-2 py-1 rounded-full whitespace-nowrap ${log.is_final_day ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-700'}`}>
                                        {log.is_final_day ? 'Último dia' : `Dia ${log.reminder_day} · faltam ${log.days_left} ${log.days_left === 1 ? 'dia' : 'dias'}`}
                                    </span>
                                )}
                            </div>
                        ))}
                    </div>
                    {logs.length > 5 && (
                        <button
                            type="button"
                            onClick={() => setExpanded((v) => !v)}
                            className="mt-3 text-sm font-semibold text-primary hover:underline"
                        >
                            {expanded ? 'Mostrar menos' : `Mostrar todos (${logs.length})`}
                        </button>
                    )}
                </>
            ))}
        </div>
    );
}

// DEV-ONLY card to simulate "day N" of the RGPD / documents reminder windows.
// Backdates the real anchor timestamps and runs the real scheduled commands
// scoped to this proposal. The backend route 404s in production.
function DevReminderDebugCard({ proposalId }) {
    const [window_, setWindow] = useState('rgpd');
    const [day, setDay] = useState(2);
    const [reset, setReset] = useState(false);
    const [running, setRunning] = useState(false);
    const [output, setOutput] = useState(null);

    const run = async () => {
        if (running) return;
        setRunning(true);
        setOutput(null);
        try {
            const { data } = await axios.post(
                route('process.dev.simulate-reminder-day', { proposalId }),
                { window: window_, day: Number(day), reset }
            );
            setOutput(data.output || 'OK');
            handleToast({ message: `Simulado dia ${day} (${window_ === 'rgpd' ? 'RGPD' : 'documentos'}).`, type: 'success' });
            router.reload({ only: ['proposal'] });
        } catch (e) {
            const msg = e?.response?.data?.message || 'Falha ao simular o dia.';
            setOutput(msg);
            handleToast({ message: msg, type: 'error' });
        } finally {
            setRunning(false);
        }
    };

    return (
        <div className="bg-amber-50 border-2 border-dashed border-amber-400 rounded-2xl p-4 sm:p-6">
            <h3 className="text-amber-800 font-extrabold text-base sm:text-lg mb-1">
                🛠️ DEV — Simulador de lembretes
            </h3>
            <p className="text-xs text-amber-700 mb-4">
                Recua a data de envio ({window_ === 'rgpd' ? 'consentimentos RGPD pendentes' : 'pedido de documentos'}) para simular o dia N da janela e corre os comandos reais de lembrete/expiração para este processo. Apenas visível fora de produção.
            </p>
            <div className="flex flex-wrap items-end gap-3">
                <label className="text-xs font-bold text-amber-800">
                    Janela
                    <select
                        value={window_}
                        onChange={(e) => setWindow(e.target.value)}
                        className="block mt-1 w-full max-w-full rounded-lg border-amber-300 text-sm"
                    >
                        <option value="rgpd">RGPD (7 dias — lembretes 2, 4, 6, 7; expira ≥ 8)</option>
                        <option value="docs">Documentos (30 dias — lembretes 5,10,15,20,25 + 26–30; cancela ≥ 31)</option>
                    </select>
                </label>
                <label className="text-xs font-bold text-amber-800">
                    Dia
                    <input
                        type="number"
                        min="0"
                        max="60"
                        value={day}
                        onChange={(e) => setDay(e.target.value)}
                        className="block mt-1 w-24 rounded-lg border-amber-300 text-sm"
                    />
                </label>
                <label className="flex items-center gap-2 text-xs font-bold text-amber-800 pb-2">
                    <input
                        type="checkbox"
                        checked={reset}
                        onChange={(e) => setReset(e.target.checked)}
                        className="rounded border-amber-300"
                    />
                    Limpar registo de lembretes desta janela (permite repetir dias)
                </label>
                <button
                    type="button"
                    onClick={run}
                    disabled={running}
                    className="px-4 py-2 rounded-lg bg-amber-500 hover:bg-amber-600 text-white text-sm font-bold disabled:opacity-50"
                >
                    {running ? 'A correr…' : 'Simular dia e disparar'}
                </button>
            </div>
            {output && (
                <pre className="mt-4 text-[11px] leading-relaxed bg-amber-100 text-amber-900 rounded-lg p-3 whitespace-pre-wrap">{output}</pre>
            )}
        </div>
    );
}

// Send documents to banks with a personalised note (GC / SGC / CEO).
function SendToBanksCard({ proposalId, bankContacts = [] }) {
    const toRows = (list) => (list || []).map((b) => ({
        bank_name: b.bank_name,
        email: b.email || "",
        include: !!(b.email && String(b.email).trim()),
    }));

    const [note, setNote] = useState("");
    const [rows, setRows] = useState(() => toRows(bankContacts));
    const [isSending, setIsSending] = useState(false);

    useEffect(() => {
        setRows(toRows(bankContacts));
    }, [bankContacts]);

    const setRow = (idx, patch) => setRows((prev) => prev.map((r, i) => (i === idx ? { ...r, ...patch } : r)));
    const addBank = () => setRows((prev) => [...prev, { bank_name: "", email: "", include: true }]);
    const removeBank = (idx) => setRows((prev) => prev.filter((_, i) => i !== idx));

    const handleSend = () => {
        if (!proposalId) return;
        if (!note.trim()) {
            handleToast({ message: 'Escreve a nota a enviar aos bancos.', type: 'error' });
            return;
        }
        const recipients = rows
            .filter((r) => r.include && r.bank_name.trim() && r.email.trim())
            .map((r) => ({ bank_name: r.bank_name.trim(), email: r.email.trim() }));
        if (recipients.length === 0) {
            handleToast({ message: 'Seleciona pelo menos um banco com email.', type: 'error' });
            return;
        }
        setIsSending(true);
        router.post(route('process.send-documents-to-banks', { id: proposalId }), { note, recipients }, {
            preserveScroll: true,
            preserveState: false,
            onSuccess: () => {
                setNote("");
                handleToast({ message: `Documentos enviados a ${recipients.length} banco(s).`, type: 'success' });
            },
            onError: (errors) => {
                handleToast({ message: 'Falha no envio', description: Object.values(errors)[0] || 'Tente novamente.', type: 'error' });
            },
            onFinish: () => setIsSending(false),
        });
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
            <h3 className="text-primary font-extrabold text-base sm:text-lg mb-1">Enviar documentos aos bancos</h3>
            <p className="text-xs text-gray-500 mb-4">
                Escreve uma nota e envia os documentos do processo (em anexo) aos bancos selecionados, num email personalizado.
            </p>

            <label className="block text-xs font-semibold text-gray-700 mb-1">Nota para os bancos</label>
            <textarea
                value={note}
                onChange={(e) => setNote(e.target.value)}
                rows={4}
                placeholder="Ex.: Exmos. Senhores, junto envio a documentação do processo do cliente para análise…"
                className="w-full rounded-lg border border-gray-300 text-sm p-3 focus:outline-none focus:ring-2 focus:ring-accent mb-4"
            />

            <div className="flex items-center justify-between mb-2">
                <span className="text-xs font-semibold text-gray-700">Bancos</span>
                <button type="button" onClick={addBank} className="text-xs font-medium text-accent hover:underline">+ Adicionar banco</button>
            </div>
            <div className="flex flex-col gap-2 mb-4">
                {rows.map((r, idx) => (
                    <div key={idx} className="flex items-center gap-2">
                        <input type="checkbox" checked={r.include} onChange={(e) => setRow(idx, { include: e.target.checked })} className="flex-shrink-0" />
                        <input
                            type="text"
                            value={r.bank_name}
                            onChange={(e) => setRow(idx, { bank_name: e.target.value })}
                            placeholder="Banco"
                            className="w-28 sm:w-32 rounded-lg border border-gray-300 text-sm px-2 py-1.5 focus:outline-none focus:ring-2 focus:ring-accent"
                        />
                        <input
                            type="email"
                            value={r.email}
                            onChange={(e) => setRow(idx, { email: e.target.value })}
                            placeholder="email@banco.pt"
                            className="flex-1 rounded-lg border border-gray-300 text-sm px-2 py-1.5 focus:outline-none focus:ring-2 focus:ring-accent"
                        />
                        <button type="button" onClick={() => removeBank(idx)} title="Remover" className="text-red-400 hover:text-red-600 text-base font-bold flex-shrink-0">×</button>
                    </div>
                ))}
            </div>

            <button
                type="button"
                onClick={handleSend}
                disabled={isSending}
                className="bg-accent text-black px-6 py-2 rounded-lg text-sm font-medium hover:bg-accent/90 transition-colors disabled:opacity-50 disabled:cursor-not-allowed inline-flex items-center gap-2"
            >
                {isSending ? (<><FaSpinner className="animate-spin" /> A enviar…</>) : 'Enviar aos bancos'}
            </button>
        </div>
    );
}

// Gestão dos Bancos Mutuantes (Fase 3): a matrix of the banks' commercial-manager
// details (columns match the Mapa de Simulações), the submitted FINES and the
// client report. Placed right after the Simulation Map. Replaces SendToBanksCard.
const FINE_BANK_SHORT = {
    "caixa geral de depositos": "CGD",
    "banco bpi": "BPI",
    "bpi": "BPI",
    "santander": "SANTANDER",
    "banco santander": "SANTANDER",
    "uci": "UCI",
    "credito agricola": "CA",
    "ca credito agricola": "CA",
    "bankinter": "BANKINTER",
};
const bankNorm = (s) => (s || "").toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "").replace(/\s+/g, " ").trim();
const bankShort = (name) => FINE_BANK_SHORT[bankNorm(name)] || (name || "").toUpperCase();
const BANK_COL_ORDER = ["CGD", "BPI", "SANTANDER", "UCI", "CA", "BANKINTER"];

function GestorPill({ value, placeholder }) {
    return (
        <div className={`rounded-lg px-3 py-2 text-center text-sm truncate ${value ? "bg-gray-100 text-gray-800" : "bg-gray-100 text-accent/70"}`} title={value || ""}>
            {value || placeholder}
        </div>
    );
}

// Campo editável do Gestor Responsável (Nome / Email / Contacto). Grava no
// registo GLOBAL do banco (bank_contacts) ao sair do campo (blur). Só editável
// pela gestão de crédito; caso contrário mostra o valor em leitura.
function GestorCell({ proposalId, bank, field, placeholder, type = "text", canManage }) {
    const [val, setVal] = useState(bank[field] || "");
    const [saving, setSaving] = useState(false);
    useEffect(() => { setVal(bank[field] || ""); }, [bank[field]]);

    if (!canManage) return <GestorPill value={bank[field]} placeholder={placeholder} />;

    const save = () => {
        if ((bank[field] || "") === (val || "")) return; // sem alteração
        setSaving(true);
        // Grava POR PROCESSO (não altera o cadastro global do banco).
        router.patch(route('process.update-bank-manager', { id: proposalId }), { bank_name: bank.bank_name, [field]: val }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => handleToast({ message: 'Gestor atualizado.', type: 'success' }),
            onError: (e) => handleToast({ message: 'Não foi possível guardar', description: Object.values(e)[0] || 'Tenta novamente.', type: 'error' }),
            onFinish: () => setSaving(false),
        });
    };

    return (
        <input
            type={type}
            value={val}
            onChange={(e) => setVal(e.target.value)}
            onBlur={save}
            placeholder={placeholder}
            disabled={saving}
            className="w-full rounded-lg px-3 py-2 text-center text-sm bg-gray-100 text-gray-800 border-0 focus:ring-2 focus:ring-accent placeholder-accent/60 disabled:opacity-60"
        />
    );
}

function BanksProcessCard({ proposalId, banks = [], fines = [], clientReport = {}, canManage = false, getMapPdfBlob = null }) {
    const [showReport, setShowReport] = useState(false);
    const [body, setBody] = useState(clientReport?.body || "");
    const [busy, setBusy] = useState(false);
    const [uploading, setUploading] = useState(false);
    const [collapsed, setCollapsed] = useState(false);
    const fileRef = useRef(null);

    const ordered = [...banks].sort((a, b) => {
        const ia = BANK_COL_ORDER.indexOf(bankShort(a.bank_name));
        const ib = BANK_COL_ORDER.indexOf(bankShort(b.bank_name));
        return (ia < 0 ? 99 : ia) - (ib < 0 ? 99 : ib);
    });

    const addFine = (file) => {
        if (!file) return;
        setUploading(true);
        router.post(route('process.fines.upload', { id: proposalId }), { file }, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'FINE submetida.', type: 'success' }),
            onError: (e) => handleToast({ message: 'Falha no upload', description: Object.values(e)[0] || 'PDF, máx. 20MB.', type: 'error' }),
            onFinish: () => { setUploading(false); if (fileRef.current) fileRef.current.value = ''; },
        });
    };

    const removeFine = (id) => {
        router.delete(route('process.fines.delete', { fineId: id }), {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'FINE removida.', type: 'success' }),
        });
    };

    const saveReport = async (action) => {
        setBusy(true);
        const payload = { body, action };
        // Ao ENVIAR, anexa o PDF do mapa de simulações (gerado no browser). As FINES
        // são anexadas pelo backend (já estão no servidor).
        if (action === 'send' && getMapPdfBlob) {
            try {
                const blob = await getMapPdfBlob();
                if (blob) payload.map_pdf = new File([blob], 'mapa_simulacoes.pdf', { type: 'application/pdf' });
            } catch (e) { /* segue sem o mapa se falhar a geração */ }
        }
        router.post(route('process.client-report.save', { id: proposalId }), payload, {
            forceFormData: action === 'send',
            preserveScroll: true,
            onSuccess: () => {
                handleToast({ message: action === 'send' ? 'Relatório enviado ao cliente.' : 'Rascunho guardado.', type: 'success' });
                if (action === 'send') setShowReport(false);
            },
            onError: (e) => handleToast({ message: 'Não foi possível guardar', description: Object.values(e)[0] || 'Tenta novamente.', type: 'error' }),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <div className="p-4 sm:p-6 border-t border-gray-100">
            <div className="flex justify-between items-center mb-4">
                <h3 className="text-primary font-extrabold text-base sm:text-lg">Bancos Mutuantes</h3>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>

            <div className={collapsed ? 'hidden' : ''}>
            {/* Dados do Gestor Responsável — matriz por banco (colunas = Mapa de Simulações) */}
            <div className="overflow-x-auto">
                <table className="w-full border-collapse">
                    <thead>
                        <tr>
                            <th className="text-left align-bottom font-bold text-gray-900 pb-3 pr-4 w-44">Dados do Gestor Responsável</th>
                            {ordered.map((b) => (
                                <th key={b.id} className="text-center font-bold text-gray-900 pb-3 px-2 min-w-[110px]">{bankShort(b.bank_name)}</th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td className="text-sm text-gray-700 py-2 pr-4 whitespace-nowrap">Nome</td>
                            {ordered.map((b) => (<td key={b.id} className="px-2 py-2"><GestorCell proposalId={proposalId} bank={b} field="gestor_nome" placeholder="Nome Apelido" canManage={canManage} /></td>))}
                        </tr>
                        <tr>
                            <td className="text-sm text-gray-700 py-2 pr-4">Email</td>
                            {ordered.map((b) => (<td key={b.id} className="px-2 py-2"><GestorCell proposalId={proposalId} bank={b} field="email" type="email" placeholder="Email" canManage={canManage} /></td>))}
                        </tr>
                        <tr>
                            <td className="text-sm text-gray-700 py-2 pr-4 whitespace-nowrap">Contacto Telefónico</td>
                            {ordered.map((b) => (<td key={b.id} className="px-2 py-2"><GestorCell proposalId={proposalId} bank={b} field="gestor_contacto" placeholder="Contacto" canManage={canManage} /></td>))}
                        </tr>
                    </tbody>
                </table>
            </div>

            {/* FINES submetidas */}
            <div className="mt-8 border-t border-gray-100 pt-6">
                <div className="flex items-center gap-3 mb-4">
                    <h3 className="font-black text-lg text-gray-900">FINES submetidas</h3>
                    <span className="inline-flex items-center justify-center min-w-[24px] h-6 px-1.5 rounded-full bg-accent text-white text-xs font-bold">{fines.length}</span>
                </div>
                <div className="flex flex-wrap gap-4">
                    {fines.map((f) => (
                        <div key={f.id} className="relative w-28 group">
                            <a href={f.url} target="_blank" rel="noreferrer" className="block bg-white border border-gray-200 rounded-xl p-3 hover:shadow-md transition-shadow">
                                <div className="flex items-center justify-center h-14 mb-2">
                                    <FaFile className="text-accent w-9 h-9" />
                                </div>
                                <div className="text-center text-xs font-semibold text-gray-800 truncate" title={f.original_name}>{(f.original_name || 'FINE').replace(/\.pdf$/i, '')}</div>
                                <div className="text-center text-[10px] text-gray-400">Pdf</div>
                            </a>
                            {canManage && (
                                <button type="button" onClick={() => removeFine(f.id)} title="Remover" className="absolute -top-2 -right-2 bg-white border border-gray-200 rounded-full w-5 h-5 flex items-center justify-center text-red-400 hover:text-red-600 opacity-0 group-hover:opacity-100 transition-opacity">
                                    <FaTimes size={10} />
                                </button>
                            )}
                        </div>
                    ))}
                    {canManage && (
                        <button type="button" onClick={() => fileRef.current?.click()} disabled={uploading} className="w-28 border-2 border-dashed border-accent/60 rounded-xl p-3 hover:bg-accent/5 transition-colors disabled:opacity-50">
                            <div className="flex items-center justify-center h-14 mb-2 text-accent">
                                {uploading ? <FaSpinner className="animate-spin w-8 h-8" /> : <FaPlus className="w-8 h-8" />}
                            </div>
                            <div className="text-center text-xs font-semibold text-accent leading-tight">Adiciona<br />mais FINES</div>
                            <div className="text-center text-[10px] text-accent/60">Pdf</div>
                        </button>
                    )}
                    <input ref={fileRef} type="file" accept="application/pdf" className="hidden" onChange={(e) => addFine(e.target.files?.[0])} />
                </div>
            </div>

            {/* Relatório para o cliente */}
            {canManage && (
                <div className="mt-8">
                    <button type="button" onClick={() => setShowReport(true)} className="w-full bg-accent text-white py-3 rounded-lg font-bold hover:bg-accent/90 transition-colors inline-flex items-center justify-center gap-2">
                        <FaEnvelope /> Escrever relatório para enviar ao cliente
                    </button>
                    {clientReport?.status === 'sent' && (
                        <p className="text-xs text-green-600 mt-2 font-semibold text-center">✓ Relatório já enviado ao cliente.</p>
                    )}
                </div>
            )}
            </div>

            {/* Editor do relatório (modal) */}
            {showReport && (
                <div className="fixed inset-0 bg-black/40 flex items-center justify-center z-50 p-4" onClick={() => !busy && setShowReport(false)}>
                    <div onClick={(e) => e.stopPropagation()} className="bg-white rounded-2xl p-6 w-full max-w-2xl shadow-xl">
                        <h3 className="text-lg font-black text-primary mb-4">Relatório para o cliente</h3>
                        <textarea
                            value={body}
                            onChange={(e) => setBody(e.target.value)}
                            rows={8}
                            placeholder="Insere aqui as tuas observações…"
                            className="w-full rounded-lg border border-gray-300 text-sm p-3 focus:outline-none focus:ring-2 focus:ring-accent mb-4"
                        />
                        <div className="flex flex-wrap justify-end gap-2">
                            <button type="button" onClick={() => setShowReport(false)} disabled={busy} className="px-5 py-2 rounded-lg border border-gray-300 text-gray-600 font-bold hover:bg-gray-50 disabled:opacity-50">Cancelar</button>
                            <button type="button" onClick={() => saveReport('draft')} disabled={busy} className="px-5 py-2 rounded-lg border border-accent text-accent font-bold hover:bg-accent/10 disabled:opacity-50">Guardar Rascunho</button>
                            <button type="button" onClick={() => saveReport('send')} disabled={busy} className="px-6 py-2 rounded-lg bg-accent text-white font-bold hover:bg-accent/90 inline-flex items-center gap-2 disabled:opacity-50">
                                {busy ? (<><FaSpinner className="animate-spin" /> A processar…</>) : 'Enviar'}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}

export default function Detail({ auth, processId = "12345678", from = null, filter = null, proposal = null, stages = [], issuers = [], showIssuers = true, creditManagers = [], showCreditManagers = false, unassignedCount = 0, permissions = {}, bankContacts = [], processBankManagers = [], bankFines = [], clientReport = {}, ccDocuments = [], sharedRequiredDocuments = [], docsSubmitted = false, docsApproved = false, docsComplete = false, docsFilledCount = 0, docsTotalCount = 0, isCoordinator = false, assignableUsers = [], gcOptions = [], partnerOptions = [], devDebug = {} }) {
    // Pending side: automatic by default (backend syncs from the stage), but a
    // manual pin is always respected. Editable when the user has permission.
    const pendingSide = proposal?.pending_side || "Cliente";
    const pendingSideManual = !!proposal?.pending_side_manual;

    const updatePendingSide = (value, successMessage) => {
        if (!proposal?.id) return;
        router.patch(route('process.update-pending-side', { id: proposal.id }), { pending_side: value }, {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: successMessage, type: 'success' }),
            onError: () => handleToast({ message: 'Não foi possível atualizar a pendência.', type: 'error' }),
        });
    };

    const handlePendingSideSelect = (side) => updatePendingSide(side, 'Pendência definida manualmente.');
    const handlePendingSideAuto = () => updatePendingSide('Auto', 'Pendência automática (segue a etapa).');
    const [currentStage, setCurrentStage] = useState(proposal?.stage || "Novo");
    const [ccDocsCollapsed, setCcDocsCollapsed] = useState(false);
    const [docsRequestCollapsed, setDocsRequestCollapsed] = useState(false);
    // Keep the stage indicator in sync with the server after a partial reload
    // (e.g. a docs resend that reopens the process), since useState only seeds
    // the initial value. Fires only when the server-confirmed stage changes, so
    // it never clobbers an unsaved local stage selection.
    useEffect(() => {
        setCurrentStage(proposal?.stage || "Novo");
    }, [proposal?.stage]);
    const [isMobileMenuOpen, setIsMobileMenuOpen] = useState(false);
    const [isSaving, setIsSaving] = useState(false);
    const [isDeleteDialogOpen, setIsDeleteDialogOpen] = useState(false);
    const [isDeleting, setIsDeleting] = useState(false);

    // Check if user can delete processes (CEO or CreditManager)
    const canDeleteProcess = (() => {
        if (auth?.user?.roles && Array.isArray(auth.user.roles)) {
            return auth.user.roles.some(role => {
                const name = typeof role === 'string' ? role : role?.name;
                return name === 'CEO' || name === 'CreditManager';
            });
        }
        return false;
    })();

    // Default permissions if not provided
    const defaultPermissions = {
        canEditStage: false,
        canEditPriority: false,
        canEditPendingSide: false,
        canEditSimulationMap: false,
        canSetFinalStage: false,
        canDeleteDocuments: false,
        canEditFundingDetails: false,
        canEditAccountHolder: false,
        canAddProcessNote: false,
        canUploadDocuments: false,
        canViewDocuments: false,
        canReassign: false,
        canAssignGc: false,
        canAssignPartner: false,
    };
    const effectivePermissions = { ...defaultPermissions, ...permissions };

    // Terminal "Recusado RGPD" state — the proposal is dead due to the
    // consent record. The detail page renders a banner and hides the stage
    // editor so the user sees a clear "this is over" signal. Backend
    // permissions already deny edits for this stage; this is the UI mirror.
    const isRgpdRejected = proposal?.stage === 'Recusado RGPD';
    const rgpdConsent = proposal?.rgpdConsent;
    const rgpdConsentsByHolder = proposal?.rgpdConsentsByHolder || [];
    const docsRequest = proposal?.docsRequest || {};
    // Identify which specific holder rejected (or expired) — needed so the
    // banner reads "2º titular (Maria) recusou em..." instead of generic.
    const rejectedHolderConsent = rgpdConsentsByHolder.find(c => c.status === 'rejected');
    const rgpdRejectionDate = rejectedHolderConsent?.rejected_at_formatted
        || rgpdConsent?.rejected_at_formatted
        || '';
    const rejectedHolderLabel = rejectedHolderConsent
        ? `${rejectedHolderConsent.is_first_holder ? '1º' : '2º'} titular (${rejectedHolderConsent.holder_name})`
        : 'O cliente';
    // Three distinct paths land in "Recusado RGPD" — backend tells us which
    // one so the banner doesn't fall back to the wrong copy (specifically the
    // "7 days timeout" line, which is misleading when the client actually
    // withdrew after signing).
    const rgpdRejectionKind = proposal?.rgpdRejectionKind;
    const rgpdRejectionReason = (() => {
        switch (rgpdRejectionKind) {
            case 'withdrawn_post_acceptance':
                return `${rejectedHolderLabel} aceitou o RGPD e depois retirou o consentimento`;
            case 'rejected_pre_acceptance':
                return `${rejectedHolderLabel} recusou o consentimento RGPD antes de aceitar`;
            case 'expired_timeout':
                return `${rejectedHolderLabel} não confirmou o consentimento RGPD dentro do prazo de 7 dias`;
            default:
                // Fallback for legacy data without the new flag.
                return (rejectedHolderConsent?.rejected_explicit ?? rgpdConsent?.rejected_explicit)
                    ? `${rejectedHolderLabel} recusou o consentimento RGPD`
                    : `${rejectedHolderLabel} não confirmou o consentimento RGPD dentro do prazo de 7 dias`;
        }
    })();

    // Helper to look up the per-holder consent by holder id.
    const getRgpdConsentForHolder = (holderId) =>
        rgpdConsentsByHolder.find(c => c.account_holder_id === holderId) || null;

    // Top-of-page status banner — surfaces what (if anything) needs attention
    // without forcing the consultor to scroll to the holder cards. Holder names
    // inside the message are rendered as clickable links that smooth-scroll to
    // the matching card. Returns null when the proposal is in a terminal state.
    const proposalStatusBanner = (() => {
        const terminalStages = ['Recusado RGPD', 'Escriturado', 'Cancelado', 'Descontinuado'];
        if (terminalStages.includes(proposal?.stage)) return null;

        const missing = rgpdConsentsByHolder.filter(c => c.status === 'missing');
        const active = rgpdConsentsByHolder.filter(c => c.status !== 'missing');

        // Helper used everywhere; we always disambiguate holders by 1º/2º when
        // more than one exists on the proposal (regardless of which subset
        // we're listing right now).
        const totalHolders = rgpdConsentsByHolder.length;
        const labelFor = (c) =>
            (totalHolders > 1 ? `${c.is_first_holder ? '1º titular' : '2º titular'} (${c.holder_name})` : c.holder_name);

        // Case: every holder is missing a consent record (legacy proposal that
        // never went through the RGPD flow). Surface this prominently — the
        // consultor needs to know the process is operating without consent
        // coverage even though no per-card action is available.
        if (active.length === 0 && missing.length > 0) {
            return {
                tone: 'orange',
                icon: '⚠️',
                title: 'Sem pedido de RGPD',
                render: (HolderLink) => (
                    <>
                        {missing.map((c, idx) => (
                            <span key={c.account_holder_id}>
                                {idx > 0 ? (idx === missing.length - 1 ? ' e ' : ', ') : ''}
                                <HolderLink holderId={c.account_holder_id} label={labelFor(c)} />
                            </span>
                        ))}
                        {' '}{missing.length > 1 ? 'não receberam' : 'não recebeu'} pedido de consentimento RGPD.
                        {' '}Este processo é <strong>anterior ao fluxo de RGPD e documentos online</strong>, por isso
                        o pedido de RGPD <strong>não pode ser enviado nem reenviado pela plataforma</strong> — o
                        consentimento e a documentação têm de ser tratados <strong>manualmente</strong> com o cliente.
                    </>
                ),
            };
        }

        if (active.length === 0) return null;

        // Helper: builds an inline list of holder links separated by "e" or ";".
        const renderHolderList = (HolderLink, consents, separator = ' e ') =>
            consents.map((c, idx) => (
                <span key={c.account_holder_id}>
                    {idx > 0 ? separator : ''}
                    <HolderLink holderId={c.account_holder_id} label={labelFor(c)} />
                </span>
            ));

        // Optional preamble shown when SOME (not all) holders have no consent
        // record. Appended to whichever active-state banner we end up returning,
        // and escalates the banner's tone to orange so the mixed-state risk is
        // visible at a glance. Built once and re-used in each return below.
        const wrapWithMissing = (banner) => {
            if (missing.length === 0) return banner;
            const origRender = banner.render;
            return {
                ...banner,
                tone: 'orange',
                icon: '⚠️',
                title: 'RGPD incompleto',
                render: (HolderLink) => (
                    <>
                        {missing.map((c, idx) => (
                            <span key={c.account_holder_id}>
                                {idx > 0 ? (idx === missing.length - 1 ? ' e ' : ', ') : ''}
                                <HolderLink holderId={c.account_holder_id} label={labelFor(c)} />
                            </span>
                        ))}
                        {' '}{missing.length > 1 ? 'não têm' : 'não tem'} pedido de RGPD registado — parte
                        <strong> anterior ao fluxo online</strong>, que tem de ser tratada <strong>manualmente</strong>
                        com o cliente (não é possível enviar o RGPD pela plataforma).{' '}
                        {origRender(HolderLink)}
                    </>
                ),
            };
        };

        const issues = active.filter(c => c.status === 'email_invalid' || c.status === 'superseded');
        if (issues.length > 0) {
            const okSigned = active.filter(c => c.status === 'signed');
            return wrapWithMissing({
                tone: 'orange',
                icon: '⚠️',
                title: 'RGPD bloqueado',
                render: (HolderLink) => (
                    <>
                        {issues.map((c, idx) => (
                            <span key={c.account_holder_id}>
                                {idx > 0 ? ' ' : ''}
                                <HolderLink holderId={c.account_holder_id} label={labelFor(c)} />
                                {c.status === 'email_invalid'
                                    ? ' — email inválido, o pedido não foi enviado.'
                                    : ' — email alterado, o pedido anterior está obsoleto.'}
                            </span>
                        ))}
                        {okSigned.length > 0 && (
                            <>
                                {' '}
                                {okSigned.map((c, idx) => (
                                    <span key={c.account_holder_id}>
                                        {idx > 0 ? ' ' : ''}
                                        <HolderLink holderId={c.account_holder_id} label={labelFor(c)} />
                                        {' '}já assinou em {c.signed_at_formatted}.
                                    </span>
                                ))}
                            </>
                        )}
                        {' '}Corrige os dados do titular afetado e reenvia.
                    </>
                ),
            });
        }

        const pending = active.filter(c => c.status === 'pending');
        const signed = active.filter(c => c.status === 'signed');
        const rejected = active.filter(c => c.status === 'rejected');
        if (rejected.length > 0) return null;

        if (pending.length > 0) {
            if (signed.length === 0) {
                const verb = pending.length > 1 ? 'ainda não assinaram' : 'ainda não assinou';
                return wrapWithMissing({
                    tone: 'yellow',
                    icon: '🟡',
                    title: 'RGPD pendente',
                    render: (HolderLink) => (
                        <>
                            {renderHolderList(HolderLink, pending)} {verb} o consentimento.
                        </>
                    ),
                });
            }
            const verb = pending.length > 1 ? 'falta assinarem' : 'falta assinar';
            return wrapWithMissing({
                tone: 'yellow',
                icon: '🟡',
                title: 'RGPD parcial',
                render: (HolderLink) => (
                    <>
                        {signed.map((c, idx) => (
                            <span key={c.account_holder_id}>
                                {idx > 0 ? '; ' : ''}
                                <HolderLink holderId={c.account_holder_id} label={labelFor(c)} />
                                {' '}já assinou em {c.signed_at_formatted}
                            </span>
                        ))}
                        . {renderHolderList(HolderLink, pending)} {verb}.
                    </>
                ),
            });
        }

        // All active consents signed — fall through to docs state.
        if (docsRequest?.approved_at_formatted) {
            return wrapWithMissing({
                tone: 'green',
                icon: '✅',
                title: 'Documentação validada',
                render: () => (
                    <>Documentação aprovada em {docsRequest.approved_at_formatted}. Processo segue para a fase seguinte.</>
                ),
            });
        }

        if (docsRequest?.submitted_at_formatted) {
            return wrapWithMissing({
                tone: 'blue',
                icon: '🔵',
                title: 'Documentos para validar',
                render: () => (
                    <>
                        Cliente submeteu em {docsRequest.submitted_at_formatted}.{' '}
                        <button
                            type="button"
                            onClick={scrollToDocsSection}
                            className="underline font-semibold hover:opacity-80 cursor-pointer"
                        >
                            Aprova ou rejeita na secção abaixo.
                        </button>
                    </>
                ),
            });
        }

        if (docsRequest?.send_failed) {
            return wrapWithMissing({
                tone: 'orange',
                icon: '⚠️',
                title: 'Pedido de documentos não foi enviado',
                render: () => (
                    <>O email com o pedido de documentos falhou no envio. Reenvia o pedido na secção "Documentos do cliente" abaixo.</>
                ),
            });
        }

        if (docsRequest?.has_token) {
            return wrapWithMissing({
                tone: 'yellow',
                icon: '🟡',
                title: 'Documentos pendentes',
                render: () => (
                    <>
                        Pedido enviado em {docsRequest.sent_at_formatted || '—'}.{' '}
                        <button
                            type="button"
                            onClick={scrollToDocsSection}
                            className="underline font-semibold hover:opacity-80 cursor-pointer"
                        >
                            Aguarda submissão pelo cliente.
                        </button>
                    </>
                ),
            });
        }

        return null;
    })();

    // Check if this is a public submission (no creator)
    const isPublicSubmission = !proposal?.creator;

    // Get real data from proposal prop - don't anonymize creator/supervisor
    const consultantData = proposal?.creator || {
        name: "N/A",
        phone: "N/A",
        email: "N/A"
    };

    const superiorData = proposal?.supervisor || {
        name: "N/A",
        phone: "N/A",
        email: "N/A",
        role: null
    };
    // Há superior hierárquico resolvido? (backend só o devolve quando existe na
    // cadeia). Usado para mostrar o cartão também em processos vindos do site,
    // depois de terem um responsável atribuído.
    const hasSuperior = !!proposal?.supervisor?.name;

    // Gestor(a) de Crédito ASSIGNED to this process (LF-148) — rendered as its
    // own card so she never masquerades as "Superior Hierárquico" (issue 290).
    // null = nobody assigned yet, rendered as "Por atribuir".
    const gcManagerData = proposal?.gcManager || null;
    const gcAssignmentHistory = proposal?.gcAssignmentHistory || [];
    const businessPartnerData = proposal?.businessPartner || null;
    // "GC: {nome}" badge so the Super Gestor(a) instantly spots processes
    // assigned to a Gestor(a) de Crédito (issue 291; assignment-driven since LF-148).
    const gcTeamName = proposal?.gcTeamName || null;

    // The header used to print the `processId` prop, which is whatever the URL
    // carried — and every link into this page is built from the id, so a
    // perfectly numbered process still announced itself as "N° GC 262". The
    // proposal payload already resolves number-then-id; use that. The id stays
    // as the last resort for the insurance side, which carries no LFS number.
    const displayNumber = proposal?.number || proposal?.processId || processId;

    // Check if there is an assigned responsible person
    const hasResponsible = !!proposal?.responsible;
    // Check if the responsible person is the same as the submitter
    const responsibleIsSubmitter = hasResponsible && !!(proposal?.responsible?.id && proposal?.creator?.id && proposal.responsible.id === proposal.creator.id);

    const fundingProposal = proposal?.fundingProposal || {};
    // Guarda a função que gera o PDF do mapa (registada pelo SimulationMapCard),
    // para o relatório ao cliente o poder anexar.
    const mapPdfBlobRef = useRef(null);
    const detailsData = {
        financingType: fundingProposal.financing_type || "",
        notes: fundingProposal.notes || "",
        downPayment: fundingProposal.down_payment ? `${parseFloat(fundingProposal.down_payment).toFixed(2)}€` : "",
        loanCapital: fundingProposal.loan_capital ? `${parseFloat(fundingProposal.loan_capital).toFixed(2)}€` : "",
        acquisitionValue: fundingProposal.acquisition_value ? `${parseFloat(fundingProposal.acquisition_value).toFixed(2)}€` : "",
        acquisitionValueSubmitted: fundingProposal.acquisition_value_submitted ? `${parseFloat(fundingProposal.acquisition_value_submitted).toFixed(2)}€` : "",
    };

    // Get account holders (first_holder can be 1/0 or "1"/"0" depending on serialization/env)
    const accountHolders = fundingProposal.accountHolders || [];
    const isFirstHolder = (h) => h.first_holder === true || h.first_holder === 1 || h.first_holder === '1';
    const isSecondHolder = (h) => h.first_holder === false || h.first_holder === 0 || h.first_holder === '0';
    const holder1Data = accountHolders.find(isFirstHolder) || {
        id: null,
        holderName: "N/A",
        name: "N/A",
        email: "",
        phone: "",
        birth_date: null,
        documents: []
    };
    const holder2Data = accountHolders.find(isSecondHolder) || {
        id: null,
        holderName: "N/A",
        name: "N/A",
        email: "",
        phone: "",
        birth_date: null,
        documents: []
    };

    // Add documents to holders if they exist
    if (holder1Data.id && holder1Data.documents) {
        holder1Data.documents = holder1Data.documents;
    }
    if (holder2Data.id && holder2Data.documents) {
        holder2Data.documents = holder2Data.documents;
    }

    const hasSecondHolder = !!holder2Data.id;

    // The "Documentos comuns" section only makes sense with two holders (to
    // distinguish shared docs from each holder's). With a single holder there is
    // nothing to distinguish, so the shared required documents are folded into
    // that holder's checklist instead (they still upload unscoped — see the
    // per-row holderId logic in RequiredDocsChecklist).
    const holder1RequiredDocuments = hasSecondHolder
        ? (holder1Data.required_documents || [])
        : [...(holder1Data.required_documents || []), ...sharedRequiredDocuments];

    // Process notes
    const [processNotes, setProcessNotes] = useState(
        typeof proposal?.process_notes === 'string' ? proposal.process_notes : ""
    );

    // Track which holder's RGPD resend button is in-flight, so we can show a
    // spinner state and disable it. Object shape: { [holderId]: true }.
    const [rgpdResending, setRgpdResending] = useState({});
    const handleRgpdResend = useCallback((holderId) => {
        if (!proposal?.id || !holderId) return;
        setRgpdResending(prev => ({ ...prev, [holderId]: true }));
        router.post(
            route('process.holder.rgpd-resend', { proposalId: proposal.id, holderId }),
            {},
            {
                preserveScroll: true,
                preserveState: false,
                onFinish: () => {
                    setRgpdResending(prev => ({ ...prev, [holderId]: false }));
                },
                onSuccess: () => handleToast({ message: 'Pedido de RGPD reenviado ao cliente', type: 'success' }),
                onError: (errors) => handleToast({ message: errors?.rgpd_resend || 'Falha ao reenviar pedido de RGPD', type: 'error' }),
            }
        );
    }, [proposal?.id]);

    // Which holder's RGPD consent proof modal is currently open (null = closed).
    const [rgpdProofConsent, setRgpdProofConsent] = useState(null);

    const [docsResending, setDocsResending] = useState(false);
    const handleDocsResend = useCallback(() => {
        if (!proposal?.id) return;
        setDocsResending(true);
        router.post(
            route('process.docs-request.resend', { proposalId: proposal.id }),
            {},
            {
                preserveScroll: true,
                preserveState: false,
                onFinish: () => setDocsResending(false),
                onSuccess: () => handleToast({ message: 'Pedido de documentos reenviado ao cliente', type: 'success' }),
                onError: (errors) => handleToast({ message: errors?.docs_resend || 'Falha ao reenviar pedido de documentos', type: 'error' }),
            }
        );
    }, [proposal?.id]);

    // Docs validation (approve / reject) — only available to CreditManager + CEO,
    // gated on the backend too. Rejection requires a note that gets forwarded to
    // the client by email; the dialog below collects it.
    const [docsApproving, setDocsApproving] = useState(false);
    const [approveConfirmOpen, setApproveConfirmOpen] = useState(false);
    const handleDocsApprove = useCallback(() => {
        if (!proposal?.id || docsApproving) return;
        setApproveConfirmOpen(false);
        setDocsApproving(true);
        router.post(
            route('process.docs.approve', { proposalId: proposal.id }),
            {},
            {
                preserveScroll: true,
                // Force a fresh fetch of proposal + side menu so the new
                // stage (Documentos Aprovados), approved_at timestamp and
                // updated counts render without a manual refresh.
                preserveState: false,
                onFinish: () => setDocsApproving(false),
                onSuccess: () => handleToast({ message: 'Documentação aprovada. Cliente foi notificado.', type: 'success' }),
                onError: (errors) => handleToast({ message: errors?.docs_validate || 'Falha ao aprovar documentação', type: 'error' }),
            }
        );
    }, [proposal?.id, docsApproving]);

    const [rejectModalOpen, setRejectModalOpen] = useState(false);
    const [rejectNote, setRejectNote] = useState('');
    const [cancelReasonModalOpen, setCancelReasonModalOpen] = useState(false);
    const [cancelReason, setCancelReason] = useState('');
    const [docsRejecting, setDocsRejecting] = useState(false);
    const handleDocsReject = useCallback(() => {
        if (!proposal?.id || !rejectNote.trim() || docsRejecting) return;
        setDocsRejecting(true);
        router.post(
            route('process.docs.reject', { proposalId: proposal.id }),
            { note: rejectNote.trim() },
            {
                preserveScroll: true,
                preserveState: false,
                onFinish: () => setDocsRejecting(false),
                onSuccess: () => {
                    handleToast({ message: 'Documentação devolvida ao cliente com a tua nota.', type: 'success' });
                    setRejectModalOpen(false);
                    setRejectNote('');
                },
                onError: (errors) => handleToast({ message: errors?.note || errors?.docs_validate || 'Falha ao rejeitar documentação', type: 'error' }),
            }
        );
    }, [proposal?.id, rejectNote, docsRejecting]);

    // Smooth-scroll to a specific holder card. Used by the status banner so the
    // consultant can click a holder name and land directly on the actionable card.
    const scrollToHolder = useCallback((holderId) => {
        if (!holderId) return;
        const el = document.getElementById(`holder-${holderId}`);
        if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }, []);

    // Smooth-scroll to the docs-request section so a banner link can jump
    // directly to where the actionable info (public URL + resend button) lives.
    const scrollToDocsSection = useCallback(() => {
        const el = document.getElementById('docs-request-section');
        if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }, []);

    // Get stage counts and issuers from backend
    const stagesData = stages.map(s => ({ number: s.count, label: s.label }));
    const issuersData = issuers;

    const handleStageChange = (stage) => {
        setCurrentStage(stage);
    };

    const submitStageUpdate = (extraPayload = {}) => {
        setIsSaving(true);
        router.patch(route('process.update-stage-detail', { id: proposal.id }), {
            stage: currentStage,
            notes: processNotes || "",
            ...extraPayload,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                handleToast({ message: 'Processo guardado com sucesso!', type: 'success' });
                setCancelReasonModalOpen(false);
                setCancelReason('');
            },
            onError: (errors) => {
                console.error('Error saving stage:', errors);
                // The "RGPD já enviado" case ships a confirmation flag — give the
                // user a chance to confirm a resend instead of dead-ending in a toast.
                if (errors?.requires_rgpd_resend_confirmation) {
                    const proceed = window.confirm(
                        (errors.stage || 'O pedido de RGPD já foi enviado a este cliente.')
                        + '\n\nPretende reenviar o pedido?'
                    );
                    if (proceed) {
                        submitStageUpdate({ confirm_resend_rgpd: true });
                    }
                    return;
                }
                handleToast({
                    message: errors?.cancel_reason || errors?.stage || 'Erro ao guardar processo',
                    type: 'error',
                });
            },
            onFinish: () => {
                setIsSaving(false);
            }
        });
    };

    const handleSave = async () => {
        if (!proposal?.id) return;
        // Mover PARA Cancelado/Descontinuado exige motivo (segue no email ao
        // cliente) — pede-o num modal antes de submeter.
        if (['Cancelado', 'Descontinuado'].includes(currentStage) && proposal?.stage !== currentStage) {
            setCancelReason('');
            setCancelReasonModalOpen(true);
            return;
        }
        submitStageUpdate();
    };

    const handleConfirmCancelReason = () => {
        // O modal só fecha no sucesso (ver submitStageUpdate) — num erro o
        // motivo escrito mantém-se para o utilizador corrigir e reenviar.
        submitStageUpdate({ cancel_reason: cancelReason.trim() });
    };

    // Handle back navigation based on where user came from
    // Memoized with useCallback to prevent re-renders of ProcessManagementSideMenu
    const handleBack = useCallback(() => {
        if (!from || !filter) {
            // Default: go to processes index
            router.visit(route('processes'));
            return;
        }

        const decodedFilter = decodeURIComponent(filter);

        switch (from) {
            case 'priority':
                router.visit(route('process.priority', { priority: decodedFilter }));
                break;
            case 'stage':
                const encodedStage = encodeURIComponent(decodedFilter);
                router.visit(route('process.stage', { stage: encodedStage }));
                break;
            case 'completed':
                router.visit(route('process.completed', { status: decodedFilter }));
                break;
            case 'issuer':
                router.visit(route('process.issuer', { issuerId: decodedFilter }));
                break;
            case 'gc':
                router.visit(decodedFilter === 'por-atribuir'
                    ? route('process.credit-manager.unassigned')
                    : route('process.credit-manager', { gcId: decodedFilter }));
                break;
            default:
                router.visit(route('processes'));
        }
    }, [from, filter]);

    const handleDelete = () => {
        if (!proposal?.id) return;

        setIsDeleting(true);
        router.delete(route('process.delete', { id: proposal.id }), {
            preserveScroll: true,
            onSuccess: () => {
                handleToast({
                    message: 'Processo eliminado com sucesso',
                    type: 'success',
                });
                router.visit(route('processes'));
            },
            onError: (errors) => {
                handleToast({
                    message: errors.message || 'Erro ao eliminar processo',
                    type: 'error',
                });
                setIsDeleting(false);
            },
            onFinish: () => {
                setIsDeleteDialogOpen(false);
            },
        });
    };

    return (
        <AuthenticatedLayout
            bgColor="bg-secondary"
            user={auth.user}
        >
            <Head title={`Processo N° GC ${displayNumber}`} />

            <DeleteConfirmationDialog
                isOpen={isDeleteDialogOpen}
                onClose={() => setIsDeleteDialogOpen(false)}
                onConfirm={handleDelete}
                title="Eliminar Processo de Crédito"
                itemName={proposal?.number || proposal?.processId || `Processo #${proposal?.id}`}
                itemType="processo de crédito"
                loading={isDeleting}
            />

            <div className="pt-6 sm:pt-8 md:pt-12 bg-secondary min-h-screen">
                {/* Delete Button - CEO & CreditManager */}
                {canDeleteProcess && proposal?.id && (
                    <div className="flex justify-end px-2 sm:px-6 md:px-12 lg:px-6 xl:px-12 mb-4">
                        <button
                            type="button"
                            onClick={() => setIsDeleteDialogOpen(true)}
                            className="flex items-center gap-2 px-4 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-full transition-colors"
                        >
                            <Trash2 size={18} />
                            Eliminar Processo
                        </button>
                    </div>
                )}
                <div className="flex flex-col lg:flex-row gap-6 lg:gap-8 px-2 sm:px-6 md:px-12 lg:px-6 xl:px-12">
                    {/* Side Menu */}
                    <ProcessManagementSideMenu
                        stages={stagesData}
                        issuers={issuersData}
                        currentPriority={from === 'priority' && filter ? decodeURIComponent(filter) : null}
                        currentStage={from === 'stage' && filter ? decodeURIComponent(filter) : null}
                        currentCompleted={from === 'completed' && filter ? decodeURIComponent(filter) : null}
                        currentIssuerId={from === 'issuer' && filter ? Number(filter) : null}
                        currentCreditManagerId={from === 'gc' && filter && filter !== 'por-atribuir' ? Number(filter) : null}
                        currentUnassigned={from === 'gc' && filter === 'por-atribuir'}
                        onBack={handleBack}
                        isMobileMenuOpen={isMobileMenuOpen}
                        setIsMobileMenuOpen={setIsMobileMenuOpen}
                        showIssuers={showIssuers}
                        creditManagers={creditManagers}
                        showCreditManagers={showCreditManagers}
                        unassignedCount={unassignedCount}
                    />

                    {/* Main Content */}
                    <div className="flex-1 min-w-0">
                        {/* Header Section with Contact Cards */}
                        <section className="mb-6 sm:mb-8">
                            {/* Mobile Layout (<=1023px): Process Title + Menu Button on top, Contact Cards below */}
                            <div className="lg:hidden">
                                {/* Top Row: Back Button + Menu Button */}
                                <div className="flex justify-between items-center mb-4">
                                    <button
                                        onClick={handleBack}
                                        className="flex items-center gap-2 text-primary font-bold text-base hover:underline transition-colors"
                                    >
                                        <FaArrowLeft className="w-4 h-4" />
                                        Voltar
                                    </button>
                                    <button
                                        onClick={() => setIsMobileMenuOpen(true)}
                                        className="bg-white rounded-lg p-3 shadow-below hover:shadow-lg transition-shadow flex-shrink-0"
                                        aria-label="Abrir menu"
                                    >
                                        <FaBars className="w-6 h-6 text-accent" />
                                    </button>
                                </div>
                                {/* Process Title */}
                                <div className="flex flex-col mb-4">
                                    <span className="uppercase font-black text-2xl sm:text-3xl text-primary">
                                        PROCESSO
                                    </span>
                                    <span className="font-black text-xl sm:text-2xl text-accent mt-1">
                                        N° GC {displayNumber}
                                    </span>
                                    {gcTeamName && (
                                        <span className="self-start mt-2 text-xs font-bold px-3 py-1 rounded-full bg-purple-100 text-purple-700 whitespace-nowrap">
                                            GC: {gcTeamName}
                                        </span>
                                    )}
                                </div>
                                {/* Contact Cards on Mobile */}
                                {isPublicSubmission ? (
                                    <div className="grid grid-cols-1 gap-4 sm:gap-6">
                                        <ResponsibleCard responsible={proposal?.responsible} />
                                        <WebsiteSubmissionCard />
                                        <GcManagerCard
                                            gcManager={gcManagerData}
                                            hasResponsible={hasResponsible}
                                            canReassign={effectivePermissions.canReassign}
                                            canAssign={effectivePermissions.canAssignGc}
                                            gcOptions={gcOptions}
                                            proposalId={proposal?.id}
                                            history={gcAssignmentHistory}
                                        />
                                        {hasSuperior && (
                                            <ContactCard
                                                title="Superior Hierárquico"
                                                name={superiorData.name}
                                                phone={superiorData.phone}
                                                email={superiorData.email}
                                            />
                                        )}
                                        {(businessPartnerData || effectivePermissions.canAssignPartner) && (
                                            <BusinessPartnerCard
                                                partner={businessPartnerData}
                                                canAssign={effectivePermissions.canAssignPartner}
                                                partnerOptions={partnerOptions}
                                                proposalId={proposal?.id}
                                            />
                                        )}
                                    </div>
                                ) : (
                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 sm:gap-6">
                                        {hasResponsible && (
                                            <ResponsibleCard
                                                responsible={proposal?.responsible}
                                                isAlsoSubmitter={responsibleIsSubmitter}
                                                emissionDate={proposal?.created_at_formatted}
                                            />
                                        )}
                                        {!responsibleIsSubmitter && (
                                            <ContactCard
                                                title="Submetido por"
                                                name={consultantData.name}
                                                phone={consultantData.phone}
                                                email={consultantData.email}
                                                emissionDate={proposal?.created_at_formatted}
                                            />
                                        )}
                                        <GcManagerCard
                                            gcManager={gcManagerData}
                                            hasResponsible={hasResponsible}
                                            canReassign={effectivePermissions.canReassign}
                                            canAssign={effectivePermissions.canAssignGc}
                                            gcOptions={gcOptions}
                                            proposalId={proposal?.id}
                                            history={gcAssignmentHistory}
                                        />
                                        {(businessPartnerData || effectivePermissions.canAssignPartner) && (
                                            <BusinessPartnerCard
                                                partner={businessPartnerData}
                                                canAssign={effectivePermissions.canAssignPartner}
                                                partnerOptions={partnerOptions}
                                                proposalId={proposal?.id}
                                            />
                                        )}
                                        <ContactCard
                                            title="Superior Hierárquico"
                                            name={superiorData.name}
                                            phone={superiorData.phone}
                                            email={superiorData.email}
                                        />
                                    </div>
                                )}
                            </div>

                            {/* Desktop Layout (>1023px): Process Title + Contact Cards side by side */}
                            <div className="hidden lg:flex flex-row flex-wrap justify-between items-start gap-6">
                                <div className="flex flex-col flex-shrink-0">
                                    <span className="uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-primary">
                                        PROCESSO
                                    </span>
                                    <span className="font-black text-xl sm:text-2xl md:text-3xl lg:text-4xl text-accent mt-1">
                                        N° GC {displayNumber}
                                    </span>
                                    {gcTeamName && (
                                        <span className="self-start mt-2 text-xs font-bold px-3 py-1 rounded-full bg-purple-100 text-purple-700 whitespace-nowrap">
                                            GC: {gcTeamName}
                                        </span>
                                    )}
                                </div>
                                {/* Contact Cards on Desktop - aligned to end.
                                    min-w-0 rather than flex-shrink-0: the latter pinned this
                                    row at its 3-card max-content width, so between the lg
                                    breakpoint and roughly 1300px the last card overflowed
                                    off-screen and was unreachable. Letting the row shrink is
                                    what allows its own flex-wrap to move cards to a 2nd line. */}
                                {isPublicSubmission ? (
                                    // Com o Superior Hierárquico são 4 cartões: passam a ocupar
                                    // uma linha própria em grelha (4 colunas em ecrã largo, 2×2
                                    // em médio) para não haver um cartão a "cair" para baixo.
                                    <div className={hasSuperior
                                        ? "basis-full grid grid-cols-2 xl:grid-cols-4 gap-4 xl:gap-6"
                                        : "flex flex-wrap justify-end gap-4 xl:gap-6 min-w-0"}>
                                        <ResponsibleCard responsible={proposal?.responsible} />
                                        <WebsiteSubmissionCard />
                                        <GcManagerCard
                                            gcManager={gcManagerData}
                                            hasResponsible={hasResponsible}
                                            canReassign={effectivePermissions.canReassign}
                                            canAssign={effectivePermissions.canAssignGc}
                                            gcOptions={gcOptions}
                                            proposalId={proposal?.id}
                                            history={gcAssignmentHistory}
                                        />
                                        {hasSuperior && (
                                            <ContactCard
                                                title="Superior Hierárquico"
                                                name={superiorData.name}
                                                phone={superiorData.phone}
                                                email={superiorData.email}
                                            />
                                        )}
                                        {(businessPartnerData || effectivePermissions.canAssignPartner) && (
                                            <BusinessPartnerCard
                                                partner={businessPartnerData}
                                                canAssign={effectivePermissions.canAssignPartner}
                                                partnerOptions={partnerOptions}
                                                proposalId={proposal?.id}
                                            />
                                        )}
                                    </div>
                                ) : (
                                    <div className="flex flex-wrap justify-end gap-4 xl:gap-6 min-w-0">
                                        {hasResponsible && (
                                            <ResponsibleCard
                                                responsible={proposal?.responsible}
                                                isAlsoSubmitter={responsibleIsSubmitter}
                                                emissionDate={proposal?.created_at_formatted}
                                            />
                                        )}
                                        {!responsibleIsSubmitter && (
                                            <ContactCard
                                                title="Submetido por"
                                                name={consultantData.name}
                                                phone={consultantData.phone}
                                                email={consultantData.email}
                                                emissionDate={proposal?.created_at_formatted}
                                            />
                                        )}
                                        <GcManagerCard
                                            gcManager={gcManagerData}
                                            hasResponsible={hasResponsible}
                                            canReassign={effectivePermissions.canReassign}
                                            canAssign={effectivePermissions.canAssignGc}
                                            gcOptions={gcOptions}
                                            proposalId={proposal?.id}
                                            history={gcAssignmentHistory}
                                        />
                                        {(businessPartnerData || effectivePermissions.canAssignPartner) && (
                                            <BusinessPartnerCard
                                                partner={businessPartnerData}
                                                canAssign={effectivePermissions.canAssignPartner}
                                                partnerOptions={partnerOptions}
                                                proposalId={proposal?.id}
                                            />
                                        )}
                                        <ContactCard
                                            title="Superior Hierárquico"
                                            name={superiorData.name}
                                            phone={superiorData.phone}
                                            email={superiorData.email}
                                        />
                                    </div>
                                )}
                            </div>
                        </section>

                        {/* Needs-responsible banner — a process submitted through the
                            public website has no owner. Surfaced at the very top so the
                            Gestora de Crédito / CEO see it immediately, and only shown to
                            users who can actually assign one.
                            Deliberately says nothing about a missing Gestor(a) de Crédito:
                            unassigned is the normal state of a new process (it means "the
                            Super Gestor(a)"), the GC card already states it, and warning on
                            every process would just train people to ignore this banner. */}
                        {!isRgpdRejected && isPublicSubmission && !hasResponsible && effectivePermissions.canReassign && assignableUsers && assignableUsers.length > 0 && (
                            <section className="mb-6 sm:mb-8">
                                <div className="bg-orange-50 border-l-4 border-orange-500 rounded-lg p-4 sm:p-5 shadow-sm flex items-start gap-3">
                                    <div className="text-2xl leading-none">👤</div>
                                    <div className="flex-1">
                                        <h3 className="text-orange-800 font-bold text-base sm:text-lg mb-1">
                                            Processo sem responsável
                                        </h3>
                                        <p className="text-orange-700 text-sm sm:text-base">
                                            Este pedido foi submetido pelo cliente através do website e ainda não tem responsável atribuído.{' '}
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    const el = document.getElementById('assignment-section');
                                                    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                                                }}
                                                className="underline font-semibold hover:opacity-80 cursor-pointer"
                                            >
                                                Atribuir responsável
                                            </button>.
                                        </p>
                                    </div>
                                </div>
                            </section>
                        )}

                        {/* Status banner — shows whatever needs attention at the top so
                            the consultor doesn't have to scroll to know what's pending.
                            Returns null when nothing actionable is going on (terminal
                            proposals + the existing red rejection banner cover those). */}
                        {proposalStatusBanner && (() => {
                            const toneClasses = {
                                green: { box: 'bg-green-50 border-green-500', title: 'text-green-800', body: 'text-green-700' },
                                orange: { box: 'bg-orange-50 border-orange-500', title: 'text-orange-800', body: 'text-orange-700' },
                                blue: { box: 'bg-blue-50 border-blue-500', title: 'text-blue-800', body: 'text-blue-700' },
                                yellow: { box: 'bg-yellow-50 border-yellow-500', title: 'text-yellow-800', body: 'text-yellow-700' },
                            };
                            const t = toneClasses[proposalStatusBanner.tone] || toneClasses.yellow;
                            return (
                            <section className="mb-6 sm:mb-8">
                                <div className={`border-l-4 rounded-lg p-4 sm:p-5 shadow-sm flex items-start gap-3 ${t.box}`}>
                                    <div className="text-2xl leading-none">{proposalStatusBanner.icon}</div>
                                    <div className="flex-1">
                                        <h3 className={`font-bold text-base sm:text-lg mb-1 ${t.title}`}>
                                            {proposalStatusBanner.title}
                                        </h3>
                                        <p className={`text-sm sm:text-base ${t.body}`}>
                                            {proposalStatusBanner.render
                                                ? proposalStatusBanner.render(({ holderId, label }) => (
                                                    <button
                                                        type="button"
                                                        onClick={() => scrollToHolder(holderId)}
                                                        className="underline font-semibold hover:opacity-80 cursor-pointer"
                                                    >
                                                        {label}
                                                    </button>
                                                ))
                                                : proposalStatusBanner.message}
                                        </p>
                                    </div>
                                </div>
                            </section>
                            );
                        })()}

                        {/* RGPD Rejection Banner */}
                        {isRgpdRejected && (
                            <section className="mb-6 sm:mb-8">
                                <div className="bg-red-50 border-l-4 border-red-500 rounded-lg p-4 sm:p-5 shadow-sm">
                                    <div className="flex items-start gap-3">
                                        <div className="flex-shrink-0 mt-0.5">
                                            <svg className="w-6 h-6 text-red-600" fill="currentColor" viewBox="0 0 20 20">
                                                <path fillRule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clipRule="evenodd" />
                                            </svg>
                                        </div>
                                        <div className="flex-1">
                                            <h3 className="text-red-800 font-bold text-base sm:text-lg mb-1">
                                                Proposta recusada — RGPD não aceite
                                            </h3>
                                            <p className="text-red-700 text-sm sm:text-base">
                                                {rgpdRejectionReason}
                                                {rgpdRejectionDate ? ` (${rgpdRejectionDate})` : ''}.
                                            </p>
                                            <p className="text-red-700 text-sm sm:text-base mt-2">
                                                Esta proposta está num estado terminal e não pode ser editada.
                                                Para retomar com o cliente, crie uma <strong>nova proposta</strong>.
                                                Pode continuar a adicionar notas para registar follow-up.
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            </section>
                        )}

                        {/* Main Content Section */}
                        {!isRgpdRejected && (
                            <section className="mb-6 sm:mb-8">
                                <div className="flex flex-col lg:flex-row lg:items-stretch gap-4 sm:gap-6">
                                    <div className="w-full lg:w-[30%] flex">
                                        <PendingSideCard
                                            pendingSide={pendingSide}
                                            isManual={pendingSideManual}
                                            canEdit={effectivePermissions.canEditPendingSide}
                                            onSelect={handlePendingSideSelect}
                                            onAuto={handlePendingSideAuto}
                                        />
                                    </div>
                                    <div className="w-full lg:w-[70%] flex">
                                        <ProcessStageCard
                                            stages={[]}
                                            currentStage={currentStage}
                                            persistedStage={proposal?.stage}
                                            onStageChange={handleStageChange}
                                            onSave={handleSave}
                                            isSaving={isSaving}
                                            canEdit={effectivePermissions.canEditStage}
                                            canSetFinalStage={effectivePermissions.canSetFinalStage}
                                            isLegacyProcess={!!proposal?.isLegacyProcess}
                                        />
                                    </div>
                                </div>
                            </section>
                        )}

                        {/* Details Section */}
                        <section className="mb-6 sm:mb-8">
                            <DetailsCard
                                details={detailsData}
                                onEdit={() => {}}
                                proposalId={proposal?.id}
                                canEdit={effectivePermissions.canEditFundingDetails}
                                canEditAcquisition={effectivePermissions.canEditAcquisition}
                                docsRequest={docsRequest}
                                typeChangeHistory={proposal?.typeChangeHistory || []}
                                currentStage={currentStage}
                            />
                        </section>

                        {/* Assignment Section - Only show for users with reassign permission */}
                        {!isRgpdRejected && effectivePermissions.canReassign && assignableUsers && assignableUsers.length > 0 && (
                            <section id="assignment-section" className="mb-6 sm:mb-8">
                                <AssignmentCard
                                    itemId={proposal?.id}
                                    currentAssignedId={proposal?.responsible?.id || null}
                                    assignableUsers={assignableUsers}
                                    routeName="process.update-assignment"
                                    title={proposal?.responsible?.id ? "Reatribuir Processo" : "Atribuir Responsável"}
                                    itemType="processo"
                                />
                            </section>
                        )}

                        {/* Holders Section - Hide for Coordinator */}
                        {!isCoordinator && (
                            <section className="mb-6 sm:mb-8">
                                <div className="flex flex-col gap-4 sm:gap-6">
                                    <div className="flex flex-col gap-2" id={holder1Data.id ? `holder-${holder1Data.id}` : undefined}>
                                        <HolderCard
                                            holderNumber={1}
                                            holderName={holder1Data.holderName || holder1Data.name}
                                            email={holder1Data.email}
                                            phone={holder1Data.phone || holder1Data.phone_number}
                                            nif={holder1Data.nif}
                                            birthDate={holder1Data.birth_date}
                                            holderId={holder1Data.id}
                                            proposalId={proposal?.id}
                                            documents={holder1Data.documents || []}
                                            requiredDocuments={holder1RequiredDocuments}
                                            docsSubmitted={docsSubmitted}
                                            docsApproved={docsApproved}
                                            hasDocuments={holder1Data.has_documents}
                                            docsHasToken={docsRequest.has_token}
                                            docsReturnedAt={!docsSubmitted ? docsRequest.last_rejection_at_formatted : null}
                                            docsReturnedNote={docsRequest.last_rejection_note}
                                            canEdit={effectivePermissions.canEditAccountHolder}
                                            canDeleteDocuments={effectivePermissions.canDeleteDocuments}
                                            canUpload={effectivePermissions.canUploadDocuments}
                                            canViewDocuments={effectivePermissions.canViewDocuments}
                                            includeSharedInDownload={!hasSecondHolder}
                                        />
                                        {holder1Data.id && (
                                            <RgpdHolderStatusPill
                                                consent={getRgpdConsentForHolder(holder1Data.id)}
                                                onResend={() => handleRgpdResend(holder1Data.id)}
                                                resending={!!rgpdResending[holder1Data.id]}
                                                onShowProof={() => setRgpdProofConsent(getRgpdConsentForHolder(holder1Data.id))}
                                            />
                                        )}
                                    </div>
                                    {holder2Data.id && (
                                        <div className="flex flex-col gap-2" id={`holder-${holder2Data.id}`}>
                                            <HolderCard
                                                holderNumber={2}
                                                holderName={holder2Data.holderName || holder2Data.name}
                                                email={holder2Data.email}
                                                phone={holder2Data.phone || holder2Data.phone_number}
                                                nif={holder2Data.nif}
                                                birthDate={holder2Data.birth_date}
                                                holderId={holder2Data.id}
                                                proposalId={proposal?.id}
                                                documents={holder2Data.documents || []}
                                                requiredDocuments={holder2Data.required_documents || []}
                                                docsSubmitted={docsSubmitted}
                                                docsApproved={docsApproved}
                                                hasDocuments={holder2Data.has_documents}
                                                docsHasToken={docsRequest.has_token}
                                                docsReturnedAt={!docsSubmitted ? docsRequest.last_rejection_at_formatted : null}
                                                docsReturnedNote={docsRequest.last_rejection_note}
                                                canEdit={effectivePermissions.canEditAccountHolder}
                                                canDeleteDocuments={effectivePermissions.canDeleteDocuments}
                                                canUpload={effectivePermissions.canUploadDocuments}
                                                canViewDocuments={effectivePermissions.canViewDocuments}
                                            />
                                            <RgpdHolderStatusPill
                                                consent={getRgpdConsentForHolder(holder2Data.id)}
                                                onResend={() => handleRgpdResend(holder2Data.id)}
                                                resending={!!rgpdResending[holder2Data.id]}
                                                onShowProof={() => setRgpdProofConsent(getRgpdConsentForHolder(holder2Data.id))}
                                            />
                                        </div>
                                    )}
                                </div>
                            </section>
                        )}

                        {/* Documentos do processo — documentos pedidos partilhados
                            (não pertencem a um titular, ex.: escritura do imóvel).
                            Agrupado logo a seguir aos titulares; só após submissão.
                            Só faz sentido com dois titulares — com um só, estes
                            documentos são fundidos na checklist do único titular. */}
                        {hasSecondHolder && effectivePermissions.canViewDocuments && docsSubmitted && sharedRequiredDocuments.length > 0 && (
                            <section className="mb-6 sm:mb-8">
                                <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
                                    <RequiredDocsChecklist
                                        title="Documentos comuns"
                                        subtitle="Não pertencem a um titular específico — são comuns a todo o processo."
                                        documents={sharedRequiredDocuments}
                                        proposalId={proposal?.id}
                                        holderId={null}
                                        canUpload={effectivePermissions.canUploadDocuments && !docsApproved}
                                        canDelete={effectivePermissions.canDeleteDocuments && !docsApproved}
                                        downloadUrl={sharedRequiredDocuments.some((d) => (d.files?.length || 0) > 0) ? route('process.download-all', { proposalId: proposal?.id, shared: 1 }) : null}
                                    />
                                </div>
                            </section>
                        )}

                        {/* Client Documents Request Section — visible once a docs request
                            token has been generated (i.e., RGPD complete + request sent). */}
                        {effectivePermissions.canViewDocuments && docsRequest?.has_token && (
                            <section id="docs-request-section" className="mb-6 sm:mb-8">
                                <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
                                    <div className="flex items-start justify-between gap-4 flex-wrap mb-4">
                                        <div>
                                            <h3 className="text-primary font-extrabold text-base sm:text-lg mb-2">
                                                Documentos do cliente
                                            </h3>
                                            <div className={docsRequestCollapsed ? 'hidden' : ''}>
                                            {docsRequest.approved_at_formatted ? (
                                                <p className="text-green-700 text-sm">
                                                    ✅ Documentação aprovada em <strong>{docsRequest.approved_at_formatted}</strong>
                                                </p>
                                            ) : docsRequest.submitted_at_formatted ? (
                                                <>
                                                    <p className="text-blue-700 text-sm">
                                                        🔵 Cliente submeteu em <strong>{docsRequest.submitted_at_formatted}</strong> — aguarda validação.
                                                        {docsTotalCount > 0 && (
                                                            <span className={`ml-2 inline-block rounded-full px-2 py-0.5 text-xs font-semibold ${docsComplete ? 'bg-green-100 text-green-800' : 'bg-orange-100 text-orange-800'}`}>
                                                                {docsFilledCount}/{docsTotalCount} submetidos
                                                            </span>
                                                        )}
                                                    </p>
                                                    <p className="text-gray-600 text-sm mt-1">
                                                        Revê os documentos pedidos de cada titular antes de aprovar ou devolver:
                                                    </p>
                                                    <div className="flex flex-wrap gap-2 mt-2">
                                                        {[holder1Data, holder2Data].filter((h) => h?.id).map((h) => (
                                                            <button
                                                                key={h.id}
                                                                type="button"
                                                                onClick={() => scrollToHolder(h.id)}
                                                                className="inline-flex items-center gap-1 bg-blue-50 hover:bg-blue-100 text-blue-800 rounded-full px-3 py-1 text-xs font-medium border border-blue-200 transition-colors"
                                                            >
                                                                ↑ {h.name || h.holderName}
                                                            </button>
                                                        ))}
                                                    </div>
                                                    {!docsComplete && (
                                                        <p className="text-orange-700 text-sm mt-2">
                                                            ⚠️ Faltam documentos ({docsFilledCount}/{docsTotalCount} submetidos). Podes <strong>aprovar à mesma</strong> para o processo avançar, ou <strong>devolver ao cliente</strong> para enviar os restantes.
                                                        </p>
                                                    )}
                                                </>
                                            ) : docsRequest.send_failed ? (
                                                <p className="text-red-700 text-sm">
                                                    ⚠️ Pedido de documentos não foi enviado. Verifica a configuração de email e reenvia.
                                                </p>
                                            ) : (
                                                <p className="text-gray-700 text-sm">
                                                    🟡 Pedido enviado em <strong>{docsRequest.sent_at_formatted}</strong>.
                                                    A aguardar submissão do cliente.
                                                </p>
                                            )}
                                            </div>
                                            {/* The URL itself is deliberately not rendered: it's
                                                a sensitive credential and should only live in
                                                the client's inbox. If the client loses access,
                                                use "Reenviar pedido" to dispatch a fresh email. */}
                                        </div>
                                        <div className="flex gap-2 items-start">
                                            {!docsRequest.submitted_at_formatted && !docsRequest.approved_at_formatted && (
                                                <button
                                                    type="button"
                                                    onClick={handleDocsResend}
                                                    disabled={docsResending}
                                                    className="px-4 py-2 rounded-md bg-primary text-white text-sm font-semibold hover:opacity-90 disabled:opacity-50"
                                                >
                                                    {docsResending ? 'A enviar…' : 'Reenviar pedido'}
                                                </button>
                                            )}
                                            {docsRequest.submitted_at_formatted && !docsRequest.approved_at_formatted && docsRequest.can_validate && (
                                                <>
                                                    <button
                                                        type="button"
                                                        onClick={() => { if (docsComplete) { handleDocsApprove(); } else { setApproveConfirmOpen(true); } }}
                                                        disabled={docsApproving}
                                                        className="px-4 py-2 rounded-md bg-green-600 text-white text-sm font-semibold hover:bg-green-700 disabled:opacity-50 disabled:cursor-not-allowed"
                                                    >
                                                        {docsApproving ? 'A aprovar…' : '✓ Aprovar'}
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => { setRejectNote(''); setRejectModalOpen(true); }}
                                                        className="px-4 py-2 rounded-md bg-red-600 text-white text-sm font-semibold hover:bg-red-700"
                                                    >
                                                        ✕ Rejeitar
                                                    </button>
                                                </>
                                            )}
                                            <button type="button" onClick={() => setDocsRequestCollapsed((v) => !v)} className="text-accent p-2" title={docsRequestCollapsed ? "Expandir" : "Recolher"}>
                                                <FaChevronDown className={`transition-transform ${docsRequestCollapsed ? "-rotate-90" : ""}`} />
                                            </button>
                                        </div>
                                    </div>

                                    {/* Full rejection history — every "devolver ao cliente", newest
                                        first, so the gestor vê todas as notas e não só a última.
                                        Mantém-se visível mesmo após aprovação para preservar o registo. */}
                                    {(docsRequest.rejection_history?.length > 0) && (
                                        <div className={`mt-3 ${docsRequestCollapsed ? 'hidden' : ''}`}>
                                            <p className="text-xs font-bold text-gray-700 mb-2">
                                                Histórico de devoluções ({docsRequest.rejection_history.length})
                                            </p>
                                            <div className="flex flex-col gap-2">
                                                {docsRequest.rejection_history.map((r, i) => (
                                                    <div key={i} className="bg-orange-50 border-l-4 border-orange-400 rounded-md p-3">
                                                        <p className="text-xs text-orange-900 font-semibold mb-1">
                                                            Devolvida em {r.at_formatted}
                                                            {r.by_name && ` por ${r.by_name}`}
                                                        </p>
                                                        <p className="text-sm text-orange-900 whitespace-pre-line">
                                                            {r.note}
                                                        </p>
                                                    </div>
                                                ))}
                                            </div>
                                        </div>
                                    )}
                                </div>
                            </section>
                        )}

                        {/* RGPD consent proof modal — opens from the green
                            "RGPD aceite" pill so the gestor can see the exact
                            data the client confirmed when signing. */}
                        {rgpdProofConsent && (
                            <RgpdConsentProofModal
                                consent={rgpdProofConsent}
                                onClose={() => setRgpdProofConsent(null)}
                            />
                        )}

                        {/* Reject docs modal */}
                        <CancelReasonModal
                            open={cancelReasonModalOpen}
                            status={currentStage}
                            value={cancelReason}
                            onChange={setCancelReason}
                            onConfirm={handleConfirmCancelReason}
                            onClose={() => { setCancelReasonModalOpen(false); setCancelReason(''); }}
                            saving={isSaving}
                        />

                        {rejectModalOpen && (
                            <div
                                className="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4"
                                onClick={() => !docsRejecting && setRejectModalOpen(false)}
                            >
                                <div
                                    className="bg-white rounded-xl p-6 sm:p-8 max-w-lg w-full shadow-xl"
                                    onClick={(e) => e.stopPropagation()}
                                >
                                    <h3 className="text-lg font-bold text-gray-900 mb-2">Rejeitar documentação</h3>
                                    <p className="text-sm text-gray-600 mb-4">
                                        Escreve uma nota a explicar o que o cliente precisa de corrigir.
                                        A nota será enviada por email e mostrada na página de submissão.
                                    </p>
                                    <textarea
                                        value={rejectNote}
                                        onChange={(e) => setRejectNote(e.target.value)}
                                        rows={5}
                                        placeholder="Ex.: O recibo de vencimento do 2º titular está ilegível. Substitui esse documento."
                                        className="w-full border border-gray-300 rounded-md p-3 text-sm focus:border-primary focus:ring-primary"
                                    />
                                    <p className="text-xs text-gray-500 mt-1">
                                        {rejectNote.trim().length} caracteres (mínimo 5)
                                    </p>
                                    <div className="flex justify-end gap-2 mt-4">
                                        <button
                                            type="button"
                                            onClick={() => setRejectModalOpen(false)}
                                            disabled={docsRejecting}
                                            className="px-4 py-2 rounded-md border border-gray-300 text-gray-700 text-sm font-semibold hover:bg-gray-50"
                                        >
                                            Cancelar
                                        </button>
                                        <button
                                            type="button"
                                            onClick={handleDocsReject}
                                            disabled={docsRejecting || rejectNote.trim().length < 5}
                                            className="px-4 py-2 rounded-md bg-red-600 text-white text-sm font-semibold hover:bg-red-700 disabled:opacity-50"
                                        >
                                            {docsRejecting ? 'A enviar…' : 'Rejeitar e notificar cliente'}
                                        </button>
                                    </div>
                                </div>
                            </div>
                        )}

                        {/* Confirmation before approving an incomplete set */}
                        {approveConfirmOpen && (
                            <div
                                className="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4"
                                onClick={() => !docsApproving && setApproveConfirmOpen(false)}
                            >
                                <div
                                    className="bg-white rounded-xl p-6 sm:p-8 max-w-lg w-full shadow-xl"
                                    onClick={(e) => e.stopPropagation()}
                                >
                                    <h3 className="text-lg font-bold text-gray-900 mb-2">Aprovar com documentos em falta?</h3>
                                    <p className="text-sm text-gray-600 mb-4">
                                        O cliente submeteu <strong>{docsFilledCount}/{docsTotalCount}</strong> documentos. Ao aprovar, o processo avança para <strong>Documentos Aprovados</strong> e o cliente é notificado — não poderá adicionar mais documentos por este link.
                                        Se ainda faltarem documentos importantes, considera antes <strong>devolver ao cliente</strong>.
                                    </p>
                                    <div className="flex justify-end gap-2 mt-4">
                                        <button
                                            type="button"
                                            onClick={() => setApproveConfirmOpen(false)}
                                            disabled={docsApproving}
                                            className="px-4 py-2 rounded-md border border-gray-300 text-gray-700 text-sm font-semibold hover:bg-gray-50"
                                        >
                                            Cancelar
                                        </button>
                                        <button
                                            type="button"
                                            onClick={handleDocsApprove}
                                            disabled={docsApproving}
                                            className="px-4 py-2 rounded-md bg-green-600 text-white text-sm font-semibold hover:bg-green-700 disabled:opacity-50"
                                        >
                                            {docsApproving ? 'A aprovar…' : 'Aprovar assim mesmo'}
                                        </button>
                                    </div>
                                </div>
                            </div>
                        )}

                        {/* CC Documents Section */}
                        {ccDocuments && effectivePermissions.canViewDocuments && (
                            <section className="mb-6 sm:mb-8">
                                <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
                                    <div className="flex justify-between items-center mb-6">
                                        <h3 className="text-primary font-extrabold text-base sm:text-lg">
                                            Documentos de Identificação
                                        </h3>
                                        <button type="button" onClick={() => setCcDocsCollapsed((v) => !v)} className="text-accent p-1" title={ccDocsCollapsed ? "Expandir" : "Recolher"}>
                                            <FaChevronDown className={`transition-transform ${ccDocsCollapsed ? "-rotate-90" : ""}`} />
                                        </button>
                                    </div>
                                    <div className={`space-y-4 ${ccDocsCollapsed ? 'hidden' : ''}`}>
                                        {ccDocuments.map((ccDocGroup, index) => (
                                            <CCDocumentDisplay
                                                key={index}
                                                documents={ccDocGroup.documents}
                                                titularName={ccDocGroup.titular_name}
                                                titularType={ccDocGroup.titular_type}
                                                titularId={ccDocGroup.titular_id}
                                                canDelete={effectivePermissions.canDeleteDocuments}
                                                canUpload={effectivePermissions.canEditAccountHolder}
                                                proposalId={proposal?.id}
                                            />
                                        ))}
                                    </div>
                                </div>
                            </section>
                        )}

                        {/* Process Notes Section */}
                        <section className="mb-6 sm:mb-8">
                            <ProcessNotesCard
                                proposalId={proposal?.id}
                                initialNotes={proposal?.process_notes || []}
                                auth={auth}
                                canAdd={effectivePermissions.canAddProcessNote}
                                hasPartner={!!businessPartnerData}
                            />
                        </section>

                        {/* Mapa de Simulações + Bancos Mutuantes (Gestor Responsável, FINES,
                            relatório) — no MESMO card, separados por uma linha. */}
                        <section className="mb-6 sm:mb-8">
                            <div className="bg-white rounded-2xl shadow-below overflow-hidden">
                                <SimulationMapCard
                                    processId={processId}
                                    proposalId={proposal?.id}
                                    initialScenarios={proposal?.simulationScenarios || []}
                                    canEdit={effectivePermissions.canEditSimulationMap}
                                    defaultLoanCapital={fundingProposal.loan_capital ? parseFloat(fundingProposal.loan_capital).toFixed(2) : ""}
                                    financingType={fundingProposal.financing_type || ""}
                                    defaultAcquisition={fundingProposal.acquisition_value ? parseFloat(fundingProposal.acquisition_value).toFixed(2) : ""}
                                    onRegisterPdf={(fn) => { mapPdfBlobRef.current = fn; }}
                                />
                                {effectivePermissions.canSendToBanks && (
                                    <BanksProcessCard
                                        proposalId={proposal?.id}
                                        banks={processBankManagers}
                                        fines={bankFines}
                                        clientReport={clientReport}
                                        getMapPdfBlob={() => (mapPdfBlobRef.current ? mapPdfBlobRef.current() : null)}
                                        canManage={effectivePermissions.canSendToBanks}
                                    />
                                )}
                            </div>
                        </section>

                        {/* Sent Emails Registry */}
                        {!proposal?.is_mock && (
                            <section className={devDebug?.remindersEnabled ? "mb-6 sm:mb-8" : ""}>
                                <EmailLogCard logs={proposal?.emailLogs || []} />
                            </section>
                        )}

                        {/* DEV-only reminder-day simulator */}
                        {devDebug?.remindersEnabled && !proposal?.is_mock && (
                            <section>
                                <DevReminderDebugCard proposalId={proposal?.id} />
                            </section>
                        )}
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

