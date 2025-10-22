// Focus on the member analysis form
import { useForm } from "@inertiajs/react";
import { useEffect } from "react";
import PrimaryButton from "../PrimaryButton";
import MonetaryInput from "../MonetaryInput";
import NumberInput from "../NumberInput";
import TextAreaInput from "../TextAreaInput";
import SubmissionCards from "./SubmissionCards";
import { handleToast } from "../toast";

export default function MemberAnalysisForm({
    currentAnalysis,
    currentMonth,
    currentYear,
    readonly = true,
    selectedMember = null,
    teamMembers = [],
    auth = null,
    userRole = null
}) {
    const { data, setData, post, processing, errors } = useForm({
        api: currentAnalysis?.api || "",
        credits: currentAnalysis?.credits || "",
        rgpds: currentAnalysis?.rgpds || "",
        recruitment: currentAnalysis?.recruitment || "",
        challenges: currentAnalysis?.challenges || "",
        improvements: currentAnalysis?.improvements || "",
        personal: true, // Always true for member analysis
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

        // Once submitted, analysis cannot be edited anymore
        return false;
    };

    // Check if we should show the form
    const shouldShowForm = () => {
        // For team member view, hide form if analysis is pending
        if (!currentAnalysis) return false;

        // Always show form if analysis exists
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

    return (
        <div className="flex flex-col">
            {/* Submission Cards - show status indicators */}
            {selectedMember && (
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

            {/* Member Analysis Form */}
            {shouldShowForm() && (
                <form onSubmit={submit}>
                    <div>
                        <MonetaryInput
                            name="api"
                            title="1. INDIQUE O SEU COMPROMISSO PARA SEGUROS, EM API"
                            className={`p-4 !placeholder:font-medium`}
                            value={data.api}
                            onChange={(e) => setData('api', e.target.value)}
                            placeholder="Preencher aqui"
                            errorMessage={errors.api && "Introduza o API"}
                            disabled={readonly || currentAnalysis}
                        />
                        <br />
                        <MonetaryInput
                            name="credits"
                            title="2. INDIQUE O SEU COMPROMISSO PARA CRÉDITOS, EM EUROS"
                            className={`p-4 !placeholder:font-medium`}
                            value={data.credits}
                            onChange={(e) => setData('credits', e.target.value)}
                            placeholder="Preencher aqui"
                            errorMessage={errors.credits && "Introduza o compromisso para créditos"}
                            disabled={readonly || currentAnalysis}
                        />
                        <br />
                        <NumberInput
                            name="recruitment"
                            value={data.recruitment}
                            title="3. INDIQUE O NÚMERO DE RECRUTAMENTOS QUE VAI FAZER"
                            className={`p-4 !placeholder:font-medium`}
                            placeholder="Preencher aqui"
                            onChange={(e) => setData('recruitment', e.target.value)}
                            errorMessage={errors.recruitment && "Introduza o número de recrutamentos"}
                            disabled={readonly || currentAnalysis}
                        />
                        <br />
                        <NumberInput
                            name="rgpds"
                            value={data.rgpds}
                            title="4. INDIQUE O NÚMERO DE RGPD'S QUE VAI ANGARIAR"
                            className={`p-4 !placeholder:font-medium`}
                            placeholder="Preencher aqui"
                            onChange={(e) => setData('rgpds', e.target.value)}
                            errorMessage={errors.rgpds && "Introduza o número de RGPDs"}
                            disabled={readonly || currentAnalysis}
                        />
                        <br />
                    </div>
                    <div>
                        <TextAreaInput
                            name="challenges"
                            title="5. QUE DESAFIOS/DIFICULDADES SENTIU NO MÊS PASSADO?"
                            value={data.challenges}
                            className={`p-4 !placeholder:font-medium`}
                            onChange={(e) => setData('challenges', e.target.value)}
                            placeholder="Preencher aqui"
                            errorMessage={errors.challenges && "Introduza os desafios/dificuldades"}
                            disabled={readonly || currentAnalysis}
                        />
                        <br />
                        <TextAreaInput
                            name="improvements"
                            value={data.improvements}
                            title="6. O QUE É QUE A L&F PODE FAZER PARA AUMENTAR O SEU SUCESSO?"
                            className={`p-4 !placeholder:font-medium`}
                            onChange={(e) => setData('improvements', e.target.value)}
                            placeholder="Preencher aqui"
                            errorMessage={errors.improvements && "Introduza as suas sugestões"}
                            disabled={readonly || currentAnalysis}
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
            )}
        </div>
    );
}
