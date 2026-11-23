import React, { useState } from "react";
import { Calendar } from "react-date-range";
import { pt } from "date-fns/locale";
import "react-date-range/dist/styles.css"; // Main style file
import "react-date-range/dist/theme/default.css"; // Theme CSS
import dayjs from "dayjs"; // Import dayjs for date formatting

const MonthlyCalendar = ({ onDateSelected, ...props }) => {
    // Set the initial state to the current date
    const [currentDate, setCurrentDate] = useState(new Date());

    const events = [
        { date: "2025-02-19", color: "orange" },
        { date: "2024-02-25", color: "blue" },
    ];

    const dayContentRenderer = (date) => {
        const formattedDate = dayjs(date).format("YYYY-MM-DD");

        // Check if this date has an event
        const event = events.find(event => event.date === formattedDate);

        return (
            <div style={{ position: "relative", textAlign: "center" }}>
                {/* Default day number (preserves original styling) */}
                <span>{date.getDate()}</span>
                {event && (
                <div
                    style={{
                        position: "absolute",
                        top: "2px", // Move dot below the number
                        left: "50%",
                        transform: "translateX(-50%)", // Center horizontally
                        width: "8px",
                        height: "8px",
                        backgroundColor: 'orange', // Dynamic event color
                        borderRadius: "50%",
                        zIndex: 10, // Keeps dot above background styles
                    }}
                ></div>
            )}


            </div>
        );
    };


    return (
        <Calendar
            locale={pt}
            date={currentDate}
            onChange={(date) => {
                setCurrentDate(date);
                onDateSelected(date);
            }} // Update date when clicked
            shownDate={currentDate} // Display the current selected month
            showMonthAndYearPickers={false} // Disable month/year dropdown pickers
            dayContentRenderer={dayContentRenderer} // Add event dots on specific days
            {...props}
        />
    );
};

export default MonthlyCalendar;
