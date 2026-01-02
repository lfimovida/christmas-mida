import FundingProposalsLayout from "@/Layouts/FundingProposalsLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import BackButton from "@/Components/BackButton";
import { useForm, router } from "@inertiajs/react";
import { handleToast } from "@/Components/toast";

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
                // Redirect to process management (new stage)
                router.visit(route('process.stage', { stage: 'Novo' }), {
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
            <div className="inline-flex mt-5">
                <BackButton previousRoute={previousRoute} />
                <form onSubmit={submit}>
                    <PrimaryButton disabled={processing} className="ml-2">
                        Enviar
                    </PrimaryButton>
                </form>
            </div>
        </FundingProposalsLayout>
    );
}
