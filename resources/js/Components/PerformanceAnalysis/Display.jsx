import { useForm } from "@inertiajs/react";
import { useEffect } from "react";
import PrimaryButton from "../PrimaryButton";
import MonetaryInput from "../MonetaryInput";
import NumberInput from "../NumberInput";
import TextAreaInput from "../TextAreaInput";
import PerformanceDatePicker from "./DatePicker";
import SubmissionCards from "./SubmissionCards";
import { handleToast } from "../toast";

export default function PerformanceAnalysis({ team, teamObjectives, currentAnalysis, currentMonth, currentYear, readonly = false, isHistorical = false, isViewingAsSupervisor = false, isTeamMemberView = false, selectedMember = null, teamMembers = [], auth = null, userRole = null }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        api: currentAnalysis?.api || "",
        rgpds: currentAnalysis?.rgpds || "",
        challenges: currentAnalysis?.challenges || "",
        improvements: currentAnalysis?.improvements || "",
        personal: team,
    });

    // Reset form data when currentAnalysis changes (when switching users)
    useEffect(() => {
        setData({
            api: currentAnalysis?.api || "",
            rgpds: currentAnalysis?.rgpds || "",
            challenges: currentAnalysis?.challenges || "",
            improvements: currentAnalysis?.improvements || "",
            personal: team,
        });
    }, [currentAnalysis, team]);

    // Check if analysis can be edited (not editable after first submission)
    const canEditAnalysis = () => {
        if (!currentAnalysis) return true; // New analysis can always be created
        if (readonly) return false; // Readonly views cannot be edited
        if (isHistorical) return false; // Historical analysis cannot be edited
        
        // Once submitted, analysis cannot be edited anymore
        return false;
    };

    // Check if we should show the form or just a pending message
    const shouldShowForm = () => {
        // For team analysis in TeamMemberView context, hide form if analysis is pending
        if (isTeamMemberView && !currentAnalysis) return false;
        
        // For historical personal analysis, only show form if analysis exists
        if (isHistorical && !team) return currentAnalysis !== null;
        
        // For personal analysis (team=false), always show the form
        if (!team) return true;
        
        // For team analysis, if viewing as supervisor, only show form if analysis is submitted
        if (isViewingAsSupervisor) return currentAnalysis !== null;
        
        // For team analysis, if not submitted and not viewing as supervisor, don't show form
        if (!currentAnalysis) return false;
        
        // If submitted, show form
        return true;
    };

    const submit = (e) => {
        e.preventDefault();
        if (canEditAnalysis()) {
            post(route("performance.personal-analysis-post"), {
                onSuccess: () => {
                    const message = currentAnalysis ? 'Análise atualizada com sucesso!' : 'Análise submetida com sucesso!';
                    handleToast({ 
                        message: message, 
                        type: 'success',
                        description: `Performance de ${currentMonth}/${currentYear} registada`
                    });
                },
                onError: (errors) => {
                    handleToast({ 
                        message: 'Erro ao submeter análise', 
                        type: 'error',
                        description: 'Verifique os dados inseridos e tente novamente'
                    });
                }
            });
        }
    };

    const handleDateChange = (year, month) => {
        if (isHistorical) {
            window.location.href = route('performance.analysis-historical', { year, month });
        }
    };

    return (
        <div className="flex flex-col">
            {/* Back Button for Historical View */}
            {isHistorical && (
                <div>
                    <div className="flex-col lg:flex lg:flex-row lg:justify-between space-y-5 lg:space-y-0">
                        <button
                            type="button"
                            onClick={() => window.location.href = route('performance.analysis-personal')}
                            className="px-4 py-2 w-full lg:w-auto text-sm text-gray-600 hover:text-gray-800 border border-gray-300 rounded-md hover:bg-gray-50 transition-colors flex items-center gap-2"
                        >
                            <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M10 19l-7-7m0 0l7-7m-7 7h18" />
                            </svg>
                            Voltar à análise atual
                        </button>
                        <div>
                            <div className="w-full lg:w-48">
                                <PerformanceDatePicker
                                    currentYear={currentYear}
                                    currentMonth={currentMonth}
                                    onDateChange={handleDateChange}
                                />
                            </div>
                        </div>
                    </div>
                </div>
            )}
            
            {/* View Historical Button for Current Month */}
            {!isHistorical && !readonly && (
                <div className="flex justify-end">
                    <button
                        type="button"
                        onClick={() => window.location.href = route('performance.analysis-historical', { year: currentYear, month: currentMonth })}
                        className="px-4 py-2 text-sm text-lf-blue border border-lf-blue rounded-md transition-colors"
                    >
                        Ver histórico
                    </button>
                </div>
            )}

            {/* Personal Analysis Status Alert - show in personal view and historical */}
            {!isTeamMemberView && (
                <div className={`my-6 p-4 rounded-lg border ${currentAnalysis ? 'bg-lf-green/10 border-lf-green/30' : 'bg-lf-orange/10 border-lf-orange/30'}`}>
                    <div className="flex items-center gap-3">
                        <div className={`w-4 h-4 rounded-full ${currentAnalysis ? 'bg-lf-green' : 'bg-lf-orange'}`}></div>
                        <div>
                            <p className={`text-sm font-semibold text-gray-900`}>
                                {currentAnalysis ? `Análise de ${currentMonth}/${currentYear} já submetida` : `Análise de ${currentMonth}/${currentYear} pendente`}
                            </p>
                            {currentAnalysis && (
                                <p className="text-gray-900 text-xs mt-1">
                                    {isHistorical ? `Submetida em ${new Date(currentAnalysis.created_at).toLocaleDateString('pt-PT')}` : 'Análise finalizada - não pode ser editada'}
                                </p>
                            )}
                            {!currentAnalysis && (
                                <p className="text-gray-900 text-xs mt-1">
                                    {isHistorical ? 'Nenhuma análise encontrada para este período' : 'Complete o formulário abaixo para submeter'}
                                </p>
                            )}
                        </div>
                    </div>
                </div>
            )}

            {/* Submission Cards - only show in team member view (includes status indicators) */}
            {isTeamMemberView && selectedMember && (
                <div className="mb-6">
                    <SubmissionCards 
                        selectedMember={selectedMember}
                        teamMembers={teamMembers}
                        auth={auth}
                        userRole={userRole}
                        currentAnalysis={currentAnalysis}
                        currentMonth={currentMonth}
                        currentYear={currentYear}
                    />
                </div>
            )}

            {shouldShowForm() && (
                <form onSubmit={submit}>
                    <div>
                        <MonetaryInput
                            name="api"
                            title="1. INDIQUE O SEU COMPROMISSO EM API"
                            className={`p-4 !placeholder:font-medium`}
                            value={data.api}
                            onChange= {(e) => setData('api', e.target.value)}
                            placeholder="Preencher aqui"
                            errorMessage={errors.api && "Introduza o API"}
                            disabled={readonly || isHistorical || (!team && currentAnalysis)}
                        ></MonetaryInput>
                        <br />
                        <NumberInput
                            name="rgpds"
                            value={data.rgpds}
                            title="2. INDIQUE O SEU COMPROMISSO EM RGPDS"
                            className={`p-4 !placeholder:font-medium`}
                            placeholder="Preencher aqui"
                            onChange= {(e) => setData('rgpds', e.target.value)}
                            errorMessage={errors.rgpds && "Introduza o compromisso de RGPDs"}
                            disabled={readonly || isHistorical || (!team && currentAnalysis)}
                        ></NumberInput>
                        <br />
                    </div>
                    <div>
                        <TextAreaInput
                            name="challenges"
                            title="3. QUE DESAFIOS/DIFICULDADES SENTIU NO MÊS PASSADO?"
                            value={data.challenges}
                            className={`p-4 !placeholder:font-medium`}
                            onChange={(e) => setData('challenges', e.target.value)}
                            placeholder="Preencher aqui"
                            errorMessage={errors.challenges && "Introduza os desafios/dificuldades"}
                            disabled={readonly || isHistorical || (!team && currentAnalysis)}
                        />
                        <br />
                        <TextAreaInput
                            name="improvements"
                            value={data.improvements}
                            title="4. O QUE É QUE A L&F PODE FAZER PARA AUMENTAR O SEU SUCESSO?"
                            className={`p-4 !placeholder:font-medium`}
                            onChange={(e) => setData('improvements', e.target.value)}
                            placeholder="Preencher aqui"
                            errorMessage={errors.improvements && "Introduza as suas sugestões"}
                            disabled={readonly || isHistorical || (!team && currentAnalysis)}
                        />
                        <br />
                        {canEditAnalysis() && !isViewingAsSupervisor && (
                            <PrimaryButton
                                disabled={processing}
                                className="mt-5 ml-2 float-end"
                            >
                                {currentAnalysis ? 'Atualizar' : 'Submeter'}
                            </PrimaryButton>
                        )}
                    </div>
                </form>
            )}
        </div>
    );
}
