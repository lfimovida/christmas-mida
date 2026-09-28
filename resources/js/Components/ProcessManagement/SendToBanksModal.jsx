// SendToBanksModal.jsx
//
// Modal "Escreve aqui uma nota para o banco" — envia (ou agenda) os documentos
// selecionados aos bancos escolhidos, com uma nota. Suporta:
//   • aba "Enviar" (imediato) e "Agendar Envio" (data + hora);
//   • guardar rascunho persistente;
//   • grelha de bancos (checkbox + gestor/email/contacto pré-preenchidos).
// A grelha tem os MESMOS três campos da box "Comunicação com os Bancos" e da
// matriz "Bancos Mutuantes": este é o primeiro momento em que a GC fala com o
// banco, e o que escreve aqui é gravado no cadastro global (bank_contacts) pelo
// próprio envio/agendamento, que é de onde as outras duas secções se
// pré-preenchem.
import React, { useEffect, useMemo, useRef, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { FaSpinner, FaRegCalendarAlt, FaRegClock, FaExclamationTriangle } from 'react-icons/fa';
import { handleToast } from '@/Components/toast';
import { SINGLE_ICON_DATETIME_INPUT } from '@/Components/ProcessManagement/dateTimeInput';
import MessageTextarea from '@/Components/ProcessManagement/MessageTextarea';
import Modal from '@/Components/Modal';
import { Button } from '@/Components/ui/button';
import { fieldClass } from '@/lib/fieldStyles';
import { cn } from '@/lib/utils';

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
    'NOVOBANCO': 'Novobanco',
};

