import React, { useMemo, useState } from 'react';
import { usePage } from '@inertiajs/react';

// Pop-up de notificação de prioridade alta: aniversário de cliente hoje.
// Aparece na homepage quando o utilizador tem clientes a fazer anos hoje.
// Mostra um cliente de cada vez; "Fechar" passa ao seguinte e o já visto não
// reaparece no mesmo dia (guardado em localStorage).
export default function BirthdayPopup() {
    const { birthdaysToday = [] } = usePage().props;

    // Chave do dia para o dismiss persistente.
    const todayKey = useMemo(() => {
        const d = new Date();
        return `bday-popup-dismissed-${d.getFullYear()}-${d.getMonth() + 1}-${d.getDate()}`;
    }, []);

    const [dismissed, setDismissed] = useState(() => {
        try {
            return new Set(JSON.parse(localStorage.getItem(todayKey) || '[]'));
        } catch {
            return new Set();
        }
    });

    const idOf = (c, i) => String(c.number || c.name || i);

    // Próximo aniversário por mostrar (que ainda não foi fechado hoje).
    const pending = (birthdaysToday || []).filter((c, i) => !dismissed.has(idOf(c, i)));
    const current = pending[0];

    if (!current) return null;

    const persistDismiss = (id) => {
        const next = new Set(dismissed);
        next.add(id);
        setDismissed(next);
        try {
            localStorage.setItem(todayKey, JSON.stringify([...next]));
        } catch {
            /* ignora — o pop-up apenas não persistirá entre refreshes */
        }
    };

    const close = () => persistDismiss(idOf(current, birthdaysToday.indexOf(current)));

    const contact = () => {
        const phone = current.phone;
        if (phone) {
            const digits = String(phone).replace(/\D/g, '');
            const intl = digits.length === 9 ? `351${digits}` : digits;
            window.open(`https://wa.me/${intl}`, '_blank', 'noopener');
        }
        close();
    };

    return (
        <div className="fixed inset-0 z-[100] flex items-center justify-center bg-black/70 p-4">
            <div
                className="relative w-full max-w-xl rounded-[36px] px-8 sm:px-12 py-12 text-center text-white shadow-2xl"
                style={{ background: 'linear-gradient(135deg, #F6C63C 0%, #EFA92C 55%, #E08A1E 100%)' }}
            >
                <p className="text-base sm:text-lg font-medium">
                    O Cliente n° <span className="font-extrabold">{current.number || '—'}</span>
                </p>

                <h2 className="mt-2 text-4xl sm:text-5xl font-black leading-tight">Faz anos hoje</h2>

                <p className="mt-4 text-sm sm:text-base max-w-md mx-auto opacity-95">
                    O cliente <strong>{current.name}</strong> celebra hoje o seu aniversário. Uma boa
                    oportunidade para reforçar a relação e proximidade.
                </p>

                <div className="mt-8 flex flex-wrap justify-center gap-3">
                    <button
                        type="button"
                        onClick={close}
                        className="bg-black text-white px-8 py-3 rounded-full font-bold hover:bg-black/80 transition-colors"
                    >
                        Fechar
                    </button>
                    <button
                        type="button"
                        onClick={contact}
                        className="bg-white text-gray-900 px-8 py-3 rounded-full font-bold hover:bg-gray-100 transition-colors"
                    >
                        Entra em contacto
                    </button>
                </div>
            </div>
        </div>
    );
}
