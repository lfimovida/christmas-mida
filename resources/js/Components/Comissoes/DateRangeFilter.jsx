import { useState } from 'react';
import { Button } from '@/Components/ui/button';
import { Calendar, X } from 'lucide-react';
import { formatDatePt } from '@/lib/formatPtDate';

export default function DateRangeFilter({ onFilterChange, initialStartDate = null, initialEndDate = null }) {
    const [startDate, setStartDate] = useState(initialStartDate || '');
    const [endDate, setEndDate] = useState(initialEndDate || '');
    const [preset, setPreset] = useState('');

    const presets = [
        { label: 'Este Mês', value: 'this_month' },
        { label: 'Mês Passado', value: 'last_month' },
        { label: 'Este Ano', value: 'this_year' },
        { label: 'Ano Passado', value: 'last_year' },
        { label: 'Personalizado', value: 'custom' },
    ];

    const applyPreset = (presetValue) => {
        setPreset(presetValue);
        const now = new Date();
        let start = '';
        let end = '';

        switch (presetValue) {
            case 'this_month':
                start = new Date(now.getFullYear(), now.getMonth(), 1).toISOString().split('T')[0];
                end = new Date(now.getFullYear(), now.getMonth() + 1, 0).toISOString().split('T')[0];
                break;
            case 'last_month':
                const lastMonth = new Date(now.getFullYear(), now.getMonth() - 1, 1);
                start = new Date(lastMonth.getFullYear(), lastMonth.getMonth(), 1).toISOString().split('T')[0];
                end = new Date(lastMonth.getFullYear(), lastMonth.getMonth() + 1, 0).toISOString().split('T')[0];
                break;
            case 'this_year':
                start = new Date(now.getFullYear(), 0, 1).toISOString().split('T')[0];
                end = new Date(now.getFullYear(), 11, 31).toISOString().split('T')[0];
                break;
            case 'last_year':
                start = new Date(now.getFullYear() - 1, 0, 1).toISOString().split('T')[0];
                end = new Date(now.getFullYear() - 1, 11, 31).toISOString().split('T')[0];
                break;
            case 'custom':
                // Don't auto-fill, let user choose
                return;
            default:
                return;
        }

        setStartDate(start);
        setEndDate(end);
        if (onFilterChange) {
            onFilterChange({ start_date: start, end_date: end });
        }
    };

    const handleApply = () => {
        if (onFilterChange) {
            onFilterChange({
                start_date: startDate || null,
                end_date: endDate || null,
            });
        }
    };

    const handleClear = () => {
        setStartDate('');
        setEndDate('');
        setPreset('');
        if (onFilterChange) {
            onFilterChange({ start_date: null, end_date: null });
        }
    };

    const hasActiveFilter = startDate || endDate;

    return (
        <div className="flex flex-col sm:flex-row gap-3 items-start sm:items-center">
            {/* Presets */}
            <div className="flex flex-wrap gap-2">
                {presets.map((p) => (
                    <Button
                        key={p.value}
                        variant={preset === p.value ? 'default' : 'outline'}
                        size="sm"
                        onClick={() => applyPreset(p.value)}
                        className="h-8 text-xs"
                    >
                        {p.label}
                    </Button>
                ))}
            </div>

            {/* Date Inputs */}
            <div className="flex items-center gap-2">
                <div className="flex items-center gap-2">
                    <Calendar className="text-gray-500" size={16} />
                    <input
                        type="date"
                        value={startDate}
                        onChange={(e) => {
                            setStartDate(e.target.value);
                            setPreset('custom');
                        }}
                        className="border rounded-md px-2 py-1 text-sm"
                        placeholder="Data início"
                    />
                    <span className="text-gray-500">até</span>
                    <input
                        type="date"
                        value={endDate}
                        onChange={(e) => {
                            setEndDate(e.target.value);
                            setPreset('custom');
                        }}
                        className="border rounded-md px-2 py-1 text-sm"
                        placeholder="Data fim"
                    />
                </div>

                <Button
                    variant="outline"
                    size="sm"
                    onClick={handleApply}
                    disabled={!startDate && !endDate}
                    className="h-8"
                >
                    Aplicar
                </Button>

                {hasActiveFilter && (
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={handleClear}
                        className="h-8"
                    >
                        <X size={14} className="mr-1" />
                        Limpar
                    </Button>
                )}
            </div>

            {/* Active Filter Display */}
            {hasActiveFilter && (
                <div className="flex items-center gap-2 px-3 py-1 bg-blue-100 rounded-lg text-sm">
                    <span className="text-blue-700">
                        {startDate && endDate
                            ? `${formatDatePt(new Date(startDate))} - ${formatDatePt(new Date(endDate))}`
                            : startDate
                            ? `A partir de ${formatDatePt(new Date(startDate))}`
                            : `Até ${formatDatePt(new Date(endDate))}`}
                    </span>
                </div>
            )}
        </div>
    );
}





