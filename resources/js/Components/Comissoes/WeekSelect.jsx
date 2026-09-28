import React, { useState, useRef, useEffect } from "react";
import { DateRange } from "react-date-range";
import { format } from "date-fns";
import "react-date-range/dist/styles.css"; // Main style file
import "react-date-range/dist/theme/default.css"; // Theme css
import { IoMdArrowDropdown } from "react-icons/io";

const WeekSelect = ({ onRangeSelect, className }) => {
    const [week, setWeek] = useState();

    const weeks = [
        { label: 'Semana 1' },
        { label: 'Semana 2' },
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
            setWeek(m)
        }
        setShow(!show)
    };

    return (
        <div className="relative inline-block" >
            <div
                className={"inline-flex items-center cursor-pointer w-full rounded-2xl bg-primary py-1 px-2 text-white text-sm " + className}
                onClick={() => setShow(!show)}
            >
                <div className="mr-2">{week ? week : 'Semana'}</div>
                <IoMdArrowDropdown color="#FFF"></IoMdArrowDropdown>
            </div>

            {/* Calendar Dropdown */}
            {show && (
                <div className="absolute z-50 bg-white p-4">
                    {weeks.map((item) => (
                        <p key={item.label} onClick={() => handleSelect(item.label)} className="cursor-pointer text-xs mb-2 hover:text-accent-ink">
                            {item.label}
                        </p>
                    ))}
                </div>
            )}
        </div>
    );
};

export default WeekSelect;
