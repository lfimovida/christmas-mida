import FundingProposalsLayout from "@/Layouts/FundingProposalsLayout";
import CCUploader from "@/Components/Proposals/CCUploader";
import ImportantDocumentUploader from "@/Components/Proposals/ImportantDocumentUploader";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import BackButton from "@/Components/BackButton";
import { useEffect, useMemo, useState } from "react";
import { router } from "@inertiajs/react";
import { handleToast } from "@/Components/toast";
import { saveDraftFromSession } from "@/Utils/draftStorage";
import { queueVisit, isSkippedVisit, notifyDroppedAction, dismissDroppedAction } from "@/lib/emissionVisitQueue";

export default function CCUpload({ auth, previousRoute, titulars = [], ccUploadMandatory = true, existingDocuments = [], importantDocument = null, discardedIdentityDocuments = [], unconfirmedIdentityDocuments = [], duplicatedHolders = false, discardedImportantDocument = false }) {
    const [uploadedFiles, setUploadedFiles] = useState(() => {
        const initial = {};
        existingDocuments.forEach(doc => {
            initial[`${doc.titular_type}_${doc.titular_index}_${doc.document_type}_${doc.side}`] = { name: doc.name, size: doc.size };
        });
        return initial;
    });
    // LF-100561 — files already in the session, per titular, so the page
    // shows them again after a reload (as the insurance page does).
    const existingByTitular = useMemo(() => {
        const m = {};
        existingDocuments.forEach((doc) => {
            const entry = (m[`${doc.titular_type}_${doc.titular_index}`] ??= { type: doc.document_type });
            entry[doc.side] = { name: doc.name, size: doc.size };
        });
        return m;
    }, [existingDocuments]);
    // Document type chosen per titular (key "{type}_{index}"); drives front/back
    // vs single validation and the upload key.
    const titKey = (t) => `${t.type}_${t.index}`;
    const [docTypes, setDocTypes] = useState(() => {
        const m = {};
        titulars.forEach((t) => { m[titKey(t)] = existingByTitular[titKey(t)]?.type || t.identity_document_type || 'cc'; });
        return m;
    });
    const [isSubmitting, setIsSubmitting] = useState(false);
    // LF-1591 — a holder whose data changed too much after the upload: the
    // consultant says whether the file is still hers (kept) or not (removed).
    const answerUnconfirmed = (item, keep) => {
        setIsSubmitting(true);
        queueVisit(() => new Promise((settled) => router.post(route('proposal.funding-cc-confirm'), {
            titular_index: item.titular_index,
            titular_token: item.token,
            keep,
        }, {
            // The kept files become this page's uploaded files: start from the new props.
            preserveState: false,
            preserveScroll: true,
            onError: (errors) => {
                handleToast({
                    message: 'Não foi possível guardar a resposta',
                    type: 'error',
                    description: errors.file || 'Por favor, tente novamente.',
                });
            },
            onFinish: () => {
                setIsSubmitting(false);
                settled();
            },
        }))).catch((error) => {
            setIsSubmitting(false);
            if (!isSkippedVisit(error)) throw error;
            notifyDroppedAction();
        });
    };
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

    const getMissingDocuments = () => {
        if (!ccUploadMandatory) return [];
        const missing = [];
        for (const titular of titulars) {
            const docType = docTypes[titKey(titular)] || 'cc';
            const titularKey = `${titular.type}_${titular.index}_${docType}`;
            if (docType === 'cc') {
                if (!uploadedFiles[`${titularKey}_front`]) missing.push(`Frente do CC de ${titular.name}`);
                if (!uploadedFiles[`${titularKey}_back`])  missing.push(`Verso do CC de ${titular.name}`);
            } else {
                if (!uploadedFiles[`${titularKey}_single`]) missing.push(`Documento de ${titular.name}`);
            }
        }
        return missing;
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

        if (ccUploadMandatory) {
            const missing = getMissingDocuments();
            if (missing.length > 0) {
                handleToast({
                    message: 'Documentos de identificação em falta',
                    type: 'error',
                    description: missing.join('; '),
                });
                return;
            }
        }

        setIsSubmitting(true);
        
        // Submit proposal (CC documents are already in session)
        // LF-100561 — after the uploads still in the queue, never cancelling one.
        queueVisit(() => new Promise((settled) => router.post(route("proposal.funding-emit-post"), { is_draft: false }, {
            preserveState: false,
            preserveScroll: false,
            onSuccess: () => {
                handleToast({
                    message: 'Proposta de financiamento emitida com sucesso!',
                    type: 'success',
                });
                // Redirect to the RGPD enviado tile — that's where the proposal
                // sits once the RGPD consent email is dispatched. "Novo" is now
                // reserved for failure cases (e.g. email send failed).
                router.visit(route('process.stage', { stage: 'RGPD enviado' }), {
                    preserveState: false,
                    preserveScroll: false,
                });
            },
            onError: (errors) => {
                setIsSubmitting(false);
                console.error('Error submitting proposal:', Object.keys(errors ?? {}).join(', '));
                const errorMessage = errors.cc_documents || errors.error || errors.general || errors.message || 'Por favor, tente novamente.';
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
        <FundingProposalsLayout auth={auth}>
            <form onSubmit={submit}>
                <div className="flex flex-col gap-6">
                    <div className="mb-4">
                        <h2 className="text-primary uppercase font-bold text-lg mb-2">
                            Carregar Documentos de Identificação
                        </h2>
                        <p className="text-sm text-neutral-700">
                            Por favor, carregue o documento de identificação para cada titular (CC, Passaporte, Título de Residência, etc.).
                            {ccUploadMandatory ? (
                                <span className="text-red-600 font-medium"> Este passo é obrigatório.</span>
                            ) : (
                                <span> Este passo é opcional e pode ser feito mais tarde.</span>
                            )}
                        </p>
                    </div>

                    {/* LF-100554 — session files this session did not upload are dropped. */}
                    {discardedIdentityDocuments.length > 0 && (
                        <div role="alert" className="rounded-lg border border-warning/40 bg-warning-light p-4 text-sm text-warning">
                            Os documentos de identificação carregados para {discardedIdentityDocuments.join(', ')} foram
                            removidos porque já não correspondem às pessoas desta proposta. Carregue-os de novo.
                        </div>
                    )}

                    {duplicatedHolders && (
                        <div role="alert" className="rounded-lg border border-warning/40 bg-warning-light p-4 text-sm text-warning">
                            O 1.º e o 2.º titular têm os mesmos dados (nome, data de nascimento e email). Corrija um deles antes de enviar:
                            os documentos de identificação carregados ficam guardados até lá.
                        </div>
                    )}

                    {unconfirmedIdentityDocuments.map((item) => (
                        <div key={`unconfirmed_${item.titular_index}`} role="alert" className="rounded-lg border border-warning/40 bg-warning-light p-4 text-sm text-warning flex flex-col gap-3">
                            <p>
                                O documento de identificação do {item.titular_index + 1}.º titular foi carregado para {item.uploaded_for},
                                mas os dados do titular mudaram para {item.now}. É o documento da mesma pessoa?
                            </p>
                            <div className="flex flex-wrap gap-2">
                                <SecondaryButton type="button" disabled={isSubmitting} onClick={() => answerUnconfirmed(item, true)}>
                                    Sim, manter o documento
                                </SecondaryButton>
                                <SecondaryButton type="button" disabled={isSubmitting} onClick={() => answerUnconfirmed(item, false)}>
                                    Não, remover o documento
                                </SecondaryButton>
                            </div>
                        </div>
                    ))}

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
                        titulars.map((titular) => {
                            const k = titKey(titular);
                            const dtype = docTypes[k] || 'cc';
                            const existing = existingByTitular[k]?.type === dtype ? existingByTitular[k] : null;
                            return (
                                <CCUploader
                                    key={`${titular.type}_${titular.index}`}
                                    titularName={titular.name}
                                    titularType={titular.type}
                                    titularIndex={titular.index}
                                    titularToken={titular.token || null}
                                    defaultDocumentType={dtype}
                                    existingFront={existing ? (existing.front || existing.single || null) : null}
                                    existingBack={existing?.back || null}
                                    onDocumentTypeChange={(newType) => {
                                        setDocTypes((prev) => ({ ...prev, [k]: newType }));
                                        // Type changed → drop this titular's staged files (the uploader clears its own too).
                                        setUploadedFiles((prev) => {
                                            const ns = { ...prev };
                                            Object.keys(ns).forEach((key) => { if (key.startsWith(`${k}_`)) delete ns[key]; });
                                            return ns;
                                        });
                                    }}
                                    onUploadSuccess={(side, fileData) =>
                                        handleUploadSuccess(`${k}_${dtype}`, side, fileData)
                                    }
                                    onRemove={(side) =>
                                        handleRemove(`${k}_${dtype}`, side)
                                    }
                                />
                            );
                        })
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
        </FundingProposalsLayout>
    );
}

