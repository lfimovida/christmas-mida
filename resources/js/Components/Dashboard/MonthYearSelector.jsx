import React, { useState, useRef, useEffect } from "react";
import { IoMdArrowDropdown } from "react-icons/io";

const MonthYearSelector = ({ onMonthYearSelect, initialMonth, initialYear, className = "" }) => {
    const currentDate = new Date();
    const [selectedMonth, setSelectedMonth] = useState(initialMonth || currentDate.getMonth() + 1);
    const [selectedYear, setSelectedYear] = useState(initialYear || currentDate.getFullYear());
    const [show, setShow] = useState(false);
    const ref = useRef(null);

    const months = [
        { value: 1, label: 'Janeiro' },
        { value: 2, label: 'Fevereiro' },
        { value: 3, label: 'Março' },
        { value: 4, label: 'Abril' },
        { value: 5, label: 'Maio' },
        { value: 6, label: 'Junho' },
        { value: 7, label: 'Julho' },
        { value: 8, label: 'Agosto' },
        { value: 9, label: 'Setembro' },
        { value: 10, label: 'Outubro' },
        { value: 11, label: 'Novembro' },
        { value: 12, label: 'Dezembro' },
    ];

    // Generate years (current year and previous years)
    const currentYear = new Date().getFullYear();
    const startYear = 2020;
    const years = Array.from({ length: currentYear - startYear + 1 }, (_, i) => currentYear - i);

    // Handle closing the dropdown when clicking outside
    useEffect(() => {
        const handleClickOutside = (event) => {
            if (ref.current && !ref.current.contains(event.target)) {
                setShow(false);
            }
        };

        document.addEventListener("mousedown", handleClickOutside);
        return () => {
            document.removeEventListener("mousedown", handleClickOutside);
        };
    }, [ref]);

    // Update when initial values change
    useEffect(() => {
        if (initialMonth) setSelectedMonth(initialMonth);
        if (initialYear) setSelectedYear(initialYear);
    }, [initialMonth, initialYear]);

    const handleSelect = (month, year) => {
        setSelectedMonth(month);
        setSelectedYear(year);
        setShow(false);
        if (onMonthYearSelect && typeof onMonthYearSelect === 'function') {
            onMonthYearSelect(month, year);
        }
    };

    const selectedMonthLabel = months.find(m => m.value === selectedMonth)?.label || '';

    return (
        <div className={`relative inline-block w-full sm:w-auto ${className}`} ref={ref}>
            <div
                className="inline-flex items-center cursor-pointer w-full sm:w-auto rounded-2xl bg-white py-1 px-2 sm:px-3 text-neutral-800 text-xs sm:text-sm"
                style={{
                    boxShadow: "3px 3px 2px #00000059",
                }}
                onClick={() => setShow(!show)}
            >
                <div className="text-xs sm:text-sm truncate">
                    {selectedMonthLabel} {selectedYear}
                </div>
                <IoMdArrowDropdown color="#333333" className="ml-1 flex-shrink-0"></IoMdArrowDropdown>
            </div>

            {show && (
                <div className="absolute z-50 top-full mt-2 left-0 bg-white rounded-lg shadow-lg overflow-hidden min-w-full max-h-96 overflow-y-auto">
                    {years.map((year) => (
                        <div key={year} className="border-b border-neutral-100 last:border-b-0">
                            <div className="px-4 py-2 text-xs font-bold text-primary bg-secondary">
                                {year}
                            </div>
                            {months.map((month) => (
                                <div
                                    key={`${year}-${month.value}`}
                                    onClick={() => handleSelect(month.value, year)}
                                    className={`cursor-pointer px-4 py-2 text-sm hover:bg-secondary ${
                                        selectedMonth === month.value && selectedYear === year
                                            ? 'bg-accent text-accent-foreground' 
                                            : 'text-neutral-800'
                                    }`}
                                >
                                    {month.label}
                                </div>
                            ))}
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
};

export default MonthYearSelector;


