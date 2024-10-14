import { ReceiptIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function InvoiceReceiptAcademyCard({ ...props }) {
    const getTitle = () => (
        <>
            Fatura/Recibo<br></br>(inscritos da academia)
        </>
    );
    return (
        <ResponsibilityCard
            Icon={ReceiptIcon}
            title={getTitle()}
            {...props}
        />
    );
}
