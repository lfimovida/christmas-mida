import FundingProposalsLayout from "@/Layouts/FundingProposalsLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import BackButton from "@/Components/BackButton";
import { useForm, router } from "@inertiajs/react";
import { handleToast } from "@/Components/toast";
import { saveDraftFromSession, isLocalStorageAvailable } from "@/Utils/draftStorage";

export default function Emit({ auth, month, previousRoute }) {
    const { post, processing } = useForm({});
    
    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.funding-emit-post"), {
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
                const errorMessage = errors.error || errors.general || errors.message || 'Por favor, tente novamente.';
                handleToast({
                    message: 'Erro ao submeter proposta',
                    type: 'error',
                    description: errorMessage,
                });
            },
        });
    };

    return (
        <FundingProposalsLayout auth={auth}>
            <div className="flex flex-col gap-5">
                <span className="text-primary uppercase font-bold">
                    Propostas de {month}
                </span>
                <span className="text-normal text-black">
                    Clique em enviar para terminar
                </span>
            </div>
            <div className="flex flex-wrap gap-2 mt-5">
                <BackButton previousRoute={previousRoute} />
                <SecondaryButton 
                    type="button" 
                    onClick={async (e) => {
                        e.preventDefault();
                        if (!isLocalStorageAvailable()) {
                            handleToast({
                                message: 'O armazenamento local não está disponível. Não é possível guardar rascunhos.',
                                type: 'error',
                            });
                            return;
                        }
                        
                        try {
                            await saveDraftFromSession();
                            handleToast({
                                message: 'Rascunho guardado localmente com sucesso!',
                                type: 'success',
                            });
                        } catch (error) {
                            handleToast({
                                message: 'Erro ao guardar rascunho: ' + error.message,
                                type: 'error',
                            });
                        }
                    }}
                    disabled={processing}
                >
                    Guardar Rascunho
                </SecondaryButton>
                <form onSubmit={submit}>
                    <PrimaryButton disabled={processing} className="ml-2">
                        Enviar
                    </PrimaryButton>
                </form>
            </div>
        </FundingProposalsLayout>
    );
}
