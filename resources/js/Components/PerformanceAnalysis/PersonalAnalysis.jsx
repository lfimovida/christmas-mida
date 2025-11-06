// Focus on the personal analysis form
import { useForm } from "@inertiajs/react";
import { useEffect, useState } from "react";
import PrimaryButton from "../PrimaryButton";
import MonetaryInput from "../MonetaryInput";
import NumberInput from "../NumberInput";
import TextAreaInput from "../TextAreaInput";
import PerformanceDatePicker from "./DatePicker";
import { handleToast } from "../toast";
import Modal from "../Modal";

export default function PersonalAnalysis({
    currentAnalysis,
    currentMonth,
    currentYear,
    readonly = false,
    isHistorical = false
}) {
    const [showConfirmModal, setShowConfirmModal] = useState(false);
    const [validationErrors, setValidationErrors] = useState({});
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

    // Check if analysis can be edited (within 24 hours of submission)
    const canEditAnalysis = () => {
        if (!currentAnalysis) return true; // New analysis can always be created
        if (readonly) return false; // Readonly views cannot be edited
        if (isHistorical) return false; // Historical analysis cannot be edited

        // Check if submitted within last 24 hours
        if (currentAnalysis?.submitted_at) {
            const submittedAt = new Date(currentAnalysis.submitted_at);
            const now = new Date();
            const hoursSinceSubmission = (now - submittedAt) / (1000 * 60 * 60);

            // Allow editing if submitted within last 24 hours
            return hoursSinceSubmission < 24;
        }

        // If no submitted_at, allow editing
        return true;
    };

    // Check if analysis is within editing period (24 hours)
    const isWithinEditingPeriod = () => {
        if (!currentAnalysis?.submitted_at) return false;
        const submittedAt = new Date(currentAnalysis.submitted_at);
        const now = new Date();
        const hoursSinceSubmission = (now - submittedAt) / (1000 * 60 * 60);
        return hoursSinceSubmission < 24;
    };

    // Get remaining editing time in hours
    const getRemainingEditingTime = () => {
        if (!currentAnalysis?.submitted_at) return null;
        const submittedAt = new Date(currentAnalysis.submitted_at);
        const now = new Date();
        const hoursSinceSubmission = (now - submittedAt) / (1000 * 60 * 60);
        const remainingHours = 24 - hoursSinceSubmission;
        return remainingHours > 0 ? Math.ceil(remainingHours) : 0;
    };

    // Check if we should show the form
    const shouldShowForm = () => {
        // For historical analysis, only show form if analysis exists
        if (isHistorical) return currentAnalysis !== null;

        // For current analysis, always show the form
        return true;
    };

    // Validate required fields before showing confirmation modal
    const validateRequiredFields = () => {
        const validationErrors = {};
        let hasErrors = false;

        // Validate API (required, numeric, > 0) - exact same structure as inputs 3 and 4
        const apiValue = data.api ? String(data.api).trim() : '';
        if (!apiValue || apiValue === '') {
            validationErrors.api = 'Introduza o API';
            hasErrors = true;
        } else {
            // Clean and parse the value (for monetary inputs, we need to handle formatting)
            const cleanedApi = apiValue.replace(/[^\d,.-]/g, '').replace(',', '.');
            const apiNum = parseFloat(cleanedApi);
            if (isNaN(apiNum) || apiNum <= 0) {
                validationErrors.api = 'Introduza o API';
                hasErrors = true;
            }
        }

        // Validate Credits (required, numeric, >= 0) - exact same structure as inputs 3 and 4
        const creditsValue = data.credits ? String(data.credits).trim() : '';
        if (!creditsValue || creditsValue === '') {
            validationErrors.credits = 'Introduza o compromisso para créditos';
            hasErrors = true;
        } else {
            // Clean and parse the value (for monetary inputs, we need to handle formatting)
            const cleanedCredits = creditsValue.replace(/[^\d,.-]/g, '').replace(',', '.');
            const creditsNum = parseFloat(cleanedCredits);
            if (isNaN(creditsNum) || creditsNum < 0) {
                validationErrors.credits = 'Introduza o compromisso para créditos';
                hasErrors = true;
            }
        }

        // Validate RGPDs (required, numeric, >= 0)
        const rgpdsValue = data.rgpds ? String(data.rgpds).trim() : '';
        if (!rgpdsValue || rgpdsValue === '') {
            validationErrors.rgpds = 'Introduza o número de RGPDs';
            hasErrors = true;
        } else {
            const rgpdsNum = parseInt(rgpdsValue);
            if (isNaN(rgpdsNum) || rgpdsNum < 0) {
                validationErrors.rgpds = 'Introduza o número de RGPDs';
                hasErrors = true;
            }
        }

        // Validate Recruitment (required, numeric, >= 0)
        const recruitmentValue = data.recruitment ? String(data.recruitment).trim() : '';
        if (!recruitmentValue || recruitmentValue === '') {
            validationErrors.recruitment = 'Introduza o número de recrutamentos';
            hasErrors = true;
        } else {
            const recruitmentNum = parseInt(recruitmentValue);
            if (isNaN(recruitmentNum) || recruitmentNum < 0) {
                validationErrors.recruitment = 'Introduza o número de recrutamentos';
                hasErrors = true;
            }
        }

        return { validationErrors, hasErrors };
    };

    const handleSubmitClick = (e) => {
        e.preventDefault();
        if (canEditAnalysis()) {
            // Clear previous validation errors
            setValidationErrors({});

            // Validate required fields first (same as inputs 3 and 4)
            const { validationErrors: errors, hasErrors } = validateRequiredFields();

            if (hasErrors) {
                // Set validation errors to show below inputs
                setValidationErrors(errors);

                // Scroll to first error field
                const firstErrorKey = Object.keys(errors)[0];
                const firstErrorField = document.querySelector(`[name="${firstErrorKey}"]`);
                if (firstErrorField) {
                    firstErrorField.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    firstErrorField.focus();
                }
                return;
            }

            // All required fields are valid, show confirmation modal
            setShowConfirmModal(true);
        }
    };

    const confirmSubmit = () => {
        setShowConfirmModal(false);
        // Clear validation errors before submitting
        setValidationErrors({});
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
    };

    const formatCurrency = (value) => {
        if (!value) return '0,00 €';
        return parseFloat(value).toLocaleString('pt-PT', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        }) + ' €';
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
            <div className={`my-6 p-4 rounded-lg border ${currentAnalysis ? (isWithinEditingPeriod() ? 'bg-lf-blue/10 border-lf-blue/30' : 'bg-lf-green/10 border-lf-green/30') : 'bg-lf-orange/10 border-lf-orange/30'}`}>
                <div className="flex items-center gap-3">
                    <div className={`w-4 h-4 rounded-full ${currentAnalysis ? (isWithinEditingPeriod() ? 'bg-lf-blue' : 'bg-lf-green') : 'bg-lf-orange'}`}></div>
                    <div className="flex-1">
                        <p className={`text-sm font-semibold text-gray-900`}>
                            {currentAnalysis
                                ? isWithinEditingPeriod()
                                    ? `Análise de ${currentMonth}/${currentYear} submetida - pode editar`
                                    : `Análise de ${currentMonth}/${currentYear} já submetida`
                                : `Análise de ${currentMonth}/${currentYear} pendente`
                            }
                        </p>
                        {currentAnalysis && (
                            <p className="text-gray-900 text-xs mt-1">
                                {isHistorical
                                    ? `Submetida em ${new Date(currentAnalysis.created_at).toLocaleDateString('pt-PT')}`
                                    : isWithinEditingPeriod()
                                        ? `Submetida em ${new Date(currentAnalysis.submitted_at).toLocaleString('pt-PT')} - Pode editar por mais ${getRemainingEditingTime()} hora(s)`
                                        : `Submetida em ${new Date(currentAnalysis.submitted_at).toLocaleString('pt-PT')} - Período de edição expirado`
                                }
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
                <form onSubmit={handleSubmitClick} className="space-y-6">
                    {/* Primeira linha: Perguntas 1 e 2 */}
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <MonetaryInput
                            name="api"
                            title="1. INDIQUE O SEU COMPROMISSO PARA SEGUROS, EM API"
                            className={`p-4 !placeholder:font-medium`}
                            value={data.api}
                            onChange={(e) => {
                                setData('api', e.target.value);
                                // Clear validation error when user starts typing
                                if (validationErrors.api) {
                                    setValidationErrors(prev => {
                                        const newErrors = { ...prev };
                                        delete newErrors.api;
                                        return newErrors;
                                    });
                                }
                            }}
                            placeholder="Preenche aqui"
                            errorMessage={(validationErrors.api || errors.api) && (validationErrors.api || "Introduza o API")}
                            disabled={readonly || isHistorical || !canEditAnalysis()}
                        />
                        <MonetaryInput
                            name="credits"
                            title="2. INDIQUE O SEU COMPROMISSO PARA CRÉDITOS, EM EUROS"
                            className={`p-4 !placeholder:font-medium`}
                            value={data.credits}
                            onChange={(e) => {
                                setData('credits', e.target.value);
                                // Clear validation error when user starts typing
                                if (validationErrors.credits) {
                                    setValidationErrors(prev => {
                                        const newErrors = { ...prev };
                                        delete newErrors.credits;
                                        return newErrors;
                                    });
                                }
                            }}
                            placeholder="Preenche aqui"
                            errorMessage={(validationErrors.credits || errors.credits) && (validationErrors.credits || "Introduza o compromisso para créditos")}
                            disabled={readonly || isHistorical || !canEditAnalysis()}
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
                            onChange={(e) => {
                                setData('recruitment', e.target.value);
                                if (validationErrors.recruitment) {
                                    setValidationErrors(prev => {
                                        const newErrors = { ...prev };
                                        delete newErrors.recruitment;
                                        return newErrors;
                                    });
                                }
                            }}
                            errorMessage={(validationErrors.recruitment || errors.recruitment) && (validationErrors.recruitment || "Introduza o número de recrutamentos")}
                            disabled={readonly || isHistorical || !canEditAnalysis()}
                        />
                        <NumberInput
                            name="rgpds"
                            value={data.rgpds}
                            title="4. INDIQUE O NÚMERO DE RGPD'S QUE VAI ANGARIAR"
                            className={`p-4 !placeholder:font-medium`}
                            placeholder="Preenche aqui"
                            onChange={(e) => {
                                setData('rgpds', e.target.value);
                                if (validationErrors.rgpds) {
                                    setValidationErrors(prev => {
                                        const newErrors = { ...prev };
                                        delete newErrors.rgpds;
                                        return newErrors;
                                    });
                                }
                            }}
                            errorMessage={(validationErrors.rgpds || errors.rgpds) && (validationErrors.rgpds || "Introduza o número de RGPDs")}
                            disabled={readonly || isHistorical || !canEditAnalysis()}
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
                        disabled={readonly || isHistorical || !canEditAnalysis()}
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
                        disabled={readonly || isHistorical || !canEditAnalysis()}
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
                                className="px-6 py-3 bg-lf-orange text-white font-semibold text-xs uppercase tracking-widest rounded-lg hover:bg-orange-600 transition-colors"
                            >
                                LIMPAR
                            </button>
                            <PrimaryButton
                                disabled={processing}
                                className="px-6 py-3"
                            >
                                {currentAnalysis ? 'ATUALIZAR' : 'SUBMETER'}
                            </PrimaryButton>
                        </div>
                    )}
                </form>
            )}

            {/* Confirmation Modal */}
            <Modal show={showConfirmModal} onClose={() => setShowConfirmModal(false)} maxWidth="2xl">
                <div className="p-6">
                    <h2 className="text-xl font-bold text-lf-blue mb-4">
                        Confirmar Submissão da Análise de Performance
                    </h2>
                    <p className="text-sm text-gray-600 mb-6">
                        Por favor, confirme os dados antes de submeter a análise de {currentMonth}/{currentYear}:
                    </p>

                    <div className="space-y-4 mb-6 max-h-96 overflow-y-auto">
                        <div className="grid grid-cols-2 gap-4">
                            <div className="bg-gray-50 p-3 rounded">
                                <p className="text-xs text-gray-500 mb-1">1. Compromisso API</p>
                                <p className="text-sm font-semibold">{formatCurrency(data.api)}</p>
                            </div>
                            <div className="bg-gray-50 p-3 rounded">
                                <p className="text-xs text-gray-500 mb-1">2. Compromisso Créditos</p>
                                <p className="text-sm font-semibold">{formatCurrency(data.credits)}</p>
                            </div>
                            <div className="bg-gray-50 p-3 rounded">
                                <p className="text-xs text-gray-500 mb-1">3. Recrutamentos</p>
                                <p className="text-sm font-semibold">{data.recruitment || '0'}</p>
                            </div>
                            <div className="bg-gray-50 p-3 rounded">
                                <p className="text-xs text-gray-500 mb-1">4. RGPDs</p>
                                <p className="text-sm font-semibold">{data.rgpds || '0'}</p>
                            </div>
                        </div>
                        {data.challenges && (
                            <div className="bg-gray-50 p-3 rounded">
                                <p className="text-xs text-gray-500 mb-1">5. Desafios/Dificuldades</p>
                                <p className="text-sm">{data.challenges}</p>
                            </div>
                        )}
                        {data.improvements && (
                            <div className="bg-gray-50 p-3 rounded">
                                <p className="text-xs text-gray-500 mb-1">6. Sugestões para L&F</p>
                                <p className="text-sm">{data.improvements}</p>
                            </div>
                        )}
                    </div>

                    {currentAnalysis && isWithinEditingPeriod() && (
                        <div className="mb-4 p-3 bg-lf-blue/10 border border-lf-blue/30 rounded">
                            <p className="text-xs text-lf-blue">
                                <strong>Nota:</strong> Esta análise já foi submetida anteriormente. Ao confirmar, irá atualizar os dados existentes.
                            </p>
                        </div>
                    )}

                    <div className="flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => setShowConfirmModal(false)}
                            className="px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-md hover:bg-gray-50 transition-colors"
                        >
                            Cancelar
                        </button>
                        <PrimaryButton
                            onClick={confirmSubmit}
                            disabled={processing}
                            className="px-6 py-2"
                        >
                            {processing ? 'A submeter...' : (currentAnalysis ? 'Confirmar Atualização' : 'Confirmar Submissão')}
                        </PrimaryButton>
                    </div>
                </div>
            </Modal>
        </div>
    );
}
