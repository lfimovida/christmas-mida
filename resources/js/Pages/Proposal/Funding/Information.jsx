import FundingProposalsLayout from "@/Layouts/FundingProposalsLayout";
import { Link } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import BackButton from "@/Components/BackButton";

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
            <BackButton previousRoute={previousRoute} />

            <Link href={route("proposal.first-holder")}>
                <PrimaryButton className="mt-5 ml-2">Seguinte</PrimaryButton>
            </Link>
        </FundingProposalsLayout>
    );
}
