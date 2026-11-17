import React, { useMemo, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';
import PopupClientDetails, { PhoneLine, ProcessLink } from './PopupClientDetails';
import Modal from '@/Components/Modal';
import { Button } from "@/Components/ui/button";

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

    // LF-100369 U12/B4 — o Modal partilhado: nome, foco no título ao abrir,
    // Tab preso lá dentro, foco devolvido, animação; o Esc (e o clique no fundo)
    // escondem SÓ nesta visita (como o pop-up de apólices em risco: um Esc por
    // engano não o apaga até amanhã). «Fechar» é que o dá por visto hoje.
    const [hiddenNow, setHiddenNow] = useState(false);
    const open = birthdaysToday.length > 0 && !dismissed && !hiddenNow;
    const titleRef = useRef(null);

    if (birthdaysToday.length === 0) return null;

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
    // LF-1410: à sexta-feira (ou antes de um feriado) vêm também os que fazem
    // anos no dia não útil seguinte; `occasion` diz em que dia (null = hoje).
    const hasAhead = birthdaysToday.some((c) => c.occasion);
    const single = birthdaysToday[0];

    return (
        <Modal
            show={open}
            onClose={() => setHiddenNow(true)}
            maxWidth="xl"
            zIndex="z-[100]"
            labelledBy="birthday-popup-title"
            initialFocus={titleRef}
        >
            <div
                className="px-8 sm:px-12 py-12 text-center text-neutral-900"
                style={{ background: 'linear-gradient(135deg, #F6C63C 0%, #EFA92C 55%, #E08A1E 100%)' }}
            >
                {multiple ? (
                    <>
                        <p className="text-base sm:text-lg font-semibold">{birthdaysToday.length} clientes</p>
                        <h2 id="birthday-popup-title" ref={titleRef} tabIndex={-1} className="mt-1 text-4xl sm:text-5xl font-black leading-tight outline-none">{hasAhead ? 'Aniversários de hoje e dos dias não úteis seguintes' : 'Fazem anos hoje'}</h2>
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
                                        {c.occasion && <p className="text-xs font-semibold opacity-90">Faz anos {c.occasion}</p>}
                                        <PhoneLine phone={c.phone} className="text-xs" />
                                    </div>
                                    <div className="shrink-0 flex flex-col gap-1.5">
                                        <button
                                            type="button"
                                            onClick={() => contact(c.phone)}
                                            disabled={!c.phone}
                                            className="bg-white text-neutral-900 px-4 py-2 rounded-full text-xs font-bold hover:bg-neutral-100 disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900"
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
                        <h2 id="birthday-popup-title" ref={titleRef} tabIndex={-1} className="text-4xl sm:text-5xl font-black leading-tight outline-none">Faz anos {single.occasion || 'hoje'}</h2>
                        <PopupClientDetails
                            number={birthdaysToday[0].number}
                            name={birthdaysToday[0].name}
                            phone={birthdaysToday[0].phone}
                        />
                        <p className="mt-4 text-sm sm:text-base max-w-md mx-auto opacity-95">
                            Este cliente celebra {single.occasion || 'hoje'} o seu aniversário. Uma boa oportunidade para reforçar a relação e
                            proximidade.
                        </p>
                        <div className="mt-8 flex flex-wrap justify-center gap-3">
                            <button type="button" onClick={close} className="border-2 border-neutral-900 text-neutral-900 rounded-full font-bold hover:bg-neutral-900/10 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900 px-8 py-3">
                                Fechar
                            </button>
                            <Button variant="dark" size="lg"
                                type="button"
                                onClick={() => contact(birthdaysToday[0].phone)}
                            >
                                Entra em contacto
                            </Button>
                            <ProcessLink url={birthdaysToday[0].process_url} onOpen={close} variant="secondary" className="px-8 py-3" />
                        </div>
                    </>
                )}
            </div>
        </Modal>
    );
}
