import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import CCUploader from "@/Components/Proposals/CCUploader";
import ImportantDocumentUploader from "@/Components/Proposals/ImportantDocumentUploader";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import BackButton from "@/Components/BackButton";
import { useEffect, useState } from "react";
import { router, usePage } from "@inertiajs/react";
import { handleToast } from "@/Components/toast";
import { saveDraft, isLocalStorageAvailable } from "@/Utils/draftStorage";
import { afterIssueRouteName } from "@/Utils/afterIssue";
import { queueVisit, isSkippedVisit, notifyDroppedAction, dismissDroppedAction } from "@/lib/emissionVisitQueue";

export default function CCUpload({ auth, previousRoute, titulars = [], ccUploadMandatory = true, importantDocument = null, discardedIdentityDocuments = [], discardedImportantDocument = false }) {
    const routeAccess = usePage().props?.routeAccess;
    const [uploadedFiles, setUploadedFiles] = useState({});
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
        if (!isLocalStorageAvailable()) {
            handleToast({
                message: 'O armazenamento local não está disponível. Não é possível guardar rascunhos.',
                type: 'error',
            });
            return;
        }
        
        try {
            setIsSubmitting(true);
            // Get current session data from server
            const response = await fetch(route('proposal.session-data'));
            const sessionData = await response.json();
            
            // Add uploaded files to session data
            const proposalData = {
                ...sessionData,
                uploadedFiles: uploadedFiles
            };
            
            saveDraft(proposalData);
            handleToast({
                message: 'Rascunho guardado localmente com sucesso!',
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
        
        setIsSubmitting(true);
        
        // Submit proposal (CC documents are already in session)
        // preserveState: true keeps the CCUploader components mounted on error,
        // so the user does not lose the visual state of files they already
        // uploaded (the files themselves stay in the session either way).
        // LF-100561 — after the uploads still in the queue, never cancelling one.
        queueVisit(() => new Promise((settled) => router.post(route("proposal.insurance-submit"), { is_draft: false }, {
            preserveState: true,
            preserveScroll: true,
            onSuccess: () => {
                handleToast({
                    message: 'Proposta emitida com sucesso!',
                    type: 'success',
                });
                // «Rever Propostas» quando a rota deixa entrar; senão a página
                // inicial — nunca um 404 a seguir a emitir (LF-1503).
                router.visit(route(afterIssueRouteName(routeAccess)), {
                    preserveState: false,
                    preserveScroll: false,
                });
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