export default function SendToBanksModal({
    open,
    onClose,
    proposalId,
    bankContacts = [],
    selectedDocumentIds = [],
    draft = null,
    // Banks this process already emailed, and when. The modal is reopened for
    // every top-up send (LF-353) — four papers to the BPI today, two to the CGD
    // tomorrow — so it has to say who already heard from us, or the GC has no
    // way of telling a first contact from a repeat.
    previousSends = {},
}) {
    const initialBanks = useMemo(() => {
        const draftByName = {};
        (draft?.recipients || []).forEach((r) => { draftByName[r.bank_name] = r; });
        return (bankContacts || []).map((b) => {
            const drafted = draftByName[b.bank_name];
            return {
                bank_name: b.bank_name,
                label: SHORT[b.bank_name] || b.bank_name,
                gestor_nome: drafted?.gestor_nome ?? (b.gestor_nome || ''),
                email: drafted?.email ?? (b.email || ''),
                gestor_contacto: drafted?.gestor_contacto ?? (b.gestor_contacto || ''),
                include: draft ? Object.prototype.hasOwnProperty.call(draftByName, b.bank_name) : false,
            };
        });
    }, [bankContacts, draft]);

    const [tab, setTab] = useState('enviar'); // enviar | agendar
    const [note, setNote] = useState(draft?.note || '');
    const [banks, setBanks] = useState(initialBanks);
    const [date, setDate] = useState(draft?.scheduled_at ? String(draft.scheduled_at).slice(0, 10) : '');
    const [time, setTime] = useState(draft?.scheduled_at ? String(draft.scheduled_at).slice(11, 16) : '');
    const [busy, setBusy] = useState(false);
    // While true, included banks with an empty email render with a red ring —
    // set on a failed validation, self-clearing as the fields are filled.
    // Declared BEFORE the early return below: hooks must run on every render.
    const [showEmailErrors, setShowEmailErrors] = useState(false);

    // A send where some banks succeeded and one failed comes back as a validation
    // error, so the modal stays open — correct, the draft is preserved. But the
    // toast used to read "não foi possível concluir", which is how a GC ends up
    // pressing Enviar again and sending twice to the banks that had already
    // received the documentation.
    //
    // The server flashes which banks made it. Read it from the page props rather
    // than from the request callback: Inertia's onError is handed the errors bag
    // and nothing else, so there is no page to read there.
    const partial = usePage().props?.flash?.bankSendPartial;
    const handledPartialRef = useRef(null);
    useEffect(() => {
        if (!partial?.sent?.length) {
            return;
        }
        const signature = JSON.stringify(partial);
        if (handledPartialRef.current === signature) {
            return;
        }
        handledPartialRef.current = signature;

        const done = new Set(partial.sent);
        setBanks((prev) => prev.map((b) => (done.has(b.bank_name) ? { ...b, include: false } : b)));
        handleToast({
            message: `Enviado a ${partial.sent.length} banco(s), falhou ${partial.failed?.length ?? 0}.`,
            description: `Já receberam: ${partial.sent.join(', ')}. Reenvia só a ${(partial.failed || []).join(', ')}.`,
            type: 'error',
        });
    }, [partial]);

    // LF-100369 B4: o Modal partilhado desenha-se (ou não) com `show={open}`;
    // o componente continua montado como antes, e o estado (nota, grelha)
    // sobrevive entre aberturas exatamente como sobrevivia.

    const setBank = (idx, patch) => setBanks((prev) => prev.map((b, i) => (i === idx ? { ...b, ...patch } : b)));

    const recipients = () => banks
        .filter((b) => b.include && b.email.trim())
        .map((b) => ({
            bank_name: b.bank_name,
            email: b.email.trim(),
            gestor_nome: b.gestor_nome.trim() || null,
            gestor_contacto: b.gestor_contacto.trim() || null,
        }));

    // A checked bank without an email blocks the action instead of being
    // silently dropped from the recipients (same rule as the communication box).
    const validateBanks = () => {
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

    // O rascunho guarda a grelha como ela está, incluindo um banco marcado sem
    // email ainda: nada é enviado a partir daqui, e filtrá-los (como o envio faz)
    // fazia a marcação desaparecer em silêncio ao reabrir o modal. O email volta
    // a ser obrigatório no momento de enviar ou agendar.
    const draftRecipients = () => banks
        .filter((b) => b.include)
        .map((b) => ({
            bank_name: b.bank_name,
            email: b.email.trim() || null,
            gestor_nome: b.gestor_nome.trim() || null,
            gestor_contacto: b.gestor_contacto.trim() || null,
        }));

    const scheduledAt = () => (date && time ? `${date} ${time}:00` : null);

    const commonPayload = () => ({
        note,
        recipients: recipients(),
        document_ids: selectedDocumentIds,
    });

    const post = (routeName, extra, successMsg) => {
        setBusy(true);
        router.post(route(routeName, { id: proposalId }), { ...commonPayload(), ...extra }, {
            preserveScroll: true,
            onSuccess: () => { handleToast({ message: successMsg, type: 'success' }); onClose?.(); },
            onError: (e) => handleToast({
                message: 'Não foi possível concluir',
                description: Object.values(e)[0],
                type: 'error',
            }),
            onFinish: () => setBusy(false),
        });
    };

    const handleSend = () => {
        if (!note.trim()) return handleToast({ message: 'Escreve a nota para o banco.', type: 'error' });
        if (!validateBanks()) return;
        if (!selectedDocumentIds.length) return handleToast({ message: 'Não há documentos selecionados.', type: 'error' });
        post('process.send-documents-to-banks', {}, 'Documentos enviados aos bancos.');
    };

    const handleSchedule = () => {
        if (!note.trim()) return handleToast({ message: 'Escreve a nota para o banco.', type: 'error' });
        if (!validateBanks()) return;
        if (!selectedDocumentIds.length) return handleToast({ message: 'Não há documentos selecionados.', type: 'error' });
        if (!scheduledAt()) return handleToast({ message: 'Escolhe a data e a hora do agendamento.', type: 'error' });
        post('process.schedule-bank-send', { scheduled_at: scheduledAt() }, 'Envio agendado.');
    };

    const handleDraft = () => {
        post('process.bank-send-draft', { recipients: draftRecipients(), scheduled_at: scheduledAt() }, 'Rascunho guardado.');
    };

    // Plain function call (not a <Component/>): an inline component type would
    // be re-created on every render and remount its subtree (see the focus bug
    // this pattern caused in BanksCommunicationCard).
    const tabButton = (id, label) => (
        <button
            type="button"
            key={id}
            onClick={() => setTab(id)}
            aria-pressed={tab === id}
            className={`px-5 py-2 rounded-full text-sm font-bold transition-colors motion-reduce:transition-none focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent ${tab === id ? 'bg-neutral-800 text-white' : 'bg-neutral-100 text-neutral-700 hover:bg-neutral-200'}`}
        >
            {label}
        </button>
    );

    return (
        <Modal
            show={!!open}
            onClose={onClose}
            maxWidth="4xl"
            labelledBy="send-to-banks-title"
            panelClassName="max-h-[92vh] overflow-y-auto"
        >
            {/* max-w-4xl (LF-100174): a nota é o que a GC mais escreve aqui, e
                num modal estreito o texto quebrava a cada meia dúzia de
                palavras. Em mobile a largura é a do ecrã (w-full), como era. */}
            <div className="p-6 sm:p-8">
                <h2 id="send-to-banks-title" className="text-primary font-extrabold text-xl mb-1">Escreve aqui uma nota para o banco</h2>
                <p className="text-sm text-neutral-700 mb-4">
                    Vão os <strong>{selectedDocumentIds.length}</strong> documento{selectedDocumentIds.length === 1 ? '' : 's'} que
                    selecionaste, só para os bancos que marcares. Podes voltar aqui sempre que chegar documentação nova,
                    até teres as simulações todas.
                </p>

                {/* Abas */}
                <div className="flex gap-2 mb-4">
                    {tabButton('enviar', 'Enviar')}
                    {tabButton('agendar', 'Agendar Envio')}
                </div>

                {/* Nota — 8 linhas e redimensionável (LF-100174). */}
                <MessageTextarea
                    value={note}
                    onChange={(e) => setNote(e.target.value)}
                    aria-label="Nota para o banco"
                    placeholder="Insere aqui as tuas observações…"
                    className="mb-4"
                />

                {/* Data + hora (só no agendamento) */}
                {tab === 'agendar' && (
                    <div className="flex flex-wrap gap-3 mb-4">
                        <label className="relative inline-flex items-center gap-2 bg-neutral-50 rounded-full px-4 py-2 text-sm text-neutral-800 cursor-pointer focus-within:ring-2 focus-within:ring-accent">
                            <FaRegCalendarAlt className="text-accent-ink" />
                            <input type="date" value={date} onChange={(e) => setDate(e.target.value)} className={SINGLE_ICON_DATETIME_INPUT} />
                        </label>
                        <label className="relative inline-flex items-center gap-2 bg-neutral-50 rounded-full px-4 py-2 text-sm text-neutral-800 cursor-pointer focus-within:ring-2 focus-within:ring-accent">
                            <FaRegClock className="text-accent-ink" />
                            <input type="time" value={time} onChange={(e) => setTime(e.target.value)} className={SINGLE_ICON_DATETIME_INPUT} />
                        </label>
                    </div>
                )}

                {/* Grelha de bancos — mesma estrutura da box "Comunicação com os
                    Bancos": uma linha por banco, com gestor, email e contacto. */}
                <p className="text-sm text-neutral-700 mb-1">Escolhe os Bancos que receberão os documentos:</p>
                {/* Estes três campos são deste processo (LF-100449): o envio grava
                    só as diferenças em `proposal_bank_managers`, nunca em
                    `bank_contacts` (uma linha por BANCO, partilhada por todos). */}
                <p className="text-xs text-neutral-600 mb-3 flex items-start gap-1.5">
                    <FaExclamationTriangle className="shrink-0 text-accent-ink mt-0.5" />
                    <span>
                        O gestor, email e contacto que alterares aqui <strong>ficam só neste processo</strong>; o
                        padrão de cada banco só se altera em{' '}
                        <a href={route('bancos-mutuantes.index')} className="underline font-semibold" target="_blank" rel="noreferrer">
                            Bancos Mutuantes
                        </a>.
                    </span>
                </p>
                <div className="space-y-2 mb-6">
                    {banks.map((b, idx) => (
                        <div key={b.bank_name} className="flex flex-col sm:flex-row sm:items-center gap-2">
                            <label className="flex items-center gap-2 sm:w-36 shrink-0 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={b.include}
                                    onChange={(e) => setBank(idx, { include: e.target.checked })}
                                    className="w-5 h-5 rounded-none accent-accent cursor-pointer shrink-0"
                                />
                                <span className="min-w-0">
                                    <span className="block font-bold text-sm text-neutral-800 truncate">{b.label}</span>
                                    {previousSends[b.bank_name] && (
                                        <span className="block text-xs text-neutral-600 truncate" title={`Último envio: ${previousSends[b.bank_name]}`}>
                                            enviado {previousSends[b.bank_name]}
                                        </span>
                                    )}
                                </span>
                            </label>
                            <input
                                type="text"
                                value={b.gestor_nome}
                                onChange={(e) => setBank(idx, { gestor_nome: e.target.value })}
                                placeholder="Nome do Gestor Responsável"
                                aria-label={`Gestor responsável — ${b.label}`}
                                className={cn(fieldClass(), 'flex-1 min-w-0', b.include && 'bg-accent-light')}
                            />
                            <input
                                type="email"
                                value={b.email}
                                onChange={(e) => setBank(idx, { email: e.target.value })}
                                placeholder="Email"
                                aria-label={`Email — ${b.label}`}
                                className={cn(
                                    fieldClass({ invalid: showEmailErrors && b.include && !b.email.trim() }),
                                    'flex-1 min-w-0',
                                    showEmailErrors && b.include && !b.email.trim()
                                        ? 'bg-danger-light'
                                        : b.include && 'bg-accent-light',
                                )}
                            />
                            <input
                                type="text"
                                value={b.gestor_contacto}
                                onChange={(e) => setBank(idx, { gestor_contacto: e.target.value })}
                                placeholder="Contacto"
                                aria-label={`Contacto — ${b.label}`}
                                className={cn(fieldClass(), 'flex-1 min-w-0', b.include && 'bg-accent-light')}
                            />
                        </div>
                    ))}
                </div>

                {/* Ações */}
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Button variant="secondary" type="button" onClick={onClose}>
                        Cancelar
                    </Button>
                    <div className="flex flex-wrap gap-3 ml-auto">
                        <Button variant="secondary" type="button" onClick={handleDraft} disabled={busy}>
                            Guardar Rascunho
                        </Button>
                        {tab === 'enviar' ? (
                            <Button variant="dark" type="button" onClick={handleSend} disabled={busy}>
                                {busy ? <FaSpinner className="animate-spin" /> : null} Enviar
                            </Button>
                        ) : (
                            <Button variant="dark" type="button" onClick={handleSchedule} disabled={busy}>
                                {busy ? <FaSpinner className="animate-spin" /> : null} Agendar o Envio
                            </Button>
                        )}
                    </div>
                </div>
            </div>
        </Modal>
    );
}
