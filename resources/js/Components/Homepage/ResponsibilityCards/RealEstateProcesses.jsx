import { HouseIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

/** Entrada «Processos de Imobiliário» (LF-1166) — irmã do cartão Processos de Crédito. */
export default function RealEstateProcessesCard({ ...props }) {
    return <ResponsibilityCard Icon={HouseIcon} title="Processos de Imobiliário" onClick={route("real-estate.processes")} {...props} />;
}
