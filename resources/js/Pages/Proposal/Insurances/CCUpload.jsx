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
import { isHolderLine, rgpdRequestCount } from "@/lib/insuranceRgpd";

export default function CCUpload({ auth, previousRoute, titulars = [], ccUploadMandatory = true, importantDocument = null, discardedIdentityDocuments = [], discardedImportantDocument = false, rgpdConsent = null, contactPreferencesNotice = false }) {
    const [uploadedFiles, setUploadedFiles] = useState({});
    // LF-1113 fase 1b — o pedido de consentimento RGPD de cada pessoa sai sempre ao
    // submeter (LF-1773, 19/11: o bloco é só informação, sem visto nem motivo).
    const rgpdPeople = rgpdConsent?.people ?? [];
    // Training mode (Trainee) never sends anything: no count.
    const rgpdMock = Boolean(rgpdConsent?.mock);
    const rgpdRequests = rgpdRequestCount(rgpdPeople, rgpdMock);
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
                                {rgpdMock
                                    ? "Em modo de treino nenhum pedido é enviado. Numa proposta real, cada pessoa recebe um pedido no seu email quando a proposta é submetida."
                                    : "Depois de submeter, cada pessoa recebe por email um pedido de consentimento RGPD. Se o CC dessa pessoa já foi lido neste assistente, o pedido indica quando e por quem, e pede-lhe que confirme a autorização que deu. Se alguém recusar, a proposta é cancelada e os documentos e dados pessoais são apagados."}
                            </p>
                            <ul className="mt-3 divide-y divide-neutral-200">
                                {rgpdPeople.map((person) => {
                                    const canSend = person.email_valid !== false;
                                    return (
                                        <li key={person.index} className="min-w-0 py-3">
                                            <div className="font-bold text-black">{person.name || 'Pessoa sem nome'}</div>
                                            <div className="text-xs text-neutral-600">{person.role}{person.role.startsWith('Tomador e') ? ' · um só pedido' : ''}</div>
                                            <div className="break-all text-sm text-neutral-600">{person.email || 'Sem email'}</div>
                                            {/* LF-1773 — the holder's request also asks how they prefer to be contacted. */}
                                            {rgpdConsent.contact && isHolderLine(person) && (
                                                <div className="mt-1 text-xs text-neutral-700">Também escolhe como prefere ser contactado.</div>
                                            )}
                                            {!canSend && (
                                                <div role="alert" className="mt-1 text-xs font-bold text-warning">
                                                    {person.email
                                                        ? 'Email inválido — o pedido não sai. Corrija o email no passo da pessoa.'
                                                        : 'Sem email — o pedido não sai. Indique o email no passo da pessoa.'}
                                                </div>
                                            )}
                                        </li>
                                    );
                                })}
                            </ul>
                            <p className="mt-3 rounded-lg bg-neutral-100 px-3 py-2 text-xs text-neutral-700">
                                {rgpdMock
                                    ? 'Modo de treino: nenhum pedido sai ao submeter.'
                                    : rgpdRequests === 0
                                        ? 'Nenhum pedido sai ao submeter.'
                                        : rgpdConsent.contact
                                            // LF-1773: the holder's request goes by «proposta recebida», the others by the RGPD request.
                                            ? `${rgpdRequests} ${rgpdRequests === 1 ? 'pedido sai' : 'pedidos saem'} ao submeter.`
                                            : `${rgpdRequests} ${rgpdRequests === 1 ? 'pedido sai' : 'pedidos saem'} ao submeter, pelo modelo «Seguros — Pedido de Consentimento RGPD à Pessoa» das Configurações de Email.`}
                            </p>
                        </section>
                    )}

                    {/* LF-1773 — a holder without an RGPD request of their own (company, or the RGPD flag off). */}
                    {contactPreferencesNotice && (
                        <p className="rounded-lg bg-neutral-100 px-3 py-2 text-sm text-neutral-700" data-testid="contact-preferences-notice">
                            Ao submeter, o tomador recebe um email para escolher como prefere ser contactado.
                        </p>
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
