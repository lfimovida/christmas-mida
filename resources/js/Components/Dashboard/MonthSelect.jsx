import React, { useState, useRef, useEffect } from "react";
import { DateRange } from "react-date-range";
import { format } from "date-fns";
import "react-date-range/dist/styles.css"; // Main style file
import "react-date-range/dist/theme/default.css"; // Theme css
import { IoMdArrowDropdown } from "react-icons/io";

// `value` (opcional): o mês já aplicado (ex.: lido do URL), para o selector não
// mostrar «Mês» com números filtrados depois de recarregar a página.
const MonthSelect = ({ onRangeSelect, className, value }) => {
    const [month, setMonth] = useState(value);

    const months = [
        { label: 'JAN' },
        { label: 'FEV' },
        { label: 'MAR' },
        { label: 'ABR' },
        { label: 'MAI' },
        { label: 'JUN' },
        { label: 'JUL' },
        { label: 'AGO' },
        { label: 'SET' },
        { label: 'OUT' },
        { label: 'NOV' },
        { label: 'DEZ' }
    ]

    const [show, setShow] = useState(false);

    const ref = useRef(null);

    // Handle closing the calendar when clicking outside
    useEffect(() => {
        const handleClickOutside = (event) => {
            if (ref.current && !ref.current.contains(event.target)) {
                setShow(false); // Close calendar
            }
        };

        // Bind the event listener
        document.addEventListener("mousedown", handleClickOutside);

        return () => {
            // Unbind the event listener on cleanup
            document.removeEventListener("mousedown", handleClickOutside);
        };
    }, [ref]);


    // Handle date range change
    const handleSelect = (m) => {
        if (m) {
            setMonth(m);
            // Call onRangeSelect callback if provided
            if (onRangeSelect && typeof onRangeSelect === 'function') {
                onRangeSelect(m);
            }
        }
        setShow(!show);
    };

    return (
        <div className="relative inline-block" >
            <div
                className={"inline-flex items-center cursor-pointer w-full rounded-2xl bg-white py-1 px-2 text-neutral-800 text-sm " + className}
                style={{
                    boxShadow: "3px 3px 2px #00000059",
                }}
                onClick={() => setShow(!show)}
            >
                <div className="mr-2">{month ? month : 'Mês'}</div>
                <IoMdArrowDropdown color="#00A4DF"></IoMdArrowDropdown>
            </div>

            {/* Calendar Dropdown */}
            {show && (
                <div className="absolute z-50 bg-white p-4">
                    {months.map((item) => (
                        <p key={item.label} onClick={() => handleSelect(item.label)} className="cursor-pointer text-xs mb-2 hover:text-accent-ink">
                            {item.label}
                        </p>
                    ))}
                </div>
            )}
        </div>
    );
};

export default MonthSelect;
