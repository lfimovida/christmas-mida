import AnalisePerformanceLayout from "@/Layouts/AnalisePerformanceLayout";
import PerformanceAnalysis from "@/Components/PerformanceAnalysis/Display";
import NavButton from "@/Components/Dashboard/NavButton";

export default function AnalisePerfromanceConsultant({ auth, reference, currentAnalysis, currentMonth, currentYear, readonly = false, isHistorical = false }) {
    return (
        <AnalisePerformanceLayout auth={auth} news={true}>

            <div className="flex justify-end">
                <NavButton label="Pessoal" path="performance.analysis-personal" active={reference === 'personal'} />
            </div>

            <PerformanceAnalysis 
                team={reference == "team"} 
                currentAnalysis={currentAnalysis}
                currentMonth={currentMonth}
                currentYear={currentYear}
                readonly={readonly}
                isHistorical={isHistorical}
            />
        </AnalisePerformanceLayout>
    );
}
