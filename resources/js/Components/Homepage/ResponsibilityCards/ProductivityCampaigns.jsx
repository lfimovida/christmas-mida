import { GiftIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function ProductivityCampaignsCard({ ...props }) {
    const getTitle = () => (
        <>
            Campanhas<br></br>de Produtividade
        </>
    );
    return (
        <ResponsibilityCard
            title={getTitle()}
            Icon={GiftIcon}
            {...props}
        />
    );
}
