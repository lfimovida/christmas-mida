// BanksCommunicationCard.jsx
//
// "Comunicação com os Bancos" — a etapa em que a Gestora de Crédito comunica
// com os bancos (pedido de simulações) antes de enviar as FINEs ao cliente.
// Tem duas abas:
//   • "Lembrete Automático": reforça o pedido; mostra o próximo lembrete
//     agendado (se existir) e permite dispará-lo já ou reagendar.
//   • "Personalizar Email": escreve um email à medida e envia já ou agenda.
// A grelha de bancos vem auto-preenchida (bank_contacts: gestor/email/contacto),
// sempre editável. O botão "Todos os bancos responderam" fecha o canal — a box
// passa a mostrar apenas o histórico de emails com os bancos.
import React, { useEffect, useMemo, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { FaSpinner, FaRegCalendarAlt, FaRegClock, FaChevronDown, FaExclamationTriangle } from 'react-icons/fa';
import { handleToast } from '@/Components/toast';
import { parseScheduledAt, nextPendingSend, isSendDue } from '@/lib/bankSchedule';

// Nomes curtos para exibição (o valor real enviado é o bank_name do contacto).
const SHORT = {
    'Banco BPI': 'BPI',
    'Caixa Geral de Depósitos': 'CGD',
    'Crédito Agrícola': 'CA',
    'Santander': 'Santander',
    'Bankinter': 'Bankinter',
    'UCI': 'UCI',
    // The bank_contacts registry stores these uppercase — display them the way
    // the design writes them.
    'BANKINTER': 'Bankinter',
    'SANTANDER': 'Santander',
};

// Texto pré-definido do lembrete automático (a aba "Personalizar Email" permite
// escrever um à medida).
const DEFAULT_REMINDER =
    'Reforçamos o pedido de simulação enviado anteriormente para este processo. ' +
    'Agradecemos que nos enviem a vossa proposta logo que possível.';

export default function BanksCommunicationCard({
    proposalId,
    bankContacts = [],
    scheduledBankSends = [],
    bankEmailLogs = [],
    bankResponses = {},
    banksDailyReminderTime = null,
    banksRespondedAt = null,
    banksRespondedByName = null,
    canManage = false,
}) {
    const [collapsed, setCollapsed] = useState(false);
    const [tab, setTab] = useState('lembrete'); // lembrete | personalizar
    const [busy, setBusy] = useState(false);
    // Ticks forward when a scheduled send's moment passes, so the card copy flips
    // from "agendado para…" to "a ser enviado…" without an F5 (LF-100109).
    const [now, setNow] = useState(() => Date.now());

    // O envio agendado ainda por sair, segundo o SERVIDOR (status 'pending'). Fica
    // visível mesmo depois de passar a hora — só sai quando o servidor deixar de o
    // reportar como pendente (ver o efeito abaixo). PROD não corre o scheduler ao
    // minuto, por isso escondê-lo pela hora seria mentir que já foi enviado.
    const nextScheduled = useMemo(() => nextPendingSend(scheduledBankSends), [scheduledBankSends]);
    const nextScheduledDue = nextScheduled ? isSendDue(nextScheduled, now) : false;

    // When a pending send reaches its moment: flip the copy AND pull fresh server
    // state a few times (2s/10s/30s) so the fired send moves into the history and
    // drops out of "pending" — the card then clears itself. The card is removed
    // ONLY by the server dropping the send from pending, never by the clock. Each
    // (send, time) triggers its reload burst once; if the server still reports it
    // pending after the retries (e.g. the scheduler did not run), the card stays,
    // honestly showing "a ser enviado…", instead of vanishing.
    const armedRef = useRef(new Set());
    useEffect(() => {
        const timers = [];
        (scheduledBankSends || [])
            .filter((s) => s && s.status === 'pending')
            .forEach((s) => {
                const at = parseScheduledAt(s.scheduled_at);
                if (!Number.isFinite(at)) return;
                const key = `${s.id}:${s.scheduled_at}`;
                const fire = () => {
                    setNow(Date.now()); // flips copy to "a ser enviado…"
                    if (armedRef.current.has(key)) return;
                    armedRef.current.add(key);
                    [2000, 10000, 30000].forEach((delay) => {
                        timers.push(setTimeout(() => {
                            router.reload({
                                only: ['scheduledBankSends', 'bankEmailLogs'],
                                preserveScroll: true,
                                preserveState: true,
                            });
                        }, delay));
                    });
                };
                const delay = at - Date.now();
                if (delay <= 0) fire();
                else timers.push(setTimeout(fire, delay + 500));
            });
        return () => timers.forEach(clearTimeout);
    }, [scheduledBankSends]);

    // Banks this process actually emailed, and which of them already replied.
    const contactedBankNames = useMemo(
        () => new Set((bankEmailLogs || []).map((l) => l.bank_name)),
        [bankEmailLogs]
    );
    const responses = bankResponses || {};
    const hasContactedBanks = contactedBankNames.size > 0;

    // How many daily reminders each bank already received — visible next to
    // the reply toggle so the GC sees the accumulated nudges at a glance.
    const reminderCounts = useMemo(() => {
        const counts = {};
        (bankEmailLogs || []).forEach((l) => {
            if (l.is_reminder) counts[l.bank_name] = (counts[l.bank_name] || 0) + 1;
        });
        return counts;
    }, [bankEmailLogs]);

    const initialBanks = useMemo(() => (bankContacts || []).map((b) => ({
        id: b.id,
        bank_name: b.bank_name,
        label: SHORT[b.bank_name] || b.bank_name,
        gestor_nome: b.gestor_nome || '',
        email: b.email || '',
        gestor_contacto: b.gestor_contacto || '',
        // Default selection = the banks THIS process actually emailed, minus the
        // ones that already replied — the same set the daily reminder targets
        // (SendDailyBankReminders::remind). Checking the whole registry sent
        // "reforçamos o pedido enviado anteriormente" to banks that never
        // received the process. Before the first send (the box can already be up
        // on a draft or a pending schedule) there is nothing to narrow by, so
        // every bank stays available. Ticking one by hand still works — that is
        // how a bank is added to the conversation later.
        include: contactedBankNames.size > 0
            ? contactedBankNames.has(b.bank_name) && !(bankResponses && bankResponses[b.bank_name])
            : !(bankResponses && bankResponses[b.bank_name]),
    })), [bankContacts, bankResponses, contactedBankNames]);

    const [banks, setBanks] = useState(initialBanks);
    const [note, setNote] = useState('');
    const [date, setDate] = useState('');
    const [time, setTime] = useState('');
    // Daily reminder hour editor (LF-118).
    const [dailyTime, setDailyTime] = useState(banksDailyReminderTime || '09:00');
    const [editDaily, setEditDaily] = useState(false);

    const setBank = (idx, patch) => setBanks((prev) => prev.map((b, i) => (i === idx ? { ...b, ...patch } : b)));

    const recipients = () => banks
        .filter((b) => b.include && b.email.trim())
        .map((b) => ({
            bank_name: b.bank_name,
            email: b.email.trim(),
            gestor_nome: b.gestor_nome.trim() || null,
            gestor_contacto: b.gestor_contacto.trim() || null,
        }));

    const scheduledAt = () => (date && time ? `${date} ${time}:00` : null);

    // Os três campos da grelha (gestor, email, contacto) alimentam o cadastro
    // GLOBAL do banco — o mesmo que um envio persiste e que o mapa de simulação
    // usa para pré-preencher "Dados do Gestor Responsável". Sem isto o que a GC
    // escreve aqui só sobrevive se houver um envio a seguir: escrever o nome do
    // gestor e recarregar a página perdia-o em silêncio.
    const persistBankField = (idx, field) => {
        const bank = banks[idx];
        if (!bank?.id || !canManage) return;
        const saved = (bankContacts || []).find((c) => c.bank_name === bank.bank_name);
        const current = (bank[field] || '').trim();
        if (((saved?.[field] || '')) === current) return; // sem alteração
        router.patch(route('bancos-mutuantes.update-gestor', { banco: bank.id }), { [field]: current || null }, {
            preserveScroll: true,
            preserveState: true,
            onError: (e) => handleToast({ message: 'Não foi possível guardar', description: Object.values(e)[0] || 'Tenta novamente.', type: 'error' }),
        });
    };

    const post = (routeName, payload, successMsg) => {
        setBusy(true);
        router.post(route(routeName, { id: proposalId }), payload, {
            preserveScroll: true,
            onSuccess: () => { handleToast({ message: successMsg, type: 'success' }); },
            onError: (e) => handleToast({ message: 'Não foi possível concluir', description: Object.values(e)[0], type: 'error' }),
            onFinish: () => setBusy(false),
        });
    };

    // While true, included banks with an empty email render with a red ring —
    // set on a failed validation, self-clearing as the fields are filled.
    const [showEmailErrors, setShowEmailErrors] = useState(false);

    const validateBanks = () => {
        // A checked bank without an email must block the action, never be
        // silently dropped: the GC would believe 6 banks got the email when
        // only 1 did.
        const missing = banks.filter((b) => b.include && !b.email.trim());
        if (missing.length > 0) {
            setShowEmailErrors(true);
            handleToast({
                message: 'Falta o email de bancos selecionados.',
                description: `Preenche o email de ${missing.map((b) => b.label).join(', ')} ou desmarca-os.`,
                type: 'error',
            });
            return false;
        }
        if (recipients().length === 0) {
            handleToast({ message: 'Seleciona pelo menos um banco com email.', type: 'error' });
            return false;
        }
        setShowEmailErrors(false);
        return true;
    };

    // Aba "Lembrete Automático": dispara já o lembrete (texto pré-definido).
    const handleSendReminderNow = () => {
        if (!validateBanks()) return;
        post('process.send-documents-to-banks', { note: DEFAULT_REMINDER, recipients: recipients(), document_ids: [] }, 'Lembrete enviado aos bancos.');
    };

    // Daily reminder (LF-118): fixed cadence, only the hour is editable.
    const saveDailyTime = () => {
        if (!dailyTime) return handleToast({ message: 'Escolhe a hora do lembrete diário.', type: 'error' });
        setEditDaily(false);
        post('process.banks-daily-reminder', { time: dailyTime }, `Lembrete diário atualizado para as ${dailyTime}.`);
    };
    const disableDaily = () => {
        setEditDaily(false);
        post('process.banks-daily-reminder', { time: null }, 'Lembrete diário desativado.');
    };

    // Per-bank "already replied" (LF-118). Marking the last contacted bank
    // closes the channel server-side.
    const toggleBankResponded = (bankName, responded) => {
        post('process.bank-responded', { bank_name: bankName, responded },
            responded ? 'Banco marcado como respondido.' : 'Resposta do banco desmarcada.');
    };

    // Aba "Personalizar Email": enviar já.
    const handleSendCustomNow = () => {
        if (!note.trim()) return handleToast({ message: 'Escreve o email para o banco.', type: 'error' });
        if (!validateBanks()) return;
        post('process.send-documents-to-banks', { note, recipients: recipients(), document_ids: [] }, 'Email enviado aos bancos.');
    };

    // Aba "Personalizar Email": agendar.
    const handleScheduleCustom = () => {
        if (!note.trim()) return handleToast({ message: 'Escreve o email para o banco.', type: 'error' });
        if (!validateBanks()) return;
        if (!scheduledAt()) return handleToast({ message: 'Escolhe a data e a hora do envio.', type: 'error' });
        post('process.schedule-bank-send', { note, recipients: recipients(), document_ids: [], scheduled_at: scheduledAt() }, 'Envio agendado.');
    };

    // 'responded' | 'reopen' | null — which channel confirmation dialog is open.
    // The app's own dialogs, never window.confirm (page-wide convention).
    const [confirmAction, setConfirmAction] = useState(null);

    const confirmChannelAction = () => {
        const responded = confirmAction === 'responded';
        setConfirmAction(null);
        post(
            'process.mark-banks-responded',
            { responded },
            responded ? 'Marcado: todos os bancos responderam.' : 'Canal reaberto.'
        );
    };

    const responded = !!banksRespondedAt;

    // ————— Sub-blocos —————
    // JSX values, NOT inline components: `const X = () => (...)` re-creates the
    // component type on every render, so React remounts the subtree and any
    // focused input loses focus after each keystroke. A plain JSX const keeps
    // the element identity stable.
    const historyBlock = (
        <div>
            <h4 className="text-primary font-extrabold text-base sm:text-lg mb-3">Histórico de Emails com os Bancos</h4>
            {(!bankEmailLogs || bankEmailLogs.length === 0) ? (
                <p className="text-sm text-gray-500">Ainda não foram enviados emails aos bancos neste processo.</p>
            ) : (
                <div className="space-y-2 max-h-[320px] overflow-y-auto">
                    {bankEmailLogs.map((log, i) => (
                        <div key={i} className="flex items-center gap-3 bg-gray-50 rounded-lg px-3 py-2">
                            <div className="bg-accent text-black text-xs font-black w-9 h-9 rounded-full flex items-center justify-center shrink-0">
                                {(SHORT[log.bank_name] || log.bank_name || '?').slice(0, 3).toUpperCase()}
                            </div>
                            <div className="flex-1 min-w-0">
                                <p className="text-sm font-semibold text-gray-800 truncate">{SHORT[log.bank_name] || log.bank_name}</p>
                                <p className="text-xs text-gray-500 truncate">{log.recipient_email}</p>
                            </div>
                            <span className="text-xs text-gray-500 whitespace-nowrap">{log.sent_at_formatted}</span>
                        </div>
                    ))}
                </div>
            )}
        </div>
    );

    const bankGrid = (
        <div className="space-y-2 mb-5">
            {banks.map((b, idx) => (
                <div key={b.bank_name} className="flex flex-col sm:flex-row sm:items-center gap-2">
                    <label className="flex items-center gap-2 sm:w-28 shrink-0 cursor-pointer">
                        <input
                            type="checkbox"
                            checked={b.include}
                            onChange={(e) => setBank(idx, { include: e.target.checked })}
                            className="w-5 h-5 rounded accent-[#EAB849] cursor-pointer shrink-0"
                        />
                        <span className="font-bold text-sm text-gray-800">{b.label}</span>
                    </label>
                    <input
                        type="text"
                        value={b.gestor_nome}
                        onChange={(e) => setBank(idx, { gestor_nome: e.target.value })}
                        onBlur={() => persistBankField(idx, 'gestor_nome')}
                        placeholder="Nome do Gestor Responsável"
                        className={`flex-1 min-w-0 rounded-lg text-sm px-3 py-1.5 border-0 focus:outline-none focus:ring-2 focus:ring-accent ${b.include ? 'bg-accent/20' : 'bg-gray-100'}`}
                    />
                    <input
                        type="email"
                        value={b.email}
                        onChange={(e) => setBank(idx, { email: e.target.value })}
                        onBlur={() => persistBankField(idx, 'email')}
                        placeholder="Email"
                        className={`flex-1 min-w-0 rounded-lg text-sm px-3 py-1.5 focus:outline-none focus:ring-2 focus:ring-accent ${
                            showEmailErrors && b.include && !b.email.trim()
                                ? 'border border-red-500 ring-1 ring-red-300 bg-red-50'
                                : `border-0 ${b.include ? 'bg-accent/20' : 'bg-gray-100'}`
                        }`}
                    />
                    <input
                        type="text"
                        value={b.gestor_contacto}
                        onChange={(e) => setBank(idx, { gestor_contacto: e.target.value })}
                        onBlur={() => persistBankField(idx, 'gestor_contacto')}
                        placeholder="Contacto"
                        className={`flex-1 min-w-0 rounded-lg text-sm px-3 py-1.5 border-0 focus:outline-none focus:ring-2 focus:ring-accent ${b.include ? 'bg-accent/20' : 'bg-gray-100'}`}
                    />
                    {/* Per-bank reply tracking (LF-118) — the column has a fixed
                        width on every row so the grid stays aligned; the button
                        only exists for banks this process actually emailed. A
                        responded bank leaves the daily reminders; the last one
                        closes the channel. */}
                    {hasContactedBanks && (
                        <div className="sm:w-[138px] shrink-0 flex flex-col items-start sm:items-end gap-0.5">
                            {contactedBankNames.has(b.bank_name) && (
                                responses[b.bank_name] ? (
                                    <button
                                        type="button"
                                        onClick={() => toggleBankResponded(b.bank_name, false)}
                                        disabled={!canManage || busy}
                                        title={`Respondeu em ${responses[b.bank_name].responded_at}. Clica para desmarcar.`}
                                        className="text-xs font-bold text-green-700 bg-green-50 border border-green-200 rounded-full px-3 py-1.5 hover:bg-green-100 disabled:opacity-60 whitespace-nowrap"
                                    >
                                        ✓ Respondeu
                                    </button>
                                ) : (
                                    <button
                                        type="button"
                                        onClick={() => toggleBankResponded(b.bank_name, true)}
                                        disabled={!canManage || busy}
                                        title="Marca que este banco já respondeu — deixa de receber os lembretes."
                                        className="text-xs font-bold text-gray-600 border border-gray-300 rounded-full px-3 py-1.5 hover:bg-gray-50 disabled:opacity-60 whitespace-nowrap"
                                    >
                                        Marcar resposta
                                    </button>
                                )
                            )}
                            {contactedBankNames.has(b.bank_name) && !responses[b.bank_name] && reminderCounts[b.bank_name] > 0 && (
                                <span className="text-[11px] text-gray-400 whitespace-nowrap">
                                    {reminderCounts[b.bank_name]} lembrete{reminderCounts[b.bank_name] === 1 ? '' : 's'} enviado{reminderCounts[b.bank_name] === 1 ? '' : 's'}
                                </span>
                            )}
                        </div>
                    )}
                </div>
            ))}
        </div>
    );

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
            {/* Header */}
            <div className="flex items-center justify-between mb-4">
                <h3 className="text-primary font-extrabold text-base sm:text-lg">Comunicação com os Bancos</h3>
                <div className="flex items-center gap-2">
                    <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent p-1" title={collapsed ? 'Expandir' : 'Recolher'}>
                        <FaChevronDown className={`transition-transform ${collapsed ? '-rotate-90' : ''}`} />
                    </button>
                </div>
            </div>

            {!collapsed && (
                <>
                    {responded ? (
                        <>
                            {/* Canal fechado: só histórico */}
                            <div className="flex items-center gap-2 bg-green-50 border border-green-200 rounded-xl px-4 py-3 mb-5">
                                <span className="w-2.5 h-2.5 rounded-full bg-green-500 shrink-0" />
                                <p className="text-sm text-green-800">
                                    Todos os bancos responderam{banksRespondedAt ? <> em <strong>{banksRespondedAt}</strong></> : null}
                                    {banksRespondedByName ? <> (por {banksRespondedByName})</> : null}. O próximo passo é o envio das simulações ao cliente.
                                </p>
                                {canManage && (
                                    <button type="button" onClick={() => setConfirmAction('reopen')} disabled={busy} className="ml-auto text-xs font-semibold text-green-700 hover:underline shrink-0">
                                        Reabrir canal
                                    </button>
                                )}
                            </div>
                            {historyBlock}
                        </>
                    ) : (
                        <>
                            {/* Abas */}
                            <div className="flex flex-wrap gap-2 mb-4">
                                <button type="button" onClick={() => setTab('lembrete')}
                                    className={`px-4 py-2 rounded-full text-sm font-bold transition-colors ${tab === 'lembrete' ? 'bg-primary text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'}`}>
                                    Disparar Lembrete Automático
                                </button>
                                <button type="button" onClick={() => setTab('personalizar')}
                                    className={`px-4 py-2 rounded-full text-sm font-bold transition-colors ${tab === 'personalizar' ? 'bg-primary text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'}`}>
                                    Personalizar Email
                                </button>
                            </div>

                            {tab === 'lembrete' ? (
                                <>
                                    {/* Lembrete automático DIÁRIO (LF-118): sai todos os
                                        dias à hora definida, só aos bancos sem resposta. */}
                                    {banksDailyReminderTime ? (
                                        <div className="flex flex-wrap items-center gap-2 bg-accent/90 text-black rounded-xl px-4 py-3 mb-4">
                                            <FaExclamationTriangle className="shrink-0" />
                                            <p className="text-sm">
                                                O lembrete automático sai <strong>todos os dias às {banksDailyReminderTime}</strong>,
                                                apenas para os bancos que ainda não responderam.
                                            </p>
                                            {canManage && (
                                                <button type="button" onClick={() => setEditDaily((v) => !v)} className="ml-auto text-sm font-bold underline shrink-0">
                                                    Alterar horário
                                                </button>
                                            )}
                                        </div>
                                    ) : (
                                        <p className="text-sm text-gray-500 mb-4">
                                            O lembrete automático diário está desativado. Define uma hora para o ativar,
                                            ou dispara já um lembrete manual.
                                        </p>
                                    )}

                                    {(editDaily || !banksDailyReminderTime) && canManage && (
                                        <div className="flex flex-wrap items-center gap-3 mb-4">
                                            <label className="inline-flex items-center gap-2 bg-gray-100 rounded-full px-4 py-2 text-sm text-gray-700">
                                                <FaRegClock className="text-accent" />
                                                <input type="time" value={dailyTime} onChange={(e) => setDailyTime(e.target.value)} className="bg-transparent border-0 p-0 text-sm focus:ring-0 focus:outline-none" />
                                            </label>
                                            <button type="button" onClick={saveDailyTime} disabled={busy}
                                                className="bg-primary text-white px-5 py-2 rounded-full text-sm font-bold hover:bg-primary/90 disabled:opacity-60">
                                                {banksDailyReminderTime ? 'Guardar horário' : 'Ativar lembrete diário'}
                                            </button>
                                            {banksDailyReminderTime && (
                                                <button type="button" onClick={disableDaily} disabled={busy}
                                                    className="text-sm font-bold text-red-600 underline disabled:opacity-60">
                                                    Desativar lembrete diário
                                                </button>
                                            )}
                                        </div>
                                    )}

                                    {/* Envio pontual agendado na aba "Personalizar Email". */}
                                    {nextScheduled && (
                                        nextScheduledDue ? (
                                            <div className="flex flex-wrap items-center gap-2 bg-accent/90 text-black rounded-xl px-4 py-3 mb-4">
                                                <FaSpinner className="shrink-0 animate-spin" />
                                                <p className="text-sm">
                                                    O envio personalizado agendado para{' '}
                                                    <strong>{String(nextScheduled.scheduled_at).slice(0, 10).split('-').reverse().join('-')}</strong>{' '}
                                                    às <strong>{String(nextScheduled.scheduled_at).slice(11, 16)}</strong>{' '}
                                                    <strong>está a ser enviado…</strong> Assim que sair, passa ao histórico.
                                                </p>
                                            </div>
                                        ) : (
                                            <div className="flex flex-wrap items-center gap-2 bg-gray-100 text-gray-700 rounded-xl px-4 py-3 mb-4">
                                                <FaRegCalendarAlt className="shrink-0 text-accent" />
                                                <p className="text-sm">
                                                    Há um envio personalizado agendado para o dia{' '}
                                                    <strong>{String(nextScheduled.scheduled_at).slice(0, 10).split('-').reverse().join('-')}</strong>{' '}
                                                    às <strong>{String(nextScheduled.scheduled_at).slice(11, 16)}</strong>.
                                                </p>
                                            </div>
                                        )
                                    )}

                                    <p className="text-sm text-gray-600 mb-3">Edita a seleção de Bancos que receberá este lembrete:</p>
                                    {bankGrid}

                                    <div className="flex flex-wrap items-center justify-end gap-3">
                                        {canManage && (
                                            <button type="button" onClick={() => setConfirmAction('responded')} disabled={busy}
                                                className="bg-primary text-white px-6 py-2.5 rounded-full text-sm font-bold hover:bg-primary/90 disabled:opacity-60">
                                                Todos os bancos responderam
                                            </button>
                                        )}
                                        <button type="button" onClick={handleSendReminderNow} disabled={busy || !canManage}
                                            className="bg-accent text-white px-6 py-2.5 rounded-full text-sm font-bold hover:bg-accent/90 disabled:opacity-60 inline-flex items-center gap-2">
                                            {busy ? <FaSpinner className="animate-spin" /> : null} Dispara o email agora
                                        </button>
                                    </div>
                                </>
                            ) : (
                                <>
                                    <p className="text-sm text-gray-600 mb-2 font-semibold">Envia um email personalizado ao Banco</p>
                                    <textarea
                                        value={note}
                                        onChange={(e) => setNote(e.target.value)}
                                        rows={4}
                                        placeholder="Insere aqui as tuas observações…"
                                        className="w-full bg-gray-100 rounded-xl text-sm text-gray-700 placeholder-gray-400 p-4 border-0 focus:outline-none focus:ring-2 focus:ring-accent mb-4 resize-none"
                                    />

                                    <p className="text-sm text-gray-600 mb-2 font-semibold">Agenda a data e hora em que o email será enviado</p>
                                    <div className="flex flex-wrap items-center gap-3 mb-4">
                                        <label className="inline-flex items-center gap-2 bg-gray-100 rounded-full px-4 py-2 text-sm text-gray-700">
                                            <FaRegCalendarAlt className="text-accent" />
                                            <input type="date" value={date} onChange={(e) => setDate(e.target.value)} className="bg-transparent border-0 p-0 text-sm focus:ring-0 focus:outline-none" />
                                        </label>
                                        <label className="inline-flex items-center gap-2 bg-gray-100 rounded-full px-4 py-2 text-sm text-gray-700">
                                            <FaRegClock className="text-accent" />
                                            <input type="time" value={time} onChange={(e) => setTime(e.target.value)} className="bg-transparent border-0 p-0 text-sm focus:ring-0 focus:outline-none" />
                                        </label>
                                        <button type="button" onClick={handleSendCustomNow} disabled={busy || !canManage}
                                            className="bg-accent text-white px-5 py-2 rounded-full text-sm font-bold hover:bg-accent/90 disabled:opacity-60">
                                            Enviar Agora
                                        </button>
                                    </div>

                                    <p className="text-sm text-gray-600 mb-3 font-semibold">Escolhe os Bancos que receberão este email</p>
                                    {bankGrid}

                                    <div className="flex flex-wrap items-center justify-end gap-3">
                                        {canManage && (
                                            <button type="button" onClick={() => setConfirmAction('responded')} disabled={busy}
                                                className="bg-primary text-white px-6 py-2.5 rounded-full text-sm font-bold hover:bg-primary/90 disabled:opacity-60">
                                                Todos os bancos responderam
                                            </button>
                                        )}
                                        <button type="button" onClick={handleScheduleCustom} disabled={busy || !canManage}
                                            className="bg-accent text-white px-6 py-2.5 rounded-full text-sm font-bold hover:bg-accent/90 disabled:opacity-60 inline-flex items-center gap-2">
                                            {busy ? <FaSpinner className="animate-spin" /> : null} Agendar
                                        </button>
                                    </div>
                                </>
                            )}

                            {/* Histórico sempre visível por baixo */}
                            <div className="border-t border-gray-100 mt-6 pt-5">
                                {historyBlock}
                            </div>
                        </>
                    )}
                </>
            )}

            {/* Confirmação de fechar/reabrir o canal — no padrão dos dialogs da página. */}
            {confirmAction && (
                <div className="fixed inset-0 bg-black/40 flex items-center justify-center z-50 p-4" onClick={() => setConfirmAction(null)}>
                    <div onClick={(e) => e.stopPropagation()} className="bg-white rounded-2xl p-6 w-full max-w-lg shadow-xl">
                        <h3 className="text-lg font-black text-primary mb-3">
                            {confirmAction === 'responded' ? 'Todos os bancos responderam?' : 'Reabrir o canal de comunicação?'}
                        </h3>
                        <p className="text-sm text-gray-600 mb-4">
                            {confirmAction === 'responded'
                                ? 'O canal de comunicação com os bancos fecha e esta secção passa a mostrar apenas o histórico de emails. Os lembretes agendados por sair são cancelados.'
                                : 'A secção volta a permitir enviar lembretes e emails aos bancos deste processo.'}
                        </p>
                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setConfirmAction(null)}
                                className="px-5 py-2 rounded-lg border border-gray-300 text-gray-600 font-bold hover:bg-gray-50"
                            >
                                Cancelar
                            </button>
                            <button
                                type="button"
                                onClick={confirmChannelAction}
                                disabled={busy}
                                className="px-6 py-2 rounded-lg bg-primary text-white font-bold hover:bg-primary/90 disabled:opacity-60"
                            >
                                {confirmAction === 'responded' ? 'Fechar canal' : 'Reabrir canal'}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
