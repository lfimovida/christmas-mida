import React, { useState } from "react";
import dayjs from "dayjs";

const Calendar = () => {
    const [currentMonth, setCurrentMonth] = useState(dayjs());

    const daysOfWeek = ["S", "T", "Q", "Q", "S", "S", "D"];
    const daysInMonth = currentMonth.daysInMonth();
    const firstDayOfMonth = currentMonth.startOf("month").day();

    const changeMonth = (direction) => {
        setCurrentMonth(currentMonth.add(direction, "month"));
    };

    const renderDays = () => {
        const days = [];
        for (let i = 0; i < firstDayOfMonth; i++) {
            days.push(<div key={`empty-${i}`} className="flex-1"></div>);
        }
        for (let day = 1; day <= daysInMonth; day++) {
            days.push(
                <div
                    key={day}
                    className="flex justify-center items-center w-10 h-10 rounded-full hover:bg-blue-100 cursor-pointer"
                >
                    <span>{day}</span>
                </div>
            );
        }
        return days;
    };

    return (
        <div className="p-4">
            <div className="flex justify-between items-center mb-4">
                <button
                    onClick={() => changeMonth(-1)}
                    className="text-primary hover:underline"
                >
                    &lt;
                </button>
                <span className="font-bold">
                    {currentMonth.format("MMM YYYY").toUpperCase()}
                </span>
                <button
                    onClick={() => changeMonth(1)}
                    className="text-primary hover:underline"
                >
                    &gt;
                </button>
            </div>
            <div className="grid grid-cols-7 gap-y-2">
                {daysOfWeek.map((day) => (
                    <div key={day} className="text-center font-bold">
                        {day}
                    </div>
                ))}
                {renderDays()}
            </div>
            <div className="mt-4 flex justify-center">
                <button className="bg-primary text-white px-4 py-2 rounded-lg hover:bg-primary-hover">
                    + Adicionar Nota ⭐
                </button>
            </div>
        </div>
    );
};

export default Calendar;
