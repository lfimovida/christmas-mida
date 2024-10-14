import { CalendarIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function CalendarCard({ ...props }) {
    return (
        <ResponsibilityCard Icon={CalendarIcon} title="Calendário"             onClick={route("calendar")}
        {...props} />
    );
}
