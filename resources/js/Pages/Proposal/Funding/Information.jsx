import FundingProposalsLayout from "@/Layouts/FundingProposalsLayout";
import { Link } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";

export default function FundingInformation({ auth }) {
    return (
        <FundingProposalsLayout auth={auth}>
            <div className="flex flex-col gap-5">
                <span className="text-lf-blue uppercase font-bold">
                    DOCUMENTOS - FINANCIAMENTO
                </span>
                <span className="text-normal text-black">
                    TODOS ESTES DOCUMENTOS DEVEM SER ASSINADOS E INSERIDOS POR
                    ESTA VIA, ALGUMA DÚVIDA CONTACTE PELO GERAL@LFIMOVIDA.PT OU
                    912653866
                </span>
            </div>
            <Link href={route("proposal.business-sector")}>
                <SecondaryButton>Anterior</SecondaryButton>
            </Link>

            <Link href={route("proposal.first-holder")}>
                <PrimaryButton className="mt-5 ml-2">Seguinte</PrimaryButton>
            </Link>
        </FundingProposalsLayout>
    );
}
