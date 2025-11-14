// Focus on the member analysis form
import { useForm } from "@inertiajs/react";
import { useEffect } from "react";
import MonetaryInput from "../MonetaryInput";
import NumberInput from "../NumberInput";
import TextAreaInput from "../TextAreaInput";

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
    const { data, setData, errors } = useForm({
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

    return (
        <div className="flex flex-col">
            {/* Member Analysis Form - Always show */}
            <div className="space-y-6">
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
                        disabled={true}
                    />
                    <MonetaryInput
                        name="credits"
                        title="2. INDIQUE O SEU COMPROMISSO PARA CRÉDITOS, EM EUROS"
                        className={`p-4 !placeholder:font-medium`}
                        value={data.credits}
                        onChange={(e) => setData('credits', e.target.value)}
                        placeholder="Preenche aqui"
                        errorMessage={errors.credits && "Introduza o compromisso para créditos"}
                        disabled={true}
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
                        disabled={true}
                    />
                    <NumberInput
                        name="rgpds"
                        value={data.rgpds}
                        title="4. INDIQUE O NÚMERO DE RGPD'S QUE VAI ANGARIAR"
                        className={`p-4 !placeholder:font-medium`}
                        placeholder="Preenche aqui"
                        onChange={(e) => setData('rgpds', e.target.value)}
                        errorMessage={errors.rgpds && "Introduza o número de RGPDs"}
                        disabled={true}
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
                    disabled={true}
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
                    disabled={true}
                    optional={true}
                />
            </div>
        </div>
    );
}
