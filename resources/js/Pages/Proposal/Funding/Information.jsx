import FundingProposalsLayout from "@/Layouts/FundingProposalsLayout";
import { Link, router } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import BackButton from "@/Components/BackButton";
import { handleToast } from "@/Components/toast";
import { saveDraftFromSession, isLocalStorageAvailable } from "@/utils/draftStorage";

export default function FundingInformation({ auth, previousRoute }) {
    return (
        <FundingProposalsLayout auth={auth}>
            <div className="flex flex-col gap-5">
                <span className="text-primary uppercase font-bold">
                    DOCUMENTOS - FINANCIAMENTO
                </span>
                <span className="text-normal text-black">
                    Todos estes documentos devem ser assinados e inseridos por
                    esta via, alguma dúvida contacte pelo email
                    geral@lfimovida.pt ou 912653866
                </span>
            </div>
            <div className="flex gap-2 mt-5">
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
                >
                    Guardar Rascunho
                </SecondaryButton>
                <Link href={route("proposal.first-holder")}>
                    <PrimaryButton className="ml-2">Seguinte</PrimaryButton>
                </Link>
            </div>
        </FundingProposalsLayout>
    );
}
