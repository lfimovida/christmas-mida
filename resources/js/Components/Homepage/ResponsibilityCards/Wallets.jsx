import { WalletIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function WalletsCard({ ...props }) {
    const baseRoute = props.specificRoute || "dashboard.wallets";
    const walletsUrl = route(baseRoute, { mode: 'god' });
    
    return (
        <ResponsibilityCard
            Icon={WalletIcon}
            title="Carteiras"
            onClick={walletsUrl}
            {...props}
        />
    );
}
