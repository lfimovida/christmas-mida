import React, { useState, useRef, useEffect } from "react";
import { DateRange } from "react-date-range";
import { format } from "date-fns";
import "react-date-range/dist/styles.css"; // Main style file
import "react-date-range/dist/theme/default.css"; // Theme css
import { IoMdArrowDropdown } from "react-icons/io";

const DateRangePicker = ({ onRangeSelect }) => {
    const [state, setState] = useState([
        {
            startDate: new Date(),
            endDate: new Date(),
            key: "selection",
        },
    ]);

    const [showCalendar, setShowCalendar] = useState(false);
    const ref = useRef(null);

    // Handle closing the calendar when clicking outside
    useEffect(() => {
        const handleClickOutside = (event) => {
            if (ref.current && !ref.current.contains(event.target)) {
                setShowCalendar(false); // Close calendar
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
    const handleSelect = (ranges) => {
        setState([ranges.selection]);
        if (onRangeSelect) {
            onRangeSelect(ranges.selection); // Optionally pass selected range to parent component
        }
    };

    return (
        <div className="relative inline-block" ref={ref}>
            <div
                className="inline-flex items-center cursor-pointer w-full rounded-3xl bg-white py-1 px-2 text-gray-700 text-sm"
                style={{
                    boxShadow: "3px 3px 2px #00000059",
                }}
                onClick={() => setShowCalendar(!showCalendar)}
            >
                <div style={{ fontSize: 10 }}>
                    {`${format(state[0].startDate, "dd/MM/yyyy")} - ${format(
                        state[0].endDate,
                        "dd/MM/yyyy"
                    )}`}
                </div>
                <IoMdArrowDropdown color="#00A4DF"></IoMdArrowDropdown>
            </div>

            {/* Calendar Dropdown */}
            {showCalendar && (
                <div className="absolute z-50">
                    <DateRange
                        editableDateInputs={true}
                        onChange={handleSelect}
                        moveRangeOnFirstSelection={false}
                        ranges={state}
                    />
                </div>
            )}
        </div>
    );
};

export default DateRangePicker;
