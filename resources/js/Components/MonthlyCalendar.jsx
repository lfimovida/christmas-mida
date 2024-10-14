import React, { useState } from "react";
import { Calendar } from "react-date-range";
import "react-date-range/dist/styles.css"; // Main style file
import "react-date-range/dist/theme/default.css"; // Theme CSS

const MonthlyCalendar = ({ onDateSelected, ...props }) => {
    // Set the initial state to the current date
    const [currentDate, setCurrentDate] = useState(new Date());

    return (
        <Calendar
            date={currentDate}
            onChange={(date) => {
                setCurrentDate(date);
                onDateSelected(date);
            }} // Update date when clicked
            shownDate={currentDate} // Display the current selected month
            showMonthAndYearPickers={false} // Disable month/year dropdown pickers
            {...props}
        />
    );
};

export default MonthlyCalendar;
