import NavButton from "@/Components/Dashboard/NavButton";
import AnalisePerformancePessoal from "@/Components/AnalisePerformance/AnalisePerformancePessoal";

export default function ConsultantDashboard({ role, reference, resultados }) {

    return (
        <>
            <p><small>Indica os teus objetivos para este mês</small></p>
            <div className="flex justify-end">
                <NavButton label="Pessoal" path="dashboard" active={true} />
            </div>

            <AnalisePerformancePessoal />
        </>
    );
}
