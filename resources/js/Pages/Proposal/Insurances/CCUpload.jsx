import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import CCUploader from "@/Components/Proposals/CCUploader";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import BackButton from "@/Components/BackButton";
import { useState } from "react";
import { router } from "@inertiajs/react";
import { handleToast } from "@/Components/toast";
import { saveDraft, isLocalStorageAvailable } from "@/utils/draftStorage";

export default function CCUpload({ auth, previousRoute, titulars = [], ccUploadMandatory = true }) {
    const [uploadedFiles, setUploadedFiles] = useState({});
    const [isSubmitting, setIsSubmitting] = useState(false);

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

    // Check if all required CC documents are uploaded (both front and back for each titular)
    const areAllCCsUploaded = () => {
        if (!ccUploadMandatory) return true;
        
        for (const titular of titulars) {
            const frontKey = `${titular.type}_${titular.index}_front`;
            const backKey = `${titular.type}_${titular.index}_back`;
            if (!uploadedFiles[frontKey] || !uploadedFiles[backKey]) {
                return false;
            }
        }
        return true;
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
        
        // Validate CC uploads if mandatory
        if (ccUploadMandatory && !areAllCCsUploaded()) {
            handleToast({
                message: 'Por favor, carregue todos os Cartões de Cidadão (frente e verso) antes de submeter.',
                type: 'error',
            });
            return;
        }
        
        setIsSubmitting(true);
        
        // Submit proposal (CC documents are already in session)
        router.post(route("proposal.insurance-submit"), { is_draft: false }, {
            preserveState: false,
            preserveScroll: false,
            onSuccess: () => {
                handleToast({
                    message: 'Proposta emitida com sucesso!',
                    type: 'success',
                });
                // Redirect to proposal review page
                router.visit(route('proposal.review'), {
                    preserveState: false,
                    preserveScroll: false,
                });
            },
            onError: (errors) => {
                setIsSubmitting(false);
                console.error('Error submitting proposal:', errors);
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
            },
        });
    };

    return (
        <InsuranceProposalsLayout auth={auth} formTitle="CARREGAR CARTÕES DE CIDADÃO">
            <form onSubmit={submit}>
                <div className="flex flex-col gap-6">
                    <div className="mb-4">
                        <p className="text-sm text-gray-600 mb-2">
                            Por favor, carregue o Cartão de Cidadão (frente e verso) para cada titular.
                            {ccUploadMandatory ? (
                                <span className="text-red-600 font-medium"> Este passo é obrigatório.</span>
                            ) : (
                                <span> Este passo é opcional e pode ser feito mais tarde.</span>
                            )}
                        </p>
                    </div>

                    {titulars.length === 0 ? (
                        <div className="text-center py-8 text-gray-500">
                            <p>Nenhum titular encontrado. Por favor, volte e complete os dados dos titulares.</p>
                        </div>
                    ) : (
                        titulars.map((titular, index) => (
                            <CCUploader
                                key={`${titular.type}_${titular.index}`}
                                titularName={titular.name}
                                titularType={titular.type}
                                titularIndex={titular.index}
                                onUploadSuccess={(side, fileData) => 
                                    handleUploadSuccess(`${titular.type}_${titular.index}`, side, fileData)
                                }
                                onRemove={(side) => 
                                    handleRemove(`${titular.type}_${titular.index}`, side)
                                }
                            />
                        ))
                    )}
                </div>

                <div className="inline-flex mt-8 gap-2">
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
