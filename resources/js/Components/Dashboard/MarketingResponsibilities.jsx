import ResponsibilityContainer from "./ResponsibilityContainer";
import ResponsibilitiesCard from "./ResponsibilitiesCard";
import { AnnouncementsIcon, CampaignsIcon } from "@/Components/Icons";

export default function MarketingResponsibilities({ isOpen }) {
    const getCampaignsTitle = () => (
        <>
            Campanhas<br></br>de Produtividade
        </>
    );
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <ResponsibilitiesCard title="Anúncios" Icon={AnnouncementsIcon} />
            <ResponsibilitiesCard
                title={getCampaignsTitle()}
                Icon={CampaignsIcon}
            />
        </ResponsibilityContainer>
    );
}
