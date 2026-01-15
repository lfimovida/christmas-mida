import { SlArrowDown, SlArrowUp } from "react-icons/sl";
import { useState } from "react";
import InputReadOnly from "../InputReadOnly";
import AreaInputReadOnly from "../AreaInputReadOnly";
import dayjs from "dayjs";

export default function InsurancePersonInfo({ title, person }) {
    const [showInfo, setShowInfo] = useState(false);

    const getGenderName = (genderId) => {
        const genderMap = {
            1: 'Masculino',
            2: 'Feminino',
            3: 'Outro'
        };
        return genderMap[genderId] || '';
    };
    return (
        <>
            <div className="flex justify-between">
                <span className="uppercase text-md font-semibold mb-2">
                    {title}
                </span>
                {!showInfo && (
                    <SlArrowDown onClick={() => setShowInfo(!showInfo)} />
                )}
                {showInfo && (
                    <SlArrowUp onClick={() => setShowInfo(!showInfo)} />
                )}
            </div>

            {showInfo && (
                <div className="flex flex-col space-y-2">
                    <InputReadOnly
                        title="NOME COMPLETO"
                        value={person.name}
                    />

                    <InputReadOnly
                        title="NIF"
                        value={person.taxpayer_number}
                    />

                    <InputReadOnly
                        title="Data de nascimento"
                        value={person.birth_date ? dayjs(person.birth_date).format("DD/MM/YYYY") : ''}
                    />
                    <InputReadOnly
                        title="Número do C.C"
                        value={person.citizen_card || ''}
                    />
                    <InputReadOnly
                        title="Validade do C.C"
                        value={person.citizen_card_expiration ? dayjs(person.citizen_card_expiration).format("DD/MM/YYYY") : ''}
                    />
                    <InputReadOnly
                        title="Nacionalidade"
                        value={person.citizenship}
                    />
                    <InputReadOnly title="Género" value={getGenderName(person.gender_id)} />
                    <InputReadOnly title="Email" value={person.email} />
                    <InputReadOnly title="Contato Telefónico" value={person.phone_number} />
                    <InputReadOnly title="MORADA COMPLETA" value={person.address} />
                    <InputReadOnly title="CÓDIGO POSTAL" value={person.zip_code} />
                    <InputReadOnly title="ESTADO CIVIL" value={person.marital_status} />
                    <InputReadOnly title="PROFISSÃO" value={person.profession} />
                    <InputReadOnly title="Peso" value={person.weight} />
                    <InputReadOnly title="Altura" value={person.height} />
                    <AreaInputReadOnly title="PROBLEMA DE SAÚDE" value={person.health_issues} />
                </div>
            )}
        </>
    );
}
