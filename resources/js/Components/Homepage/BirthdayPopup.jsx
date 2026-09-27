import React, { useEffect, useMemo, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';
import PopupClientDetails, { PhoneLine, ProcessLink } from './PopupClientDetails';
import { useFocusTrap } from '@/lib/focusTrap';

// Pop-up de notificação de prioridade alta: aniversários de clientes hoje.
// Aparece na homepage (só para perfis com carteira própria — o backend decide
// quem recebe os dados). TODOS os aniversários do dia são mostrados NUM ÚNICO
// pop-up: destaque quando é um, lista quando são vários.
export default function BirthdayPopup() {
    const { birthdaysToday = [] } = usePage().props;

    // Chave do dia para não reaparecer depois de fechado (por dia).
    const todayKey = useMemo(() => {
        const d = new Date();
        return `bday-popup-dismissed-${d.getFullYear()}-${d.getMonth() + 1}-${d.getDate()}`;
    }, []);

    const [dismissed, setDismissed] = useState(() => {
        try { return localStorage.getItem(todayKey) === '1'; } catch { return false; }
    });

    // LF-100369 U12/B4 (mínimo) — diálogo a sério: nome, foco no título ao
    // abrir, Tab preso lá dentro e Esc a esconder SÓ nesta visita (como o
    // pop-up de apólices em risco: um Esc por engano não o apaga até amanhã).
    const [hiddenNow, setHiddenNow] = useState(false);
    const open = birthdaysToday.length > 0 && !dismissed && !hiddenNow;
    const dialogRef = useRef(null);
    const titleRef = useRef(null);
    useFocusTrap(dialogRef, open, { onEscape: () => setHiddenNow(true) });
    useEffect(() => {
        if (open) titleRef.current?.focus?.();
    }, [open]);

    if (!open) return null;

    const close = () => {
        setDismissed(true);
        try { localStorage.setItem(todayKey, '1'); } catch { /* noop */ }
    };

    const contact = (phone) => {
        if (!phone) return;
        const digits = String(phone).replace(/\D/g, '');
        const intl = digits.length === 9 ? `351${digits}` : digits;
        window.open(`https://wa.me/${intl}`, '_blank', 'noopener');
    };

    const multiple = birthdaysToday.length > 1;

    return (
        <div className="fixed inset-0 z-[100] flex items-center justify-center bg-black/70 p-4">
            <div
                ref={dialogRef}
                role="dialog"
                aria-modal="true"
                aria-labelledby="birthday-popup-title"
                className="relative w-full max-w-xl rounded-[36px] px-8 sm:px-12 py-12 text-center text-neutral-900 shadow-2xl"
                style={{ background: 'linear-gradient(135deg, #F6C63C 0%, #EFA92C 55%, #E08A1E 100%)' }}
            >
                {multiple ? (
                    <>
                        <p className="text-base sm:text-lg font-semibold">{birthdaysToday.length} clientes</p>
                        <h2 id="birthday-popup-title" ref={titleRef} tabIndex={-1} className="mt-1 text-4xl sm:text-5xl font-black leading-tight outline-none">Fazem anos hoje</h2>
                        <p className="mt-3 text-sm sm:text-base opacity-95 max-w-md mx-auto">
                            Uma boa oportunidade para reforçar a relação e proximidade.
                        </p>

                        {/* Lista de todos os aniversariantes num só pop-up */}
                        <div className="mt-6 space-y-2 max-h-[46vh] overflow-y-auto text-left pr-1">
                            {birthdaysToday.map((c, i) => (
                                <div key={`${c.number || c.name}-${i}`} className="flex items-center gap-3 rounded-2xl bg-white/40 px-4 py-3">
                                    <div className="flex-1 min-w-0">
                                        <p className="text-xs font-semibold opacity-90">Apólice n.º {c.number || '—'}</p>
                                        {/* Wraps instead of truncating: a cut name read as "first name only". */}
                                        <p className="font-bold break-words">{c.name}</p>
                                        <PhoneLine phone={c.phone} className="text-xs" />
                                    </div>
                                    <div className="shrink-0 flex flex-col gap-1.5">
                                        <button
                                            type="button"
                                            onClick={() => contact(c.phone)}
                                            disabled={!c.phone}
                                            className="bg-white text-gray-900 px-4 py-2 rounded-full text-xs font-bold hover:bg-gray-100 disabled:opacity-50 disabled:cursor-not-allowed"
                                        >
                                            Entra em contacto
                                        </button>
                                        {/* No onOpen: the list holds other clients still to contact,
                                            so it comes back when the consultant returns. */}
                                        <ProcessLink url={c.process_url} className="px-4 py-2 text-xs text-center" />
                                    </div>
                                </div>
                            ))}
                        </div>

                        <div className="mt-6 flex justify-center">
                            <button type="button" onClick={close} className="border-2 border-neutral-900 text-neutral-900 rounded-full font-bold hover:bg-neutral-900/10 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900 px-10 py-3">
                                Fechar
                            </button>
                        </div>
                    </>
                ) : (
                    <>
                        <h2 id="birthday-popup-title" ref={titleRef} tabIndex={-1} className="text-4xl sm:text-5xl font-black leading-tight outline-none">Faz anos hoje</h2>
                        <PopupClientDetails
                            number={birthdaysToday[0].number}
                            name={birthdaysToday[0].name}
                            phone={birthdaysToday[0].phone}
                        />
                        <p className="mt-4 text-sm sm:text-base max-w-md mx-auto opacity-95">
                            Este cliente celebra hoje o seu aniversário. Uma boa oportunidade para reforçar a relação e
                            proximidade.
                        </p>
                        <div className="mt-8 flex flex-wrap justify-center gap-3">
                            <button type="button" onClick={close} className="border-2 border-neutral-900 text-neutral-900 rounded-full font-bold hover:bg-neutral-900/10 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900 px-8 py-3">
                                Fechar
                            </button>
                            <button
                                type="button"
                                onClick={() => contact(birthdaysToday[0].phone)}
                                className="bg-black text-white px-8 py-3 rounded-full font-bold hover:bg-black/80 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900 focus-visible:ring-offset-2"
                            >
                                Entra em contacto
                            </button>
                            <ProcessLink url={birthdaysToday[0].process_url} onOpen={close} variant="secondary" className="px-8 py-3" />
                        </div>
                    </>
                )}
            </div>
        </div>
    );
}
