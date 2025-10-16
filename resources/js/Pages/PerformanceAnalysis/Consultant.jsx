import AnalisePerformanceLayout from "@/Layouts/AnalisePerformanceLayout";
import PerformanceAnalysis from "@/Components/PerformanceAnalysis/Display";
import NavButton from "@/Components/Dashboard/NavButton";
import { router } from "@inertiajs/react";

export default function AnalisePerfromanceConsultant({ auth, reference, currentAnalysis, currentMonth, currentYear, readonly = false, isHistorical = false }) {
    // Render mobile navigation options for Consultant
    const renderMobileOptions = () => {
        return [
            { value: 'personal', label: 'Pessoal', path: '/analise-performance' }
        ];
    };

    return (
        <AnalisePerformanceLayout auth={auth} news={true}>
            {/* Desktop Navigation - xl and above */}
            <div className="hidden xl:flex justify-end">
                <NavButton label="Pessoal" path="performance.analysis-personal" active={reference === 'personal'} />
            </div>

            {/* Mobile Navigation - xl and below */}
            <div className="xl:hidden flex justify-end mb-4">
                <select 
                    value={reference} 
                    onChange={(e) => {
                        const selectedReference = e.target.value;
                        const options = renderMobileOptions();
                        const selectedOption = options.find(opt => opt.value === selectedReference);
                        if (selectedOption) {
                            router.visit(selectedOption.path);
                        }
                    }}
                    className="px-4 py-2 border border-gray-300 rounded-lg bg-white text-gray-700 focus:outline-none focus:ring-2 focus:ring-lf-blue focus:border-transparent min-w-[200px]"
                >
                    {renderMobileOptions().map(option => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </select>
            </div>
            <div className="p-6 lg:py-12 lg:px-12 bg-white rounded-3xl rounded-tr-none">
                <PerformanceAnalysis 
                    team={reference == "team"} 
                    currentAnalysis={currentAnalysis}
                    currentMonth={currentMonth}
                    currentYear={currentYear}
                    readonly={readonly}
                    isHistorical={isHistorical}
                />
            </div>
        </AnalisePerformanceLayout>
    );
}
