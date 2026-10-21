import { useState, useRef, useEffect } from 'react';
import { FaCalendarAlt } from 'react-icons/fa';

export default function MonthSelector({ currentYear, currentMonth, onMonthChange, fullWidth = false }) {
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

    // Update state when props change
    useEffect(() => {
        setSelectedMonth(parseInt(currentMonth));
    }, [currentMonth]);

    const selectedMonthLabel = months.find(m => m.value === selectedMonth)?.label || '';

    const handleMonthSelect = (month) => {
        setSelectedMonth(month);
        onMonthChange(currentYear, month);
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
            {/* Month Display Button - Pill Style */}
            <button
                onClick={handleToggle}
                className={`px-4 py-2 bg-primary-light rounded-full text-neutral-900 font-medium text-sm flex items-center gap-2 hover:bg-secondary transition-colors focus:outline-none focus:ring-2 focus:ring-primary focus:ring-opacity-50 ${fullWidth ? 'w-full justify-between' : ''}`}
            >
                <span>{selectedMonthLabel}</span>
                <FaCalendarAlt className="w-4 h-4 text-accent-ink" />
            </button>

            {/* Month Dropdown */}
            {isOpen && (
                <div className="absolute top-full left-0 mt-2 w-64 bg-white border border-secondary rounded-2xl shadow-lg z-50 overflow-hidden">
                    <div className="p-4">
                        {/* Year Header */}
                        <div className="text-center text-base font-bold text-neutral-900 mb-4 border-b border-secondary pb-2">
                            {currentYear}
                        </div>

                        {/* Month Grid */}
                        <div className="grid grid-cols-2 gap-2">
                            {months.map((month) => (
                                <button
                                    key={month.value}
                                    onClick={() => handleMonthSelect(month.value)}
                                    className={`px-4 py-3 text-sm font-medium rounded-lg transition-all duration-200 ${
                                        selectedMonth === month.value
                                            ? 'bg-primary text-white shadow-sm transform scale-105'
                                            : 'text-neutral-900 hover:bg-primary-light hover:text-neutral-900 hover:shadow-sm'
                                    }`}
                                >
                                    {month.label}
                                </button>
                            ))}
                        </div>

                        {/* Current Month Quick Action */}
                        <div className="mt-4 pt-3 border-t border-secondary">
                            <button
                                onClick={() => handleMonthSelect(new Date().getMonth() + 1)}
                                className="w-full px-4 py-2 text-sm text-primary hover:bg-secondary hover:text-accent-ink rounded-lg transition-colors font-medium"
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
