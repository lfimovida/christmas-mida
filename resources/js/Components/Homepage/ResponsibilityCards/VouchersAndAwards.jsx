import { GiftIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function VouchersAndAwardsCard({ ...props }) {
    const getTitle = () => (
        <>
            Vouchers<br></br>e Prémios
        </>
    );
    return (
        <ResponsibilityCard
            Icon={GiftIcon}
            title={getTitle()}
            onClick={route("vouchers")}
            {...props}
        />
    );
}
