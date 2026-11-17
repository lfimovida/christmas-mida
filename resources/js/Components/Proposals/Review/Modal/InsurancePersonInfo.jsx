import { SlArrowDown, SlArrowUp } from "react-icons/sl";
import { useState } from "react";
import InputReadOnly from "../InputReadOnly";
import AreaInputReadOnly from "../AreaInputReadOnly";
import dayjs from "dayjs";

export default function InsurancePersonInfo({ title, person, showFamilyRelationship = false, showHealthFields = true, isCompany = false }) {
    const [showInfo, setShowInfo] = useState(false);

    const getGenderName = (genderId) => {
        const genderMap = {
            1: 'Masculino',
            2: 'Feminino',
            3: 'Outro'
        };
        return genderMap[genderId] || '';
    };

    if (!person) {
        return null;
    }

    return (
        <>
            <div className="flex justify-between">
                <span className="uppercase text-md font-semibold mb-2">
                    {title}{isCompany ? " (Empresa)" : ""}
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
                        value={person?.name || 'N/A'}
                    />

                    <InputReadOnly
                        title="NIF"
                        value={person?.taxpayer_number || 'N/A'}
                    />

                    {!isCompany && (
                        <>
                            <InputReadOnly
                                title="Data de nascimento"
                                value={person?.birth_date ? dayjs(person.birth_date).format("DD/MM/YYYY") : 'N/A'}
                            />
                            <InputReadOnly
                                title="Número do C.C"
                                value={person?.citizen_card || 'N/A'}
                            />
                            <InputReadOnly
                                title="Validade do C.C"
                                value={person?.citizen_card_expiration ? dayjs(person.citizen_card_expiration).format("DD/MM/YYYY") : 'N/A'}
                            />
                            <InputReadOnly
                                title="Nacionalidade"
                                value={person?.citizenship || 'N/A'}
                            />
                            <InputReadOnly title="Género" value={getGenderName(person?.gender_id ?? person?.gender)} />
                        </>
                    )}
                    <InputReadOnly title="Email" value={person?.email || 'N/A'} />
                    <InputReadOnly title="Contacto telefónico" value={person?.phone_number || 'N/A'} />
                    <InputReadOnly title={isCompany ? "MORADA DA SEDE" : "MORADA COMPLETA"} value={person?.address || 'N/A'} />
                    {!isCompany && person?.place_of_birth && <InputReadOnly title="Naturalidade" value={person.place_of_birth} />}
                    <InputReadOnly title="CÓDIGO POSTAL" value={person?.zip_code || 'N/A'} />
                    <InputReadOnly
                        title={isCompany ? "SEDE" : "RESIDÊNCIA"}
                        value={
                            person?.resides_in_portugal === false || person?.resides_in_portugal === 0 || person?.resides_in_portugal === '0'
                                ? (person?.residence_country || '-')
                                : 'Portugal'
                        }
                    />
                    {!isCompany && (
                        <>
                            <InputReadOnly title="ESTADO CIVIL" value={person?.marital_status || 'N/A'} />
                            <InputReadOnly title="PROFISSÃO" value={person?.profession || 'N/A'} />
                        </>
                    )}
                    {!isCompany && showHealthFields && (
                        <>
                            <InputReadOnly title="Peso" value={person?.weight || 'N/A'} />
                            <InputReadOnly title="Altura" value={person?.height || 'N/A'} />
                            <AreaInputReadOnly title="PROBLEMA DE SAÚDE" value={person?.health_issues || ''} />
                        </>
                    )}
                    {showFamilyRelationship && (
                        <InputReadOnly
                            title="GRAU DE PARENTESCO"
                            value={person?.family_relationship?.name || '-'}
                        />
                    )}
                </div>
            )}
        </>
    );
}
