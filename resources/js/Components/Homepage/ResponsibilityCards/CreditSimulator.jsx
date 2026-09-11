import { Calculator } from "lucide-react";
import ResponsibilityCard from "../ResponsibilityCard";

// LF-264 — simulador de crédito interno, visível em TODOS os perfis (como o
// manual): qualquer colaborador pode preparar uma estimativa rápida.
export default function CreditSimulatorCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={Calculator}
            title="Simulador de Crédito"
            onClick={route("credit-simulator.internal")}
            {...props}
        />
    );
}
