import React from 'react';
import PrimaryButton from '@/Components/PrimaryButton';
import DangerButton from '@/Components/DangerButton';
import InputError from '@/Components/InputError';
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

/**
 * Reusable editor for a schedule's session list.
 *
 * A schedule can have 1 or more sessions (each a datetime range). For a simple
 * meeting the user keeps the single default session; for a multi-day training
 * with non-consecutive dates the user adds more sessions.
 *
 * Props:
 *   sessions: Array<{ id?, start_time, end_time }>
 *   onChange: (nextSessions) => void
 *   errors:   flat Inertia error map; keys `sessions.<i>.start_time` / `.end_time`
 */
export default function SessionEditor({ sessions, onChange, errors = {} }) {
    const pad = (n) => String(n).padStart(2, '0');
    const formatLocal = (d) =>
        `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;

    // Return the "YYYY-MM-DDT23:59" string for the same calendar day as the
    // given datetime-local string. Used to clamp end_time.
    const endOfDayFor = (dateTimeLocal) => {
        if (!dateTimeLocal) return '';
        return `${dateTimeLocal.slice(0, 10)}T23:59`;
    };

    const sameDay = (a, b) => a && b && a.slice(0, 10) === b.slice(0, 10);

    const addOneHour = (dateTimeLocal) => {
        if (!dateTimeLocal) return '';
        const d = new Date(dateTimeLocal);
        if (isNaN(d.getTime())) return '';
        d.setHours(d.getHours() + 1);
        const candidate = formatLocal(d);
        // Clamp to same calendar day so we never spill into the next day.
        return sameDay(candidate, dateTimeLocal) ? candidate : endOfDayFor(dateTimeLocal);
    };

    const updateSession = (index, patch) => {
        const next = sessions.map((s, i) => (i === index ? { ...s, ...patch } : s));
        onChange(next);
    };

    const handleStartChange = (index, value) => {
        const current = sessions[index];
        const patch = { start_time: value };
        // Re-anchor end_time when empty, before start, or on a different day.
        if (!current.end_time || current.end_time <= value || !sameDay(value, current.end_time)) {
            patch.end_time = addOneHour(value);
        }
        updateSession(index, patch);
    };

    const handleEndChange = (index, value) => {
        const current = sessions[index];
        // If the user picks an end on a later day, clamp to same-day 23:59.
        const clamped = current.start_time && !sameDay(value, current.start_time)
            ? endOfDayFor(current.start_time)
            : value;
        updateSession(index, { end_time: clamped });
    };

    const addSession = () => {
        // Seed new session on the day AFTER the last one, same time window —
        // matches "aulas diárias à mesma hora". If there is no previous
        // session, start empty.
        const last = sessions[sessions.length - 1];
        let seedStart = '';
        let seedEnd = '';
        if (last?.start_time) {
            const d = new Date(last.start_time);
            if (!isNaN(d.getTime())) {
                d.setDate(d.getDate() + 1);
                seedStart = formatLocal(d);
                seedEnd = last.end_time
                    ? `${seedStart.slice(0, 10)}T${last.end_time.slice(11, 16)}`
                    : addOneHour(seedStart);
            }
        }
        onChange([...sessions, { start_time: seedStart, end_time: seedEnd }]);
    };

    const removeSession = (index) => {
        if (sessions.length <= 1) return;
        onChange(sessions.filter((_, i) => i !== index));
    };

    return (
        <div className="space-y-3">
            <div className="bg-blue-50 border border-blue-200 rounded-lg p-3 text-sm text-blue-800">
                💡 <strong>Cada sessão é um único dia.</strong> Para aulas ou reuniões em vários dias diferentes
                (ex: uma aula por dia durante uma semana), adicione uma sessão por dia —
                o botão <em>"+ Adicionar sessão"</em> já propõe o dia seguinte com a mesma hora.
            </div>

            {sessions.map((session, index) => (
                <div
                    key={session.id ?? `new-${index}`}
                    className="border border-neutral-100 rounded-lg p-3 sm:p-4 bg-neutral-50"
                >
                    <div className="flex items-center justify-between mb-3">
                        <span className="text-sm font-medium text-neutral-800">
                            Sessão {index + 1}
                        </span>
                        {sessions.length > 1 && (
                            <DangerButton
                                type="button"
                                onClick={() => removeSession(index)}
                                className="text-xs py-1 px-2"
                            >
                                Remover
                            </DangerButton>
                        )}
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label className="block text-xs font-medium text-neutral-800 mb-1">
                                Data/Hora Início *
                            </label>
                            <input
                                type="datetime-local"
                                value={session.start_time || ''}
                                onChange={(e) => handleStartChange(index, e.target.value)}
                                className={cn(fieldClass(), "bg-white border-neutral-300 w-full")}
                                required
                            />
                            <InputError message={errors[`sessions.${index}.start_time`]} />
                        </div>
                        <div>
                            <label className="block text-xs font-medium text-neutral-800 mb-1">
                                Data/Hora Fim
                            </label>
                            <input
                                type="datetime-local"
                                value={session.end_time || ''}
                                onChange={(e) => handleEndChange(index, e.target.value)}
                                min={session.start_time || undefined}
                                max={session.start_time ? endOfDayFor(session.start_time) : undefined}
                                className={cn(fieldClass(), "bg-white border-neutral-300 w-full")}
                            />
                            <InputError message={errors[`sessions.${index}.end_time`]} />
                        </div>
                    </div>
                </div>
            ))}

            <PrimaryButton
                type="button"
                onClick={addSession}
                className="text-xs sm:text-sm py-1 px-2 sm:px-3"
            >
                + Adicionar sessão
            </PrimaryButton>
        </div>
    );
}
