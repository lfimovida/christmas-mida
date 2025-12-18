import InsuranceProposalsLayout from "@/Layouts/InsuranceProposalsLayout";
import CCUploader from "@/Components/Proposals/CCUploader";
import PrimaryButton from "@/Components/PrimaryButton";
import BackButton from "@/Components/BackButton";
import { useState, useEffect } from "react";
import { router, usePage } from "@inertiajs/react";
import SuccessPopup from "@/Components/Proposals/SuccessPopup";
import { handleToast } from "@/Components/toast";

export default function CCUpload({ auth, previousRoute, titulars = [], proposal_submitted = false, ccUploadMandatory = true }) {
    const { flash } = usePage().props;
    const [showSuccessPopup, setShowSuccessPopup] = useState(false);
    const [uploadedFiles, setUploadedFiles] = useState({});

    // Check for proposal submission success
    useEffect(() => {
        if (flash?.proposal_submitted || flash?.success || proposal_submitted) {
            setShowSuccessPopup(true);
        }
    }, [flash, proposal_submitted]);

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
        
        // Show popup immediately when form is submitted
        // This ensures it shows before any redirect happens
        setShowSuccessPopup(true);
        
        // Submit proposal (CC documents are already in session)
        router.post(route("proposal.insurance-submit"), {}, {
            preserveState: true, // Preserve state so popup can stay visible
            preserveScroll: true,
            only: [], // CRITICAL: Empty array prevents Inertia from reloading props/navigating
            onBefore: () => {
                // Show popup before request starts
                setShowSuccessPopup(true);
            },
            onSuccess: (page) => {
                // Ensure popup is shown
                setShowSuccessPopup(true);
                // Prevent any navigation by stopping the response processing
                // The only: [] should prevent navigation, but we ensure popup stays
            },
            onError: (errors) => {
                // Hide popup on error
                setShowSuccessPopup(false);
                console.error('Error submitting proposal:', errors);
                // Show error toast with specific error message if available
                const errorMessage = errors.general || errors.message || 'Por favor, tente novamente.';
                handleToast({
                    message: 'Erro ao submeter proposta',
                    type: 'error',
                    description: errorMessage,
                });
            },
        });
    };

    return (
        <InsuranceProposalsLayout auth={auth} formTitle="CARREGAR CARTÕES DE CIDADÃO">
            <SuccessPopup
                isOpen={showSuccessPopup}
                onClose={() => {
                    setShowSuccessPopup(false);
                    // Navigate to business sector after popup closes
                    router.visit(route('proposal.business-sector'), {
                        preserveState: false,
                        preserveScroll: false,
                    });
                }}
            />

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

                <div className="inline-flex mt-8">
                    <BackButton previousRoute={previousRoute} />
                    <PrimaryButton type="submit" className="ml-2">
                        Enviar Proposta
                    </PrimaryButton>
                </div>
            </form>
        </InsuranceProposalsLayout>
    );
}
