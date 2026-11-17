import React, { useState, useRef, useEffect } from "react";
import { IoMdArrowDropdown } from "react-icons/io";

const YearSelector = ({ onYearSelect, initialYear, className = "" }) => {
    const [selectedYear, setSelectedYear] = useState(initialYear || new Date().getFullYear());
    const [show, setShow] = useState(false);
    const ref = useRef(null);

    // Generate years (current year and previous years)
    const currentYear = new Date().getFullYear();
    const startYear = 2020; // Start from 2020 or adjust as needed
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

    // Update when initialYear changes
    useEffect(() => {
        if (initialYear) {
            setSelectedYear(initialYear);
        }
    }, [initialYear]);

    const handleSelect = (year) => {
        setSelectedYear(year);
        setShow(false);
        if (onYearSelect && typeof onYearSelect === 'function') {
            onYearSelect(year);
        }
    };

    return (
        <div className={`relative inline-block w-full sm:w-auto ${className}`} ref={ref}>
            <button
                type="button"
                aria-expanded={show}
                className="inline-flex items-center cursor-pointer w-full sm:w-auto rounded-full bg-white py-1 px-2 sm:px-3 text-neutral-800 text-xs sm:text-sm text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                style={{
                    boxShadow: "3px 3px 2px #00000059",
                }}
                onClick={() => setShow(!show)}
            >
                <div className="text-xs sm:text-sm truncate">
                    {selectedYear}
                </div>
                <IoMdArrowDropdown color="#333333" className="ml-1 flex-shrink-0"></IoMdArrowDropdown>
            </button>

            {show && (
                <div className="absolute z-50 top-full mt-2 left-0 bg-white rounded-lg shadow-lg overflow-hidden min-w-full max-h-60 overflow-y-auto">
                    {years.map((year) => (
                        <div
                            key={year}
                            onClick={() => handleSelect(year)}
                            className={`cursor-pointer px-4 py-2 text-sm hover:bg-secondary ${
                                selectedYear === year ? 'bg-accent text-accent-foreground' : 'text-neutral-800'
                            }`}
                        >
                            {year}
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
};

export default YearSelector;


