// Focus on the personal analysis form
import { useForm } from "@inertiajs/react";
import { useEffect } from "react";
import PrimaryButton from "../PrimaryButton";
import MonetaryInput from "../MonetaryInput";
import NumberInput from "../NumberInput";
import TextAreaInput from "../TextAreaInput";
import PerformanceDatePicker from "./DatePicker";
import { handleToast } from "../toast";

export default function PersonalAnalysis({
    currentAnalysis,
    currentMonth,
    currentYear,
    readonly = false,
    isHistorical = false
}) {
    const { data, setData, post, processing, errors } = useForm({
        api: currentAnalysis?.api || "",
        credits: currentAnalysis?.credits || "",
        rgpds: currentAnalysis?.rgpds || "",
        recruitment: currentAnalysis?.recruitment || "",
        challenges: currentAnalysis?.challenges || "",
        improvements: currentAnalysis?.improvements || "",
        personal: true, // Always true for personal analysis
    });

    // Reset form data when currentAnalysis changes
    useEffect(() => {
        setData({
            api: currentAnalysis?.api || "",
            credits: currentAnalysis?.credits || "",
            rgpds: currentAnalysis?.rgpds || "",
            recruitment: currentAnalysis?.recruitment || "",
            challenges: currentAnalysis?.challenges || "",
            improvements: currentAnalysis?.improvements || "",
            personal: true,
        });
    }, [currentAnalysis]);

    // Check if analysis can be edited
    const canEditAnalysis = () => {
        if (!currentAnalysis) return true; // New analysis can always be created
        if (readonly) return false; // Readonly views cannot be edited
        if (isHistorical) return false; // Historical analysis cannot be edited

        // Once submitted, analysis cannot be edited anymore
        return false;
    };

    // Check if we should show the form
    const shouldShowForm = () => {
        // For historical analysis, only show form if analysis exists
        if (isHistorical) return currentAnalysis !== null;

        // For current analysis, always show the form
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
                            onClick={() => window.location.href = route('performance.analysis.personal')}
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

            {/* Personal Analysis Status Alert */}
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

            {/* Personal Analysis Form */}
            {shouldShowForm() && (
                <form onSubmit={submit} className="space-y-6">
                    {/* Primeira linha: Perguntas 1 e 2 */}
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <MonetaryInput
                            name="api"
                            title="1. INDIQUE O SEU COMPROMISSO PARA SEGUROS, EM API"
                            className={`p-4 !placeholder:font-medium`}
                            value={data.api}
                            onChange={(e) => setData('api', e.target.value)}
                            placeholder="Preenche aqui"
                            errorMessage={errors.api && "Introduza o API"}
                            disabled={readonly || isHistorical || currentAnalysis}
                        />
                        <MonetaryInput
                            name="credits"
                            title="2. INDIQUE O SEU COMPROMISSO PARA CRÉDITOS, EM EUROS"
                            className={`p-4 !placeholder:font-medium`}
                            value={data.credits}
                            onChange={(e) => setData('credits', e.target.value)}
                            placeholder="Preenche aqui"
                            errorMessage={errors.credits && "Introduza o compromisso para créditos"}
                            disabled={readonly || isHistorical || currentAnalysis}
                        />
                    </div>

                    {/* Segunda linha: Perguntas 3 e 4 */}
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <NumberInput
                            name="recruitment"
                            value={data.recruitment}
                            title="3. INDIQUE O NÚMERO DE RECRUTAMENTOS QUE VAI FAZER"
                            className={`p-4 !placeholder:font-medium`}
                            placeholder="Preenche aqui"
                            onChange={(e) => setData('recruitment', e.target.value)}
                            errorMessage={errors.recruitment && "Introduza o número de recrutamentos"}
                            disabled={readonly || isHistorical || currentAnalysis}
                        />
                        <NumberInput
                            name="rgpds"
                            value={data.rgpds}
                            title="4. INDIQUE O NÚMERO DE RGPD'S QUE VAI ANGARIAR"
                            className={`p-4 !placeholder:font-medium`}
                            placeholder="Preenche aqui"
                            onChange={(e) => setData('rgpds', e.target.value)}
                            errorMessage={errors.rgpds && "Introduza o número de RGPDs"}
                            disabled={readonly || isHistorical || currentAnalysis}
                        />
                    </div>

                    {/* Terceira linha: Pergunta 5 */}
                    <TextAreaInput
                        name="challenges"
                        title="5. QUE DESAFIOS/DIFICULDADES SENTIU NO MÊS PASSADO?"
                        value={data.challenges}
                        className={`p-4 !placeholder:font-medium`}
                        onChange={(e) => setData('challenges', e.target.value)}
                        placeholder="Preenche aqui"
                        errorMessage={errors.challenges && "Introduza os desafios/dificuldades"}
                        disabled={readonly || isHistorical || currentAnalysis}
                        optional={true}
                    />

                    {/* Quarta linha: Pergunta 6 */}
                    <TextAreaInput
                        name="improvements"
                        value={data.improvements}
                        title="6. O QUE É QUE A L&F PODE FAZER PARA AUMENTAR O SEU SUCESSO?"
                        className={`p-4 !placeholder:font-medium`}
                        onChange={(e) => setData('improvements', e.target.value)}
                        placeholder="Preenche aqui"
                        errorMessage={errors.improvements && "Introduza as suas sugestões"}
                        disabled={readonly || isHistorical || currentAnalysis}
                        optional={true}
                    />

                    {/* Botões */}
                    {canEditAnalysis() && (
                        <div className="flex justify-end gap-3">
                            <button
                                type="button"
                                onClick={() => {
                                    setData({
                                        api: "",
                                        credits: "",
                                        rgpds: "",
                                        recruitment: "",
                                        challenges: "",
                                        improvements: "",
                                        personal: true,
                                    });
                                }}
                                className="px-6 py-3 bg-lf-orange text-white font-semibold rounded-lg hover:bg-orange-600 transition-colors"
                            >
                                LIMPAR
                            </button>
                            <PrimaryButton
                                disabled={processing}
                                className="px-6 py-3"
                            >
                                SUBMETER
                            </PrimaryButton>
                        </div>
                    )}
                </form>
            )}
        </div>
    );
}
