import { useForm } from "@inertiajs/react";
import { useEffect } from "react";
import PrimaryButton from "../PrimaryButton";
import MonetaryInput from "../MonetaryInput";
import NumberInput from "../NumberInput";
import TextAreaInput from "../TextAreaInput";
import PerformanceDatePicker from "./DatePicker";
import { handleToast } from "../toast";

export default function PerformanceAnalysis({ team, teamObjectives, currentAnalysis, currentMonth, currentYear, readonly = false, isHistorical = false, teamMember = null }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        api: currentAnalysis?.api || "",
        rgpds: currentAnalysis?.rgpds || "",
        challenges: currentAnalysis?.challenges || "",
        improvements: currentAnalysis?.improvements || "",
        personal: team,
    });

    // Check if analysis can be edited (not editable after first submission)
    const canEditAnalysis = () => {
        if (!currentAnalysis) return true; // New analysis can always be created
        if (readonly || isHistorical) return false; // Historical or readonly views cannot be edited
        
        // Once submitted, analysis cannot be edited anymore
        return false;
    };

    console.log(team);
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

    const getInitials = (name) => {
        return name.split(' ').map(word => word[0]).join('').toUpperCase().slice(0, 2);
    };

    return (
        <div className="py-12 px-12 bg-white rounded-3xl rounded-tr-none flex flex-col">
            {/* Team Member Info - only show in team view */}
            {teamMember && (
                <div className="mb-6 bg-gray-50 rounded-lg p-6">
                    <div className="flex items-center space-x-4 mb-4">
                        {teamMember.photo ? (
                            <img 
                                src={teamMember.photo} 
                                alt={teamMember.name}
                                className="w-16 h-16 rounded-full object-cover"
                            />
                        ) : (
                            <div className="w-16 h-16 bg-blue-500 rounded-full flex items-center justify-center text-white font-bold text-xl">
                                {getInitials(teamMember.name)}
                            </div>
                        )}
                        
                        <div>
                            <h1 className="text-2xl font-bold text-gray-900">{teamMember.name}</h1>
                            <p className="text-gray-600">{teamMember.role}</p>
                            <p className="text-sm text-gray-500">{teamMember.email}</p>
                        </div>
                    </div>
                </div>
            )}

            {/* Back Button for Historical View */}
            {isHistorical && (
                <div className="mb-6 flex justify-start">
                    <button
                        type="button"
                        onClick={() => window.location.href = route('performance.analysis-personal')}
                        className="px-4 py-2 text-sm text-gray-600 hover:text-gray-800 border border-gray-300 rounded-md hover:bg-gray-50 transition-colors flex items-center gap-2"
                    >
                        <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M10 19l-7-7m0 0l7-7m-7 7h18" />
                        </svg>
                        Voltar à análise atual
                    </button>
                </div>
            )}
            
            {/* Date Picker for Historical Viewing */}
            {(isHistorical || readonly) && (
                <PerformanceDatePicker
                    currentYear={currentYear}
                    currentMonth={currentMonth}
                    onDateChange={handleDateChange}
                />
            )}


            {/* View Historical Button for Current Month */}
            {!isHistorical && !readonly && (
                <div className="mb-6 flex justify-end">
                    <button
                        type="button"
                        onClick={() => window.location.href = route('performance.analysis-historical', { year: currentYear, month: currentMonth })}
                        className="px-4 py-2 text-sm text-blue-600 hover:text-blue-800 border border-blue-300 rounded-md hover:bg-blue-50 transition-colors"
                    >
                        Ver histórico
                    </button>
                </div>
            )}

            {/* Status Indicators */}
            {!isHistorical && (
                <div className="mb-6 p-4 bg-blue-50 border border-blue-200 rounded-lg">
                    <div className="flex items-center justify-between">
                        <div className="flex items-center gap-2">
                            {currentAnalysis ? (
                                <>
                                    <div className="w-3 h-3 bg-green-500 rounded-full"></div>
                                    <p className="text-green-800 text-sm font-medium">
                                        Análise de {currentMonth}/{currentYear} já submetida
                                    </p>
                                    {!canEditAnalysis() && (
                                        <span className="text-red-600 text-xs ml-2">
                                            (Análise finalizada - não pode ser editada)
                                        </span>
                                    )}
                                </>
                            ) : (
                                <>
                                    <div className="w-3 h-3 bg-yellow-500 rounded-full"></div>
                                    <p className="text-yellow-800 text-sm font-medium">
                                        Análise de {currentMonth}/{currentYear} pendente
                                    </p>
                                </>
                            )}
                        </div>
                    </div>
                </div>
            )}

            {/* Historical Status Messages */}
            {isHistorical && !currentAnalysis && (
                <div className="mb-6 p-4 bg-yellow-50 border border-yellow-200 rounded-lg">
                    <p className="text-yellow-800 text-sm">
                        <strong>Nenhuma análise encontrada</strong> para {currentMonth}/{currentYear}
                    </p>
                </div>
            )}

            {isHistorical && currentAnalysis && (
                <div className="mb-6 p-4 bg-green-50 border border-green-200 rounded-lg">
                    <p className="text-green-800 text-sm">
                        <strong>Análise de {currentMonth}/{currentYear}</strong> - Submetida em {new Date(currentAnalysis.created_at).toLocaleDateString('pt-PT')}
                    </p>
                </div>
            )}

            <form onSubmit={submit}>
                <div className={`grid grid-cols-2`}>
                    <div>
                        <MonetaryInput
                            name="api"
                            title="1. INDIQUE O SEU COMPROMISSO EM API"
                            className={`p-4 !placeholder:font-medium  max-w-md`}
                            value={data.api}
                            onChange= {(e) => setData('api', e.target.value)}
                            placeholder="Preencher aqui"
                            errorMessage={errors.api && "Introduza o API"}
                            disabled={readonly}
                        ></MonetaryInput>
                        <br />
                        <NumberInput
                            name="rgpds"
                            value={data.rgpds}
                            title="2. INDIQUE O SEU COMPROMISSO EM RGPDS"
                            className={`p-4 max-w-md !placeholder:font-medium`}
                            placeholder="Preencher aqui"
                            onChange= {(e) => setData('rgpds', e.target.value)}
                            errorMessage={errors.rgpds && "Introduza o compromisso de RGPDs"}
                            disabled={readonly}
                        ></NumberInput>
                        <br />
                    </div>
                    {teamObjectives && (
                        <div className="pl-14">
                            <p>
                                <b>QUAL O OBJETIVO, EM API, DA SUA EQUIPA</b>
                            </p>
                            <p className="text-lf-orange font-bold text-4xl">
                                {teamObjectives.api} APIs
                            </p>
                            <br />
                            <p>
                                <b>QUAL O OBJETIVO, EM ROYALS, DA SUA EQUIPA</b>
                            </p>
                            <p className="text-lf-orange font-bold text-4xl">
                                {teamObjectives.rgpds} RGPDs
                            </p>
                            <br />
                        </div>
                    )}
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
                        disabled={readonly}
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
                        disabled={readonly}
                    />
                    <br />
                    {canEditAnalysis() && (
                        <PrimaryButton
                            disabled={processing}
                            className="mt-5 ml-2 float-end"
                        >
                            {currentAnalysis ? 'Atualizar' : 'Submeter'}
                        </PrimaryButton>
                    )}
                </div>
            </form>
        </div>
    );
}
