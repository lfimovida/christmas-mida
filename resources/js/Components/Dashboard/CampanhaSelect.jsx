import React, { useState, useRef, useEffect } from "react";
import { DateRange } from "react-date-range";
import { format } from "date-fns";
import "react-date-range/dist/styles.css"; // Main style file
import "react-date-range/dist/theme/default.css"; // Theme css
import { IoMdArrowDropdown } from "react-icons/io";

const CampanhaSelect = ({ onRangeSelect }) => {
    const [month, setMonth] = useState();

    const months = [
        { label: 'Campanha 1' },
    ]

    const [show, setShow] = useState(false);

    // Handle closing the calendar when clicking outside
    useEffect(() => {

    }, []);

    // Handle date range change
    const handleSelect = (m) => {
        if (m) {
            setMonth(m)
        }
        setShow(!show)
    };

    return (
        <div className="relative inline-block" >
            <div
                className="inline-flex items-center cursor-pointer w-full rounded-2xl bg-white py-1 px-2 text-neutral-800 text-sm"
                style={{
                    boxShadow: "3px 3px 2px #00000059",
                }}
                onClick={() => setShow(!show)}
            >
                <div className="mr-2">{month ? month : 'Campanha'}</div>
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

export default CampanhaSelect;
