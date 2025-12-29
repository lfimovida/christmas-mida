import { HouseIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function HousesCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={HouseIcon}
            title="Casas"
            onClick={route("admin.houses.index")}
            {...props}
        />
    );
}





