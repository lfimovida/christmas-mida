import { useForm } from "@inertiajs/react";
import PrimaryButton from "../PrimaryButton";
import MonetaryInput from "../MonetaryInput";
import NumberInput from "../NumberInput";
import TextAreaInput from "../TextAreaInput";

export default function PerformanceAnalysis({ team, teamObjectives }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        api: "",
        rgpds: "",
        challenges: "",
        improvements: "",
        personal: team,
    });

    console.log(team);
    const submit = (e) => {
        e.preventDefault();
        post(route("performance.personal-analysis-post"));
    };

    return (
        <div className="py-12 px-12 bg-white rounded-3xl rounded-tr-none flex flex-col">
            <form onSubmit={submit}>
                <div className={`grid grid-cols-2`}>
                    <div>
                        <MonetaryInput
                            name="api"
                            title="1. INDIQUE O SEU COMPROMISSO EM API"
                            className={`p-4 !placeholder:font-medium  max-w-md`}
                            onChange= {(e) => setData('api', e.target.value)}
                            placeholder="Preencher aqui"
                            errorMessage={errors.api && "Introduza o API"}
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
                    />
                    <br />
                    <PrimaryButton
                        disabled={processing}
                        className="mt-5 ml-2 float-end"
                    >
                        Submeter
                    </PrimaryButton>
                </div>
            </form>
        </div>
    );
}
