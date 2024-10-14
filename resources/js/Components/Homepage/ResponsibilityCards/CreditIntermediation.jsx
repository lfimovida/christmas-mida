import { DocumentsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function CreditIntermediationCard({ ...props }) {
    const getTitle = () => (
        <>
            Intermediação de<br></br>Crédito (Formulário)
        </>
    );

    return (
        <ResponsibilityCard
            Icon={DocumentsIcon}
            title={getTitle()}
            {...props}
        />
    );
}
