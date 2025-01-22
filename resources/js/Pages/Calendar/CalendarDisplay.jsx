import { useState, useEffect } from "react";
import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import MonthlyCalendar from "@/Components/MonthlyCalendar";
import { FaPlus } from "react-icons/fa";
import { FaRegStar } from "react-icons/fa";
import { FaRegEye } from "react-icons/fa";
import { IoWarningOutline } from "react-icons/io5";

const HourCard = ({ hour, onClickCallback }) => {
    return (
        <div
            onClick={() => onClickCallback(hour)}
            className="cursor-pointer p-1 border border-lf-blue text-lf-blue bg-white text-center rounded-md"
        >
            {hour}
        </div>
    );
};

export default function CalendarDisplay({ auth }) {
    const [calendarEvents, setCalendarEvents] = useState([]);

    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Calendário"
            title="Calendário"
        >
            <div className="py-10 flex gap-x-5">
                <div className="flex flex-col gap-y-10">
                    <MonthlyCalendar
                        onDateSelected={(date) => console.log(date)}
                        className="rounded-xl"
                    ></MonthlyCalendar>
                    <div className="p-5 flex flex-col gap-y-2 bg-lf-orange text-white text-lg rounded-xl">
                        <span className="font-black ">Objetivo Mensal</span>
                        <span>Financiamentos: 210 000 €</span>
                        <span>API: 21 000 €</span>
                    </div>
                    <div className="p-5 flex flex-col gap-y-2 bg-lf-blue text-lg rounded-xl">
                        <div className="flex justify-between items-center">
                            <FaPlus className="text-lf-orange" />
                            <span className="text-white">Adicionar nota</span>
                            <FaRegStar className="text-lf-orange" />
                        </div>
                    </div>
                </div>
                <div className="bg-white w-full rounded-xl p-5">
                    <div className="flex justify-end">
                        <span className="text-lf-blue text-xs">
                            Adicionar Nota +
                        </span>
                    </div>
                    <div className="inline-flex gap-x-1 items-center">
                        <FaRegEye className="text-lf-blue" />
                        <div className="flex flex-col">
                            <span className="text-xs font-black">De Manhã</span>
                            <span className="text-xs text-gray-400">
                                das 09h00 às 13h00
                            </span>
                        </div>
                    </div>

                    <div className="mt-10 grid grid-cols-4 gap-x-2 gap-y-5">
                        <HourCard hour="09h00" /> <HourCard hour="09h10" />
                        <HourCard hour="09h20" />
                        <HourCard hour="09h30" />
                        <HourCard hour="09h50" />
                        <HourCard hour="10h00" />
                        <HourCard hour="10h10" />
                        <HourCard hour="10h20" />
                    </div>

                    <div className="mt-10 w-full border-t-2 border-lf-blue opacity-50"></div>

                    <div className="mt-5 inline-flex gap-x-1 items-center">
                        <IoWarningOutline className="text-lf-orange" />
                        <div className="flex flex-col">
                            <span className="text-xs font-black">De Tarde</span>
                            <span className="text-xs text-gray-400">
                                das 14h00 às 18h00
                            </span>
                        </div>
                    </div>

                    <div className="mt-10 grid grid-cols-4 gap-x-2 gap-y-5">
                        <HourCard hour="14h00" />
                        <HourCard hour="14h20" />
                        <HourCard hour="14h30" />
                        <HourCard hour="14h50" />
                        <HourCard hour="15h00" />
                        <HourCard hour="15h10" />
                        <HourCard hour="15h20" />
                    </div>

                    <div className="mt-10 w-full border-t-2 border-lf-blue opacity-50"></div>

                    <div className="mt-5 inline-flex gap-x-1 items-center">
                        <FaRegEye className="text-lf-blue" />
                        <span className="text-xs font-black">Em Atraso</span>
                    </div>
                </div>
            </div>
        </GenericResponsibilityLayout>
    );
}
