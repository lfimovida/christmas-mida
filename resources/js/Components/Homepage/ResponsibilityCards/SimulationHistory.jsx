import { FaHistory } from "react-icons/fa";
import ResponsibilityCard from "../ResponsibilityCard";

// LF-100572 — the internal simulation history (LF-1404) for people with a
// team. Unlike «Ver Simulações» it never hides for credit-only profiles: the
// page shows them their credit simulations.
export default function SimulationHistoryCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={FaHistory}
            title={props.title ? props.title : <>Histórico de<br></br>Simulações</>}
            onClick={route("simulations.history")}
            {...props}
        />
    );
}
