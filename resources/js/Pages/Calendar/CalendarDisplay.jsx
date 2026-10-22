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
            className="cursor-pointer p-1 border border-primary text-primary bg-white text-center rounded-lg"
        >
            {hour}
        </div>
    );
};

export default function CalendarDisplay({ auth, monthlyObjective = null }) {
    // TODO: This feature is temporarily showing "coming soon" message
    // The existing implementation is preserved below for future review
    
    // const [calendarEvents, setCalendarEvents] = useState([]);
    
    // // Get monthly objective from props or use defaults
    // const fundingObjective = monthlyObjective?.funding || 210000;
    // const apiObjective = monthlyObjective?.api || 21000;

    return (
        <GenericResponsibilityLayout
            auth={auth}
            headerTitle="Calendário"
            title="Calendário"
        >
            {/* Coming Soon Message */}
            <div className="flex flex-col items-center justify-center min-h-[60vh] py-12">
                <div className="bg-white rounded-2xl p-8 sm:p-12 max-w-2xl w-full text-center shadow-lg">
                    <div className="mb-6">
                        <div className="inline-flex items-center justify-center w-24 h-24 rounded-full bg-accent/10 mb-6">
                            <svg 
                                className="w-12 h-12 text-accent-ink" 
                                fill="none" 
                                stroke="currentColor" 
                                viewBox="0 0 24 24"
                            >
                                <path 
                                    strokeLinecap="round" 
                                    strokeLinejoin="round" 
                                    strokeWidth={2} 
                                    d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" 
                                />
                            </svg>
                        </div>
                    </div>
                    <h1 className="text-3xl sm:text-4xl font-black text-primary mb-4">
                        Em Breve
                    </h1>
                    <p className="text-lg sm:text-xl text-neutral-800 mb-2">
                        Calendário estará disponível em breve.
                    </p>
                </div>
            </div>

            {/* 
            ============================================
            EXISTING IMPLEMENTATION - PRESERVED FOR FUTURE REVIEW
            ============================================
            
            <div className="py-10 flex gap-x-5">
                <div className="flex flex-col gap-y-10">
                    <MonthlyCalendar
                        onDateSelected={() => {}}
                        className="rounded-xl"
                    ></MonthlyCalendar>
                    <div className="p-5 flex flex-col gap-y-2 bg-accent text-accent-foreground text-lg rounded-xl">
                        <span className="font-black ">Objetivo Mensal</span>
                        <span>Financiamentos: {fundingObjective.toLocaleString("de-DE")} €</span>
                        <span>API: {apiObjective.toLocaleString("de-DE")} €</span>
                    </div>
                    <div 
                        className="p-5 flex flex-col gap-y-2 bg-primary text-lg rounded-xl cursor-pointer hover:bg-primary-hover transition-colors"
                        onClick={() => {
                            // Link to coming-soon page for now
                            window.location.href = `${route("coming-soon")}?feature=${encodeURIComponent("Adicionar Nota no Calendário")}`;
                        }}
                    >
                        <div className="flex justify-between items-center">
                            <FaPlus className="text-accent-ink" />
                            <span className="text-white">Adicionar nota</span>
                            <FaRegStar className="text-accent-ink" />
                        </div>
                    </div>
                </div>
                <div className="bg-white w-full rounded-xl p-5">
                    <div className="flex justify-end">
                        <a 
                            href={`${route("coming-soon")}?feature=${encodeURIComponent("Adicionar Nota no Calendário")}`}
                            className="text-primary text-xs cursor-pointer hover:text-accent-ink"
                        >
                            Adicionar Nota +
                        </a>
                    </div>
                    <div className="inline-flex gap-x-1 items-center">
                        <FaRegEye className="text-accent-ink" />
                        <div className="flex flex-col">
                            <span className="text-xs font-black">De Manhã</span>
                            <span className="text-xs text-neutral-600">
                                das 09h00 às 13h00
                            </span>
                        </div>
                    </div>

                    <div className="mt-10 grid grid-cols-4 gap-x-2 gap-y-5">
                        <HourCard hour="07h00" />
                        <HourCard hour="08h00" />
                        <HourCard hour="09h00" />
                        <HourCard hour="10h00" />
                        <HourCard hour="11h00" />
                        <HourCard hour="12h00" />
                        <HourCard hour="13h00" />
                    </div>

                    <div className="mt-10 w-full border-t-2 border-primary opacity-50"></div>

                    <div className="mt-5 inline-flex gap-x-1 items-center">
                        <IoWarningOutline className="text-accent-ink" />
                        <div className="flex flex-col">
                            <span className="text-xs font-black">De Tarde</span>
                            <span className="text-xs text-neutral-600">
                                das 14h00 às 18h00
                            </span>
                        </div>
                    </div>

                    <div className="mt-10 grid grid-cols-4 gap-x-2 gap-y-5">
                        <HourCard hour="14h00" />
                        <HourCard hour="15h00" />
                        <HourCard hour="16h00" />
                        <HourCard hour="17h00" />
                        <HourCard hour="18h00" />
                        <HourCard hour="19h00" />
                        <HourCard hour="20h00" />
                    </div>

                    <div className="mt-10 w-full border-t-2 border-primary opacity-50"></div>

                    <div className="mt-5 inline-flex gap-x-1 items-center">
                        <FaRegEye className="text-accent-ink" />
                        <span className="text-xs font-black">Em Atraso</span>
                    </div>
                </div>
            </div>
            */}
        </GenericResponsibilityLayout>
    );
}
