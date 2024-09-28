import { CampaignsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function ProductivityCampaignsCard({ ...props }) {
    const getCampaignsTitle = () => (
        <>
            Campanhas<br></br>de Produtividade
        </>
    );
    return (
        <ResponsibilityCard
            title={getCampaignsTitle()}
            Icon={CampaignsIcon}
            {...props}
        />
    );
}
