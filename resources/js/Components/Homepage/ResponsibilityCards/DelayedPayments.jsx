import { DelayedPaymentsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function DelayedPaymentsCard({ ...props }) {
    const getTitle = () => (
        <>
            Pagamentos em<br></br>Atraso
        </>
    );
    return (
        <ResponsibilityCard
            Icon={DelayedPaymentsIcon}
            title={getTitle()}
            onClick={props.onClick || `${route("coming-soon")}?feature=${encodeURIComponent("Pagamentos em Atraso")}`}
            {...props}
        />
    );
}
