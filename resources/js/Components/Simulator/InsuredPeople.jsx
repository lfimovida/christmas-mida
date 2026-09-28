import ButtonStyle1 from "./ButtonStyle1";
import TextInput from "../TextInput";
import DateInput from "../DateInput";

// `errors` (LF-100259): { birthDay1Insurance?, birthDay2Insurance? } — a
// mensagem de cada data sai por baixo do respectivo título.
// `ageLimits` ({ min, max }, LF-1153): limites que o servidor aplica antes de
// chamar a seguradora, ditos debaixo da data de nascimento — como o simulador
// de Acidentes Pessoais faz. Valem nos DOIS formulários, público e interno
// (decisão do André, 22/09/2026): uma cotação fora dos limites de subscrição
// não é emitível, e quem cota tem de o saber antes de a mostrar ao cliente.
export default function InsuredPeople({ formData, onChange, errors = {}, ageLimits = null }) {
    const handleFieldChange = (fields) => {
        onChange({ ...formData, ...fields });
    };

    return (
        <>
            <div className="mb-4">
                <span className="uppercase text-base md:text-xl lg:text-1xl font-bold text-primary flex flex-col md:flex-row items-start md:items-center gap-2 md:gap-4">
                    <span>SELECIONE O NÚMERO DE PESSOAS SEGURAS</span>
                    <div className="flex flex-wrap gap-2">
                    <ButtonStyle1
                        click={(ref) =>
                            handleFieldChange({ numberOfInsurances: ref })
                        }
                        label="1 PESSOA"
                        value={1}
                        active={true}
                    ></ButtonStyle1>
                    <ButtonStyle1
                        click={(ref) => {
                            if (formData.numberOfInsurances == 2) {
                                handleFieldChange({
                                    numberOfInsurances: 1,
                                    name2: "",
                                    birthDay2Insurance: "",
                                });
                            } else {
                                handleFieldChange({ numberOfInsurances: ref });
                            }
                        }}
                        label="2 PESSOAS"
                        value={2}
                        active={formData.numberOfInsurances == 2}
                    ></ButtonStyle1>
                    </div>
                </span>
            </div>
            <div className="w-full flex flex-col md:flex-row p-4 md:p-8 mb-6 md:mb-8 bg-white rounded-2xl">
                <div className="w-full md:w-1/2 p-2 md:p-4">
                    <p className="text-center">
                        <span className="font-bold bg-primary text-white p-2 md:p-3 px-4 md:pl-8 md:pr-8 rounded-2xl inline-block">
                            1.ª PESSOA SEGURA
                        </span>
                    </p>
                    <div className="flex flex-col space-y-4 bg-primary p-4 mt-8 rounded-2xl [&_[aria-live]]:text-red-300">
                        <DateInput
                            title="Data de nascimento da 1.ª Pessoa Segura"
                            titleColor="text-white"
                            className={`bg-white text-primary p-4 uppercase ${
                                formData.birthDay1Insurance !== "" &&
                                "font-semibold"
                            }`}
                            value={formData.birthDay1Insurance}
                            onChange={(e) =>
                                handleFieldChange({
                                    birthDay1Insurance: e.target.value,
                                })
                            }
                            errorMessage={errors.birthDay1Insurance}
                            optional
                        ></DateInput>
                        {ageLimits && (
                            <small className="text-white/80 text-xs block">
                                Idade entre {ageLimits.min} e {ageLimits.max} anos
                            </small>
                        )}
                        <TextInput
                            title="Nome da 1.ª Pessoa Segura"
                            titleColor="text-white"
                            className={`bg-white text-primary p-4 font-semibold uppercase`}
                            value={formData.name1}
                            optional
                            onChange={(e) =>
                                handleFieldChange({ name1: e.target.value })
                            }
                        ></TextInput>
                    </div>
                </div>
                <div className="w-full md:w-1/2 p-2 md:p-4">
                    <p className="text-center">
                        <span
                            className={`font-bold ${
                                formData.numberOfInsurances == 2
                                    ? "bg-primary text-white"
                                    : "bg-neutral-50 text-neutral-600"
                            } p-2 md:p-3 px-4 md:pl-8 md:pr-8 rounded-2xl inline-block`}
                        >
                            2.ª PESSOA SEGURA
                        </span>
                    </p>
                    <div
                        className={`${
                            formData.numberOfInsurances == 2
                                ? "bg-primary  text-white [&_[aria-live]]:text-red-300"
                                : "bg-neutral-50 text-neutral-600"
                        } p-4 mt-8 rounded-2xl flex flex-col space-y-4`}
                    >
                        <DateInput
                            title="Data de nascimento da 2.ª Pessoa Segura"
                            titleColor={`${
                                formData.numberOfInsurances == 2
                                    ? "text-white"
                                    : "text-neutral-600"
                            }`}
                            className={`bg-white ${
                                formData.numberOfInsurances == 2
                                    ? "text-primary"
                                    : "text-neutral-600"
                            } p-4 uppercase ${
                                formData.birthDay2Insurance !== "" &&
                                "font-semibold"
                            }`}
                            disabled={
                                formData.numberOfInsurances == 2 ? false : true
                            }
                            optional
                            onChange={(e) =>
                                handleFieldChange({
                                    birthDay2Insurance: e.target.value,
                                })
                            }
                            value={formData.birthDay2Insurance}
                            errorMessage={errors.birthDay2Insurance}
                        ></DateInput>
                        <TextInput
                            title="Nome da 2.ª Pessoa Segura"
                            titleColor={`${
                                formData.numberOfInsurances == 2
                                    ? "text-white"
                                    : "text-neutral-600"
                            }`}
                            className={`bg-white text-primary p-4 font-semibold uppercase`}
                            disabled={
                                formData.numberOfInsurances == 2 ? false : true
                            }
                            optional
                            onChange={(e) =>
                                handleFieldChange({ name2: e.target.value })
                            }
                            value={formData.name2}
                        ></TextInput>
                    </div>
                </div>
            </div>
        </>
    );
}
