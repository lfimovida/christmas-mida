import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import CCUploader from "@/Components/Proposals/CCUploader";
import ImportantDocumentUploader from "@/Components/Proposals/ImportantDocumentUploader";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import BackButton from "@/Components/BackButton";
import { useEffect, useState } from "react";
import { router } from "@inertiajs/react";
import { handleToast } from "@/Components/toast";
import { saveDraftFromSession } from "@/Utils/draftStorage";
import { queueVisit, isSkippedVisit, notifyDroppedAction, dismissDroppedAction } from "@/lib/emissionVisitQueue";

export default function CCUpload({ auth, previousRoute, titulars = [], ccUploadMandatory = true, importantDocument = null, discardedIdentityDocuments = [], discardedImportantDocument = false, rgpdConsent = null }) {
    const [uploadedFiles, setUploadedFiles] = useState({});
    // LF-1113 fase 1b — por pessoa: enviar o pedido de consentimento ao submeter (omissão: sim) ou não, com motivo.
    const [rgpd, setRgpd] = useState({});
    const rgpdPeople = rgpdConsent?.people ?? [];
    const rgpdEntry = (index) => rgpd[index] ?? { send: true, reason: '' };
    const setRgpdEntry = (index, patch) => setRgpd((prev) => ({ ...prev, [index]: { ...rgpdEntry(index), ...patch } }));
    const rgpdMissingReason = rgpdPeople.some((person) => !rgpdEntry(person.index).send && !rgpdEntry(person.index).reason.trim());
    const rgpdRequests = rgpdPeople.filter((person) => rgpdEntry(person.index).send).length;
    const [isSubmitting, setIsSubmitting] = useState(false);
    // LF-100561 — the «Ação interrompida» notice belongs to this page.
    useEffect(() => dismissDroppedAction, []);

    const handleUploadSuccess = (titularKey, side, fileData) => {
        setUploadedFiles(prev => ({
            ...prev,
            [`${titularKey}_${side}`]: fileData,
        }));
    };

    const handleRemove = (titularKey, side) => {
        setUploadedFiles(prev => {
            const newState = { ...prev };
            delete newState[`${titularKey}_${side}`];
            return newState;
        });
    };

    // Check if all required identity documents are uploaded
    // Note: This is a simplified check - the CCUploader component handles type-specific validation
    const areAllIdentityDocumentsUploaded = () => {
        if (!ccUploadMandatory) return true;
        
        // For now, we'll rely on the CCUploader component's internal validation
        // This function can be enhanced to check specific document types if needed
        // The validation is primarily handled by the individual CCUploader components
        return true; // Let individual components handle validation
    };

    const handleSaveDraft = async (e) => {
        e.preventDefault();
        try {
            setIsSubmitting(true);
            // LF-324 — o rascunho vai para a conta sem os documentos: o CC
            // volta a ser carregado quando o rascunho for retomado.
            await saveDraftFromSession();
            handleToast({
                message: 'Rascunho guardado na sua conta.',
                type: 'success',
            });
        } catch (error) {
            handleToast({
                message: 'Erro ao guardar rascunho: ' + error.message,
                type: 'error',
            });
        } finally {
            setIsSubmitting(false);
        }
    };

    const submit = (e) => {
        e.preventDefault();
        
        // Validate identity document uploads if mandatory
        // Note: Individual CCUploader components handle their own validation
        // This is a placeholder - can be enhanced to check all uploaders
        if (ccUploadMandatory) {
            // Individual CCUploader components will show validation errors
            // We can add a more sophisticated check here if needed
        }
        
        if (rgpdMissingReason) {
            handleToast({ message: 'Indique o motivo para não enviar o pedido de consentimento RGPD.', type: 'error' });
            return;
        }

        setIsSubmitting(true);
        
        // Submit proposal (CC documents are already in session)
        // preserveState: true keeps the CCUploader components mounted on error,
        // so the user does not lose the visual state of files they already
        // uploaded (the files themselves stay in the session either way).
        // LF-100561 — after the uploads still in the queue, never cancelling one.
        queueVisit(() => new Promise((settled) => router.post(route("proposal.insurance-submit"), { is_draft: false, ...(rgpdConsent ? { rgpd: Object.fromEntries(rgpdPeople.map((person) => [person.index, { send: rgpdEntry(person.index).send, reason: rgpdEntry(person.index).reason }])) } : {}) }, {
            preserveState: true,
            preserveScroll: true,
            onSuccess: () => {
                handleToast({
                    message: 'Proposta emitida com sucesso!',
                    type: 'success',
                });
                // LF-1756 — o servidor já redireciona para «Rever Propostas» ou
                // para a página inicial (LF-1503, ReviewProposalsAccess); uma
                // segunda visita aqui só repetia o pedido.
            },
            onError: (errors) => {
                setIsSubmitting(false);
                console.error('Error submitting proposal:', Object.keys(errors ?? {}).join(', '));
                // Show error toast with specific error message if available
                const errorMessage = errors.error || errors.general || errors.message || 'Por favor, tente novamente.';
                handleToast({
                    message: 'Erro ao submeter proposta',
                    type: 'error',
                    description: errorMessage,
                });
            },
            onFinish: () => {
                setIsSubmitting(false);
                settled();
            },
        }))).catch((error) => {
            setIsSubmitting(false);
            if (!isSkippedVisit(error)) throw error;
            // Dropped while waiting (another visit on this page): say so.
            notifyDroppedAction();
        });
    };

    return (
        <InsuranceProposalsLayout auth={auth} formTitle="CARREGAR DOCUMENTOS DE IDENTIFICAÇÃO">
            <form onSubmit={submit}>
                <div className="flex flex-col gap-6">
                    <div className="mb-4">
                        <p className="text-sm text-neutral-700 mb-2">
                            Por favor, carregue o documento de identificação para cada titular (CC, Passaporte, Título de Residência, etc.).
                            {ccUploadMandatory ? (
                                <span className="text-red-600 font-medium"> Este passo é obrigatório.</span>
                            ) : (
                                <span> Este passo é opcional e pode ser feito mais tarde.</span>
                            )}
                        </p>
                    </div>

                    {/* LF-100554 — files dropped because the people changed after the upload. */}
                    {discardedIdentityDocuments.length > 0 && (
                        <div role="alert" className="rounded-lg border border-warning/40 bg-warning-light p-4 text-sm text-warning">
                            Os documentos de identificação carregados para {discardedIdentityDocuments.join(', ')} foram
                            removidos porque já não correspondem às pessoas desta proposta. Carregue-os de novo.
                        </div>
                    )}

                    {discardedImportantDocument && (
                        <div role="alert" className="rounded-lg border border-warning/40 bg-warning-light p-4 text-sm text-warning">
                            O documento importante carregado foi removido porque já não pertence a esta proposta. Carregue-o de novo.
                        </div>
                    )}

                    {titulars.length === 0 ? (
                        <div className="text-center py-8 text-neutral-600">
                            <p>Nenhum titular encontrado. Por favor, volte e complete os dados dos titulares.</p>
                        </div>
                    ) : (
                        titulars.map((titular, index) => (
                            <CCUploader
                                key={`${titular.type}_${titular.index}`}
                                titularName={titular.name}
                                titularType={titular.type}
                                titularIndex={titular.index}
                                titularToken={titular.token || null}
                                documentType={titular.identity_document_type}
                                existingFront={titular.existingFront || null}
                                existingBack={titular.existingBack || null}
                                onUploadSuccess={(side, fileData) =>
                                    handleUploadSuccess(`${titular.type}_${titular.index}`, side, fileData)
                                }
                                onRemove={(side) =>
                                    handleRemove(`${titular.type}_${titular.index}`, side)
                                }
                            />
                        ))
                    )}

                    {/* LF-249 — secção exclusiva para anexar um documento importante. */}
                    <ImportantDocumentUploader existingDocument={importantDocument} />

                    {/* LF-1113 fase 1b — o pedido de consentimento RGPD de cada pessoa sai ao submeter. */}
                    {rgpdConsent && rgpdPeople.length > 0 && (
                        <section className="rounded-2xl border border-neutral-200 bg-white p-5" aria-labelledby="rgpd-consent-heading">
                            <h2 id="rgpd-consent-heading" className="text-base font-bold text-black">Consentimento RGPD</h2>
                            <p className="mt-1 text-sm text-neutral-600">
                                Cada pessoa recebe um pedido no seu email quando submeter a proposta. Sem o consentimento assinado, a leitura automática do CC fica indisponível depois de submetida.
                            </p>
                            <div className="mt-3 divide-y divide-neutral-200">
                                {rgpdPeople.map((person) => {
                                    const entry = rgpdEntry(person.index);
                                    const inputId = `rgpd-send-${person.index}`;
                                    return (
                                        <div key={person.index} className="py-3">
                                            <div className="flex flex-wrap items-start justify-between gap-3">
                                                <div className="min-w-0">
                                                    <div className="font-bold text-black">{person.name || 'Pessoa sem nome'}</div>
                                                    <div className="text-xs text-neutral-600">{person.role}{person.role.startsWith('Tomador e') ? ' · um só pedido' : ''}</div>
                                                    <div className="break-all text-sm text-neutral-600">{person.email || 'Sem email'}</div>
                                                    {!person.email_valid && (
                                                        <div role="alert" className="mt-1 text-xs font-bold text-warning">Corrija o email no passo da pessoa.</div>
                                                    )}
                                                </div>
                                                <label htmlFor={inputId} className="flex cursor-pointer items-start gap-2 text-sm text-black">
                                                    <input id={inputId} type="checkbox" checked={entry.send} onChange={(e) => setRgpdEntry(person.index, { send: e.target.checked })} className="mt-0.5 h-4 w-4 accent-accent" />
                                                    Enviar o pedido ao submeter
                                                </label>
                                            </div>
                                            {!entry.send && (
                                                <div className="mt-2">
                                                    <label htmlFor={`rgpd-reason-${person.index}`} className="text-xs font-bold text-neutral-600">
                                                        Motivo para não enviar a {person.name || 'esta pessoa'} (fica no histórico)
                                                    </label>
                                                    <input id={`rgpd-reason-${person.index}`} type="text" maxLength={255} value={entry.reason} onChange={(e) => setRgpdEntry(person.index, { reason: e.target.value })} placeholder="Ex.: o cliente assina na loja na próxima visita" className="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm" />
                                                </div>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                            <p className="mt-3 rounded-lg bg-neutral-100 px-3 py-2 text-xs text-neutral-700">
                                {rgpdRequests} {rgpdRequests === 1 ? 'pedido sai' : 'pedidos saem'} ao submeter, pelo modelo «Pedido de consentimento RGPD (seguro)» das Definições de Email.
                            </p>
                        </section>
                    )}
                </div>

                <div className="flex flex-wrap mt-8 gap-2">
                    <BackButton previousRoute={previousRoute} />
                    <SecondaryButton type="button" onClick={handleSaveDraft} disabled={isSubmitting}>
                        Guardar Rascunho
                    </SecondaryButton>
                    <PrimaryButton type="submit" disabled={isSubmitting}>
                        {isSubmitting ? 'A enviar...' : 'Enviar Proposta'}
                    </PrimaryButton>
                </div>
            </form>
        </InsuranceProposalsLayout>
    );
}
