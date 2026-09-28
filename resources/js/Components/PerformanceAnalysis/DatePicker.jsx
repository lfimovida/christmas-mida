import { useState, useRef, useEffect } from 'react';

export default function PerformanceDatePicker({ currentYear, currentMonth, onDateChange }) {
    // Use the actual values from URL parameters
    const [selectedYear, setSelectedYear] = useState(currentYear);
    const [selectedMonth, setSelectedMonth] = useState(currentMonth);
    const [isOpen, setIsOpen] = useState(false);
    const dropdownRef = useRef(null);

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

    // Generate years (current year and all previous years)
    const currentYearValue = new Date().getFullYear();
    const startYear = 2020; // Start from 2020 or adjust as needed
    const years = Array.from({ length: currentYearValue - startYear + 1 }, (_, i) => currentYearValue - i);

    // Convert to numbers to ensure proper comparison
    const numericSelectedMonth = parseInt(selectedMonth);

    const selectedMonthLabel = months.find(m => m.value === numericSelectedMonth)?.label || '';

    // Update states when props change (e.g., URL changes)
    useEffect(() => {
        setSelectedYear(parseInt(currentYear));
        setSelectedMonth(parseInt(currentMonth));
    }, [currentYear, currentMonth]);

    const handleDateSelect = (year, month) => {
        setSelectedYear(year);
        setSelectedMonth(month);
        onDateChange(year, month);
        setIsOpen(false);
    };

    const handleToggle = () => {
        setIsOpen(!isOpen);
    };

    // Close dropdown when clicking outside
    useEffect(() => {
        const handleClickOutside = (event) => {
            if (dropdownRef.current && !dropdownRef.current.contains(event.target)) {
                setIsOpen(false);
            }
        };

        document.addEventListener('mousedown', handleClickOutside);
        return () => {
            document.removeEventListener('mousedown', handleClickOutside);
        };
    }, []);

    return (
        <div className="relative" ref={dropdownRef}>
            {/* Date Display Button */}
            <button
                onClick={handleToggle}
                className="w-full px-3 py-2 border border-neutral-200 rounded-full text-sm focus:outline-none focus:ring-2 focus:ring-primary bg-white text-left flex items-center justify-between hover:bg-secondary transition-colors"
            >
                <span className="flex items-center gap-2">
                    <svg className="w-4 h-4 text-neutral-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                    </svg>
                    <span className="text-neutral-800">
                        {selectedMonthLabel || `Mês ${selectedMonth}`} {selectedYear}
                    </span>
                </span>
                <svg
                    className={`w-4 h-4 text-neutral-600 transition-transform ${isOpen ? 'rotate-180' : ''}`}
                    fill="none"
                    stroke="currentColor"
                    viewBox="0 0 24 24"
                >
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M19 9l-7 7-7-7" />
                </svg>
            </button>

            {/* Calendar Dropdown */}
            {isOpen && (
                <div className="absolute top-full left-0 mt-1 w-full bg-white border border-neutral-200 rounded-lg shadow-lg z-50">
                    <div className="p-4">
                        {/* Year Navigation */}
                        <div className="flex items-center justify-between mb-4">
                            <button
                                onClick={() => setSelectedYear(selectedYear - 1)}
                                className="p-1 hover:bg-secondary rounded-full"
                                disabled={selectedYear <= years[years.length - 1]}
                            >
                                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 19l-7-7 7-7" />
                                </svg>
                            </button>
                            <span className="text-lg font-semibold">{selectedYear}</span>
                            <button
                                onClick={() => setSelectedYear(selectedYear + 1)}
                                className="p-1 hover:bg-secondary rounded-full"
                                disabled={selectedYear >= years[0]}
                            >
                                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 5l7 7-7 7" />
                                </svg>
                            </button>
                        </div>

                        {/* Month Grid */}
                        <div className="grid grid-cols-3 gap-2">
                            {months.map((month) => (
                                <button
                                    key={month.value}
                                    onClick={() => handleDateSelect(selectedYear, month.value)}
                                    className={`p-2 text-sm rounded-full hover:bg-primary-light transition-colors ${
                                        selectedMonth === month.value && selectedYear === currentYear && month.value === currentMonth
                                            ? 'bg-primary text-white font-semibold'
                                            : selectedMonth === month.value
                                            ? 'bg-secondary text-neutral-800'
                                            : 'text-neutral-700 hover:text-accent-ink'
                                    }`}
                                >
                                    {month.label.substring(0, 3)}
                                </button>
                            ))}
                        </div>

                        {/* Quick Actions */}
                        <div className="mt-4 pt-3 border-t border-neutral-100">
                            <button
                                onClick={() => handleDateSelect(currentYearValue, new Date().getMonth() + 1)}
                                className="w-full px-3 py-2 text-sm text-primary hover:bg-secondary hover:text-primary-hover rounded-full transition-colors"
                            >
                                Mês Atual
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
