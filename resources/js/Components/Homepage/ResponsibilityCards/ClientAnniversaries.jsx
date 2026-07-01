import { FaBirthdayCake } from "react-icons/fa";
import ResponsibilityCard from "../ResponsibilityCard";

export default function ClientAnniversariesCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={FaBirthdayCake}
            onClick={route("reminders.anniversaries")}
            title={props.title ? props.title : "Aniversários"}
            {...props}
        />
    );
}
