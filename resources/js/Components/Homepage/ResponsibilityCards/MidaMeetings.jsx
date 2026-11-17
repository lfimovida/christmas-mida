import ResponsibilityCard from "../ResponsibilityCard";
import { FaVideo } from "react-icons/fa";
import { useRouteAccess } from "@/Utils/routeAccess";

export default function MidaMeetingsCard() {
    const meetings = useRouteAccess("midaMeetings");
    const finance = useRouteAccess("midaMeetingFinance");
    if (!meetings && !finance) return null;

    return (
        <ResponsibilityCard
            Icon={FaVideo}
            title="Reuniões MIDA"
            onClick={route(meetings ? "mida-meetings.index" : "mida-meetings.finance")}
        />
    );
}
