import { SlArrowDown, SlArrowUp } from "react-icons/sl";
import { useState } from "react";
import InputReadOnly from "../InputReadOnly";
import dayjs from "dayjs";

export default function FundingHolderInfo({ title, person }) {
    const [showInfo, setShowInfo] = useState(false);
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
                        title="Data de nascimento"
                        value={dayjs(person.birth_date).format("DD/MM/YYYY")}
                    />
                    <InputReadOnly title="Email" value={person.email} />
                </div>
            )}
        </>
    );
}
