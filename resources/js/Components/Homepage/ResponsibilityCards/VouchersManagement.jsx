import { GiftIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function VouchersManagementCard({ ...props }) {
    return (
        <ResponsibilityCard
            title="Gerir Vouchers"
            Icon={GiftIcon}
            onClick={route("vouchers.manage")}
            {...props}
        />
    );
}








