import PrimaryButton from "../PrimaryButton";
import TextInput from "./TextInput";

export default function AnalisePerformancePessoal() {
    const currentValueAPI = 16671;
    const maxValueAPI = 34000;
    const percentageAPI = (currentValueAPI / maxValueAPI) * 100;

    const currentValueFunding = 160671;
    const maxValueFunding = 375000;
    const percentageFunding = (currentValueFunding / maxValueFunding) * 100;

    return (
        <div className="py-12 px-12 bg-white rounded-3xl rounded-tr-none flex flex-col">
            <div className="grid grid-cols-2">
                <div>
                    <TextInput
                        name="policyHolderNIF"
                        title="1. INDIQUE O SEU COMPROMISSO EM API"
                        className={`bg-lf-blue text-white p-4 max-w-md`}
                        titleColor={"text-gray-600"}
                        isFocused={true}
                    ></TextInput>
                    <br />
                    <TextInput
                        name="policyHolderNIF"
                        title="2. INDIQUE O SEU COMPROMISSO EM RGPDS"
                        className={`bg-lf-blue text-white p-4 max-w-md`}
                        titleColor={"text-gray-600"}
                    ></TextInput>
                    <br />
                </div>
                <div className="pl-14">
                    <p>
                        <b>QUAL O OBJETIVO, EM API, DA SUA EQUIPA</b>
                    </p>
                    <p className="text-lf-orange font-bold text-4xl">
                        21 000 APIs
                    </p>
                    <br />
                    <p>
                        <b>QUAL O OBJETIVO, EM ROYALS, DA SUA EQUIPA</b>
                    </p>
                    <p className="text-lf-orange font-bold text-4xl">8 RGPDs</p>
                    <br />
                </div>
            </div>
            <div>
                <TextInput
                    name="policyHolderNIF"
                    title="3. QUE DESAFIOS/DIFICULDADES SENTIU NO MÊS PASSADO?"
                    className={`bg-lf-blue text-white p-4`}
                    titleColor={"text-gray-600"}
                ></TextInput>
                <br />
                <TextInput
                    name="policyHolderNIF"
                    title="4. O QUE É QUE A L&F PODE FAZER PARA AUMENTAR O SEU SUCESSO?"
                    className={`bg-lf-blue text-white p-4`}
                    titleColor={"text-gray-600"}
                ></TextInput>
                <br />
                <PrimaryButton className="mt-5 ml-2 float-end">
                    Submeter
                </PrimaryButton>
            </div>
        </div>
    );
}
