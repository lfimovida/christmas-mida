import { useForm } from "@inertiajs/react";
import PrimaryButton from "../PrimaryButton";
import MonetaryInput from "../MonetaryInput";
import NumberInput from "../NumberInput";
import TextAreaInput from "../TextAreaInput";

export default function PerformanceAnalysis({ teamObjectives }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        api: "",
        rgpds: "",
        challenges: "",
        improvements: "",
        personal: true,
    });

    console.log(teamObjectives);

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
                            className={`!bg-lf-blue text-white p-4  font-semibold placeholder:font-medium placeholder:text-white`}
                            titleColor={"text-gray-600"}
                            onChange= {(e) => setData('api', e.target.value)}
                            placeholder="Preencher aqui"
                        ></MonetaryInput>
                        <br />
                        <NumberInput
                            name="rgpds"
                            value={data.rgpds}
                            title="2. INDIQUE O SEU COMPROMISSO EM RGPDS"
                            className={`!bg-lf-blue text-white p-4 max-w-md font-semibold placeholder:font-medium placeholder:text-white`}
                            titleColor={"text-gray-600"}
                            placeholder="Preencher aqui"
                            onChange= {(e) => setData('rgpds', e.target.value)}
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
                        className={`!bg-lf-blue text-white p-4 font-semibold placeholder:font-medium placeholder:text-white`}
                        titleColor={"text-gray-600"}
                        onChange={(e) => setData('challenges', e.target.value)}
                        placeholder="Preencher aqui"
                    />
                    <br />
                    <TextAreaInput
                        name="improvements"
                        value={data.improvements}
                        title="4. O QUE É QUE A L&F PODE FAZER PARA AUMENTAR O SEU SUCESSO?"
                        className={`!bg-lf-blue text-white p-4 font-semibold placeholder:font-medium placeholder:text-white`}
                        titleColor={"text-gray-600"}
                        onChange={(e) => setData('improvements', e.target.value)}
                        placeholder="Preencher aqui"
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
