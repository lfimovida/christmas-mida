import ResponsibilityCard from "../ResponsibilityCard";
import { SlidersHorizontal } from "lucide-react";

// LF-264 (A1/A2/A3) — valores regulatórios do simulador de crédito (escalões de
// IMT, Imposto do Selo, TAEG). CEO/SuperAdmin.
export default function CreditSimulatorSettingsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={SlidersHorizontal}
            title="Simulador de Crédito — Valores"
            onClick={route("admin.credit-simulator-settings.index")}
            {...props}
        />
    );
}
