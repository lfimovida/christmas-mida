import { WalletIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function WalletsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={WalletIcon}
            title="Carteiras"
            onClick={
                props.specificRoute
                    ? route(props.specificRoute)
                    : route("dashboard.wallets")
            }
            {...props}
        />
    );
}
