import React, { useState, useRef, useEffect } from "react";
import { DateRange } from "react-date-range";
import { format, parse } from "date-fns";
import { pt } from "date-fns/locale";
import "react-date-range/dist/styles.css"; // Main style file
import "react-date-range/dist/theme/default.css"; // Theme css
import { IoMdArrowDropdown } from "react-icons/io";

/**
 * "Desde sempre" has to travel to a list as a real range — the credit lists apply
 * no date filter of their own, so an open end would show everything while the
 * counter showed one month. The bounds are therefore deliberately wide, and a
 * chip reading "01/01/2000 - 31/12/2100" would look like a bug rather than like
 * the choice the user made. Recognised here and named instead.
 */
export const isUnboundedRange = (start, end) =>
    start instanceof Date && end instanceof Date &&
    start.getFullYear() <= 2000 && end.getFullYear() >= 2100;

/**
 * @param {string} overrideLabel - Optional. Replaces the date range on the chip
 *   while the block has no range of its own and the page scope is not a month
 *   (e.g. "Desde sempre"). Keeps the chip from announcing a period that is not
 *   the one being applied.
 */
const DateRangePicker = ({ onRangeSelect, initialStartDate, initialEndDate, overrideLabel }) => {
    // Initialize with provided dates or last month
    const getInitialDate = (dateString) => {
        if (dateString) {
            try {
                return parse(dateString, 'yyyy-MM-dd', new Date());
            } catch (e) {
                return new Date();
            }
        }
        return new Date();
    };

    // Default to current month if no initial dates provided
    const getDefaultStartDate = () => {
        if (initialStartDate) return getInitialDate(initialStartDate);
        const now = new Date();
        // First day of current month
        return new Date(now.getFullYear(), now.getMonth(), 1);
    };

    const getDefaultEndDate = () => {
        if (initialEndDate) return getInitialDate(initialEndDate);
        const now = new Date();
        // Last day of current month
        return new Date(now.getFullYear(), now.getMonth() + 1, 0);
    };

    const [state, setState] = useState([
        {
            startDate: getDefaultStartDate(),
            endDate: getDefaultEndDate(),
            key: "selection",
        },
    ]);

    // Sync internal state when props change (e.g. via Inertia navigation)
    useEffect(() => {
        setState([{
            startDate: getDefaultStartDate(),
            endDate: getDefaultEndDate(),
            key: "selection",
        }]);
    }, [initialStartDate, initialEndDate]);

    const [showCalendar, setShowCalendar] = useState(false);
    const [calendarPosition, setCalendarPosition] = useState({
        showAbove: false,
        alignRight: false,
        isMobile: false,
        fixedTop: null
    });
    const [isPositionCalculated, setIsPositionCalculated] = useState(false);
    const ref = useRef(null);
    const calendarRef = useRef(null);

    // Calculate calendar position based on available space
    useEffect(() => {
        if (showCalendar && ref.current) {
            setIsPositionCalculated(false);

            const updatePosition = () => {
                if (!ref.current) return;

                const rect = ref.current.getBoundingClientRect();
                const viewportHeight = window.innerHeight;
                const viewportWidth = window.innerWidth;
                const isMobile = viewportWidth < 640; // Mobile breakpoint

                // Adjust calendar dimensions based on viewport
                const calendarHeight = isMobile ? 350 : 400;
                const calendarWidth = isMobile ? Math.min(viewportWidth - 20, 320) : 600; // Max 320px on mobile, ensure it fits

                // Check if there's enough space below
                const spaceBelow = viewportHeight - rect.bottom;
                const spaceAbove = rect.top;

                // Check if there's enough space on the right
                const spaceRight = viewportWidth - rect.left;
                const spaceLeft = rect.left;

                // Show above if there's not enough space below AND there's more space above
                const shouldShowAbove = spaceBelow < calendarHeight && spaceAbove > spaceBelow;

                // On mobile, always center horizontally. On desktop, align based on space
                const shouldAlignRight = isMobile ? false : (spaceRight < calendarWidth && spaceLeft > spaceRight);

                // Calculate fixed position for mobile
                let fixedTop = null;
                if (isMobile && ref.current) {
                    const rect = ref.current.getBoundingClientRect();
                    if (shouldShowAbove) {
                        fixedTop = Math.max(10, rect.top - 370);
                    } else {
                        fixedTop = rect.bottom + 8;
                    }
                }

                setCalendarPosition({
                    showAbove: shouldShowAbove,
                    alignRight: shouldAlignRight,
                    isMobile: isMobile,
                    fixedTop: fixedTop,
                });

                // Mark position as calculated after a small delay to ensure DOM is updated
                requestAnimationFrame(() => {
                    setIsPositionCalculated(true);
                });
            };

            // Use requestAnimationFrame to ensure DOM is ready before calculating
            requestAnimationFrame(() => {
                updatePosition();
            });

            window.addEventListener('resize', updatePosition);
            window.addEventListener('scroll', updatePosition, true);

            return () => {
                window.removeEventListener('resize', updatePosition);
                window.removeEventListener('scroll', updatePosition, true);
            };
        } else {
            setIsPositionCalculated(false);
        }
    }, [showCalendar]);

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
        if (onRangeSelect && typeof onRangeSelect === 'function') {
            onRangeSelect(ranges.selection); // Optionally pass selected range to parent component
        }
    };

    return (
        <div className="relative inline-block w-full sm:w-auto" ref={ref}>
            <button
                type="button"
                aria-expanded={showCalendar}
                className="inline-flex items-center cursor-pointer w-full sm:w-auto rounded-full bg-white py-1 px-2 sm:px-3 text-neutral-800 text-xs sm:text-sm text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                style={{
                    boxShadow: "3px 3px 2px #00000059",
                }}
                onClick={() => setShowCalendar(!showCalendar)}
            >
                <div className="text-xs sm:text-sm truncate">
                    {overrideLabel && !initialStartDate && !initialEndDate
                        ? overrideLabel
                        : isUnboundedRange(state[0].startDate, state[0].endDate)
                        ? "Desde sempre"
                        : `${format(state[0].startDate, "dd/MM/yyyy")} - ${format(
                              state[0].endDate,
                              "dd/MM/yyyy"
                          )}`}
                </div>
                <IoMdArrowDropdown color="#333333" className="ml-1 flex-shrink-0"></IoMdArrowDropdown>
            </button>

            {/* Calendar Dropdown */}
            {showCalendar && (
                <div
                    ref={calendarRef}
                    className={`${calendarPosition.isMobile ? 'fixed' : 'absolute'} z-50 ${
                        !calendarPosition.isMobile && (calendarPosition.showAbove ? 'bottom-full mb-2' : 'top-full mt-2')
                    } ${
                        calendarPosition.isMobile
                            ? 'left-1/2 -translate-x-1/2'
                            : (calendarPosition.alignRight ? 'right-0' : 'left-0')
                    } ${!isPositionCalculated ? 'opacity-0 pointer-events-none' : 'opacity-100'}`}
                    style={{
                        ...(calendarPosition.isMobile && calendarPosition.fixedTop !== null ? {
                            top: `${calendarPosition.fixedTop}px`,
                        } : {}),
                        maxHeight: '90vh',
                        maxWidth: calendarPosition.isMobile ? '320px' : '95vw',
                        width: calendarPosition.isMobile ? '320px' : 'auto',
                        minWidth: calendarPosition.isMobile ? '280px' : 'auto',
                        overflowY: 'auto',
                        overflowX: 'hidden',
                        transition: 'opacity 0.1s ease-in-out',
                        boxSizing: 'border-box',
                    }}
                >
                    <div
                        className="bg-white rounded-lg shadow-sm overflow-hidden w-full max-w-full"
                    >
                        <style>{`
                            @media (max-width: 640px) {
                                .rdrCalendarWrapper,
                                .rdrDateRangeWrapper,
                                .rdrDateRangePickerWrapper,
                                .rdrMonth {
                                    width: 100% !important;
                                    max-width: 320px !important;
                                }
                                .rdrWeekDays,
                                .rdrDays {
                                    padding: 0 2px !important;
                                }
                                .rdrWeekDay {
                                    font-size: 10px !important;
                                    padding: 3px 0 !important;
                                }
                                .rdrDay {
                                    min-width: 24px !important;
                                    width: 24px !important;
                                    height: 24px !important;
                                    font-size: 10px !important;
                                    margin: 2px !important;
                                }
                                .rdrDayNumber,
                                .rdrDayNumber span {
                                    font-size: 10px !important;
                                }
                            }
                        `}</style>
                        <DateRange
                            locale={pt}
                            dateDisplayFormat="dd/MM/yyyy"
                            editableDateInputs={true}
                            onChange={handleSelect}
                            moveRangeOnFirstSelection={false}
                            ranges={state}
                        />
                    </div>
                </div>
            )}
        </div>
    );
};

export default DateRangePicker;
