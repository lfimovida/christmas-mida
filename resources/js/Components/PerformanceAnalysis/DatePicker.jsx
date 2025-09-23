import { useState } from 'react';

export default function PerformanceDatePicker({ currentYear, currentMonth, onDateChange }) {
    const [selectedYear, setSelectedYear] = useState(currentYear);
    const [selectedMonth, setSelectedMonth] = useState(currentMonth);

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

    // Generate years (current year and previous 2 years)
    const currentYearValue = new Date().getFullYear();
    const years = Array.from({ length: 3 }, (_, i) => currentYearValue - i);

    const handleYearChange = (year) => {
        setSelectedYear(year);
        onDateChange(year, selectedMonth);
    };

    const handleMonthChange = (month) => {
        setSelectedMonth(month);
        onDateChange(selectedYear, month);
    };

    const isCurrentMonth = selectedYear === currentYear && selectedMonth === currentMonth;

    return (
        <div className="mb-6 p-4 bg-gray-50 rounded-lg">
            <div className="flex items-center gap-4 mb-2">
                <label className="text-sm font-medium text-gray-700">Ver análise de:</label>
                {isCurrentMonth && (
                    <span className="px-2 py-1 bg-blue-100 text-blue-800 text-xs rounded-full">
                        Mês atual
                    </span>
                )}
            </div>
            
            <div className="flex gap-4">
                <div>
                    <label className="block text-xs text-gray-600 mb-1">Ano</label>
                    <select
                        value={selectedYear}
                        onChange={(e) => handleYearChange(parseInt(e.target.value))}
                        className="px-3 py-2 pr-8 border border-gray-300 rounded-md text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white appearance-none cursor-pointer"
                        style={{
                            backgroundImage: `url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3e%3cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='m6 8 4 4 4-4'/%3e%3c/svg%3e")`,
                            backgroundPosition: 'right 0.5rem center',
                            backgroundRepeat: 'no-repeat',
                            backgroundSize: '1.5em 1.5em'
                        }}
                    >
                        {years.map(year => (
                            <option key={year} value={year}>{year}</option>
                        ))}
                    </select>
                </div>
                
                <div>
                    <label className="block text-xs text-gray-600 mb-1">Mês</label>
                    <select
                        value={selectedMonth}
                        onChange={(e) => handleMonthChange(parseInt(e.target.value))}
                        className="px-3 py-2 pr-8 border border-gray-300 rounded-md text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 bg-white appearance-none cursor-pointer"
                        style={{
                            backgroundImage: `url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3e%3cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='m6 8 4 4 4-4'/%3e%3c/svg%3e")`,
                            backgroundPosition: 'right 0.5rem center',
                            backgroundRepeat: 'no-repeat',
                            backgroundSize: '1.5em 1.5em'
                        }}
                    >
                        {months.map(month => (
                            <option key={month.value} value={month.value}>{month.label}</option>
                        ))}
                    </select>
                </div>
            </div>
        </div>
    );
}
