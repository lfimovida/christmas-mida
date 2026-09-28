import { useEffect, useRef, useState } from 'react';
import { Button } from '@/Components/ui/button';
import { Calendar, X } from 'lucide-react';
import { formatDatePt } from '@/lib/formatPtDate';

export default function DateRangeFilter({ onFilterChange, initialStartDate = null, initialEndDate = null }) {
    const [startDate, setStartDate] = useState(initialStartDate || '');
    const [endDate, setEndDate] = useState(initialEndDate || '');
    const [preset, setPreset] = useState('');
    const isFirstRender = useRef(true);

    const presets = [
        { label: 'Este Mês', value: 'this_month' },
        { label: 'Mês Passado', value: 'last_month' },
        { label: 'Este Ano', value: 'this_year' },
        { label: 'Ano Passado', value: 'last_year' },
        { label: 'Personalizado', value: 'custom' },
    ];

    useEffect(() => {
        if (isFirstRender.current) {
            isFirstRender.current = false;
            return;
        }
        if (onFilterChange) {
            onFilterChange({
                start_date: startDate || null,
                end_date: endDate || null,
            });
        }
    }, [startDate, endDate]);

    const applyPreset = (presetValue) => {
        setPreset(presetValue);
        const now = new Date();
        let start = '';
        let end = '';

        // Format a Date as YYYY-MM-DD in local time. toISOString() converts to UTC,
        // which in any timezone west of UTC shifts midnight back by an hour and yields
        // the previous day — that's how "Mês Passado" was returning 31/03 → 29/04.
        const fmt = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

        switch (presetValue) {
            case 'this_month':
                start = fmt(new Date(now.getFullYear(), now.getMonth(), 1));
                end = fmt(new Date(now.getFullYear(), now.getMonth() + 1, 0));
                break;
            case 'last_month':
                const lastMonth = new Date(now.getFullYear(), now.getMonth() - 1, 1);
                start = fmt(new Date(lastMonth.getFullYear(), lastMonth.getMonth(), 1));
                end = fmt(new Date(lastMonth.getFullYear(), lastMonth.getMonth() + 1, 0));
                break;
            case 'this_year':
                start = fmt(new Date(now.getFullYear(), 0, 1));
                end = fmt(new Date(now.getFullYear(), 11, 31));
                break;
            case 'last_year':
                start = fmt(new Date(now.getFullYear() - 1, 0, 1));
                end = fmt(new Date(now.getFullYear() - 1, 11, 31));
                break;
            case 'custom':
                // Don't auto-fill, let user choose
                return;
            default:
                return;
        }

        setStartDate(start);
        setEndDate(end);
    };

    const handleClear = () => {
        setStartDate('');
        setEndDate('');
        setPreset('');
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
                    <Calendar className="text-neutral-600" size={16} />
                    <input
                        type="date"
                        value={startDate}
                        onChange={(e) => {
                            setStartDate(e.target.value);
                            setPreset('custom');
                        }}
                        className="border rounded-full px-2 py-1 text-sm"
                        placeholder="Data início"
                    />
                    <span className="text-neutral-600">até</span>
                    <input
                        type="date"
                        value={endDate}
                        onChange={(e) => {
                            setEndDate(e.target.value);
                            setPreset('custom');
                        }}
                        className="border rounded-full px-2 py-1 text-sm"
                        placeholder="Data fim"
                    />
                </div>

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





