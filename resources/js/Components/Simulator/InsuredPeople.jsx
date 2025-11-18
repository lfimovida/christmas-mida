import ButtonStyle1 from "./ButtonStyle1";
import TextInput from "../TextInput";
import DateInput from "../DateInput";

export default function InsuredPeople({ formData, onChange }) {
    const handleFieldChange = (fields) => {
        onChange({ ...formData, ...fields });
    };

    return (
        <>
            <div className="mb-4">
                <span className="uppercase text-1xl font-bold text-neutral-800">
                    SELECIONE O NÚMERO DE PESSOAS SEGURAS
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
                        label="2 PESSOA"
                        value={2}
                        active={formData.numberOfInsurances == 2}
                    ></ButtonStyle1>
                </span>
            </div>
            <div className="w-full flex p-8 mb-8 bg-white rounded-3xl">
                <div className="w-1/2 p-4">
                    <p className="text-center">
                        <span className="font-bold bg-lf-blue ml-4 text-white p-3 pl-8 pr-8 rounded-3xl">
                            1 PESSOA SEGURA
                        </span>
                    </p>
                    <div className="flex flex-col space-y-4 bg-lf-blue p-4 mt-8 rounded-3xl">
                        <DateInput
                            title="Data de nascimento da 1º Pessoa Segura"
                            titleColor="text-white"
                            className={`bg-white text-lf-blue p-4 uppercase ${
                                formData.birthDay1Insurance !== "" &&
                                "font-semibold"
                            }`}
                            value={formData.birthDay1Insurance}
                            onChange={(e) =>
                                handleFieldChange({
                                    birthDay1Insurance: e.target.value,
                                })
                            }
                            optional
                        ></DateInput>
                        <TextInput
                            title="Nome da 1º Pessoa Segura"
                            titleColor="text-white"
                            className={`bg-white text-lf-blue p-4 font-semibold uppercase`}
                            value={formData.name1}
                            optional
                            onChange={(e) =>
                                handleFieldChange({ name1: e.target.value })
                            }
                        ></TextInput>
                    </div>
                </div>
                <div className="w-1/2 p-4">
                    <p className="text-center">
                        <span
                            className={`font-bold ml-4 ${
                                formData.numberOfInsurances == 2
                                    ? "bg-lf-blue text-white"
                                    : "bg-gray-100 text-gray-400"
                            }  ml-4 p-3 pl-8 pr-8 rounded-3xl`}
                        >
                            2 PESSOA SEGURA
                        </span>
                    </p>
                    <div
                        className={`${
                            formData.numberOfInsurances == 2
                                ? "bg-lf-blue  text-white"
                                : "bg-gray-100 text-gray-400"
                        } p-4 mt-8 rounded-3xl flex flex-col space-y-4`}
                    >
                        <DateInput
                            title="Data de nascimento da 2º Pessoa Segura"
                            titleColor={`${
                                formData.numberOfInsurances == 2
                                    ? "text-white"
                                    : "text-gray-300"
                            }`}
                            className={`bg-white ${
                                formData.numberOfInsurances == 2
                                    ? "text-lf-blue"
                                    : "text-gray-300"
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
                        ></DateInput>
                        <TextInput
                            title="Nome da 2º Pessoa Segura"
                            titleColor={`${
                                formData.numberOfInsurances == 2
                                    ? "text-white"
                                    : "text-gray-300"
                            }`}
                            className={`bg-white text-lf-blue p-4 font-semibold uppercase`}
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
