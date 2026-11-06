// BanksCommunicationCard.jsx
//
// "Comunicação com os Bancos" — a etapa em que a Gestora de Crédito comunica
// com os bancos (pedido de simulações) antes de enviar as FINEs ao cliente.
// Tem duas abas:
//   • "Lembretes": o interruptor da cadência diária (DESLIGADO por omissão em
//     cada processo) e o disparo manual de um lembrete.
//   • "Personalizar Email": escreve um email à medida — com assunto, anexos do
//     processo e ficheiros novos — e envia já ou agenda.
// A grelha de bancos vem auto-preenchida (bank_contacts: gestor/email/contacto),
// sempre editável. "Todos os bancos responderam" desliga a automação e mais
// nada: escrever a um banco continua possível a qualquer momento (LF-357).
import React, { useEffect, useMemo, useRef, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { FaSpinner, FaRegCalendarAlt, FaRegClock, FaChevronDown, FaExclamationTriangle, FaPaperclip, FaTimes } from 'react-icons/fa';
import { handleToast } from '@/Components/toast';
import { useCollapseMemory } from '@/lib/collapseMemory';
import { SINGLE_ICON_DATETIME_INPUT } from '@/Components/ProcessManagement/dateTimeInput';
import { parseScheduledAt, nextPendingSend, isSendDue } from '@/lib/bankSchedule';
import { CONTACT_FIELDS, syncContactFields } from '@/lib/bankContactSync';
import { REMINDER_INTERVALS, firstReminderPhrase, reminderIntervalLabel } from '@/lib/bankReminderIntervals';
import MessageTextarea, { MessagePreview } from '@/Components/ProcessManagement/MessageTextarea';
import Modal from '@/Components/Modal';
import { Button } from '@/Components/ui/button';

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

// One manifest document, written the way the credit manager recognises it.
function docLabel(d) {
    // The TYPE only: the holder is said once, in the group heading. Older rows
    // have no `type` field and carry it glued to the holder inside `category`,
    // which is where it is recovered from.
    const category = String(d?.category || '');
    const type = d?.type || (category.includes(' · ') ? category.split(' · ').slice(1).join(' · ') : category);

    // The trailing " (n)" is the ZIP's numbering for homonymous files, and it
    // is GLOBAL: one holder's two ID cards came out "(1)/(3)" and the other's
    // "(2)/(4)". Worse, those are not the picker's numbers, which run within
    // each holder — showing them invented a correspondence between the two
    // screens that does not exist. Dropped here; repetition is said by the ×N.
    const base = String(d?.name || '').replace(/\.[^.]+$/, '').replace(/\s\(\d+\)$/, '');

    if (!base || base === type) return type;
    return type ? `${type} (${base})` : base;
}

// Fold repeats of the same type within one holder: two ID cards read as
// "Cartão de Cidadão ×2", not as the same entry twice on one line.
function collapseRepeats(items) {
    const counts = new Map();
    for (const item of items) counts.set(item, (counts.get(item) || 0) + 1);
    return [...counts.entries()].map(([item, n]) => (n > 1 ? `${item} ×${n}` : item));
}

// Which documents went in this email, grouped by holder.
//
// Returns [] when there is no record — rows written before this existed have
// none, and the history falls back to a plain "documentos em anexo". After an
// RGPD purge the categories survive (a fact about the process) but the
// filenames do not (they reach for the client's name), which is why the two
// fields are read separately rather than as one.
//
// The grouping is not cosmetic: a two-holder process sends 14 documents at
// once, and in a flat list that came out as 14 repetitions of "1º Titular ·" in
// a strip nobody reads. Grouped, the holder is said once.
function docsGroups(log) {
    const labels = log?.document_labels || [];

    if (labels.length) {
        const byHolder = new Map();
        for (const d of labels) {
            // `holder` only exists on rows written after the field was added;
            // earlier ones carry it inside `category` ("1º Titular · Cartão de
            // Cidadão"), which is where it is recovered from.
            const holder = d?.holder
                ?? (String(d?.category || '').includes(' · ') ? String(d.category).split(' · ')[0] : null);
            const key = holder || '';
            if (!byHolder.has(key)) byHolder.set(key, { holder, items: [] });
            byHolder.get(key).items.push(docLabel(d));
        }
        return [...byHolder.values()].map((g) => ({
            ...g,
            // The heading counts DOCUMENTS, so it is taken before repeats fold
            // into "×2".
            count: g.items.length,
            items: collapseRepeats(g.items.filter(Boolean)),
        }));
    }

    // Post-purge: only the composed categories survive ("1º Titular · Cartão de
    // Cidadão"), so the holder is split back out of them.
    const categories = log?.document_categories || [];
    if (!categories.length) return [];

    const byHolder = new Map();
    for (const c of categories) {
        const parts = String(c).split(' · ');
        const holder = parts.length > 1 ? parts[0] : null;
        const type = parts.length > 1 ? parts.slice(1).join(' · ') : c;
        const key = holder || '';
        if (!byHolder.has(key)) byHolder.set(key, { holder, items: [] });
        byHolder.get(key).items.push(type);
    }
    return [...byHolder.values()].map((g) => ({ ...g, count: g.items.length, items: collapseRepeats(g.items) }));
}

// The same thing as flat text, for the title attribute — hover shows all of it
// even where the box clips.
function docsTitle(groups) {
    return groups
        .map((g) => (g.holder ? `${g.holder}: ` : '') + g.items.join(', '))
        .join(' | ');
}

// Texto pré-definido do lembrete automático (a aba "Personalizar Email" permite
// escrever um à medida).
const DEFAULT_REMINDER =
    'Reforçamos o pedido de simulação enviado anteriormente para este processo. ' +
    'Agradecemos que nos enviem a vossa proposta logo que possível.';

const MAX_ATTACHMENTS = 10;
const MAX_ATTACHMENT_BYTES = 15 * 1024 * 1024;

// Keep in step with ProcessManagementController::BANK_ATTACHMENT_EXTENSIONS.
const ALLOWED_ATTACHMENT_ACCEPT =
    '.pdf,.doc,.docx,.odt,.rtf,.txt,.xls,.xlsx,.ods,.csv,.ppt,.pptx,.jpg,.jpeg,.png,.gif,.webp,.heic,.zip';

export default function BanksCommunicationCard({
    proposalId,
    bankContacts = [],
    scheduledBankSends = [],
    bankEmailLogs = [],
    bankResponses = {},
    banksDailyReminderTime = null,
    // LF-1098: every how many working days the reminder repeats (1/2/3/5).
    banksReminderInterval = 1,
    // Per-process opt-in: automatic mail towards a bank only exists once the GC
    // arms it here (André, 23/08 — LF-355/LF-357).
    banksAutoRemindersEnabled = false,
    banksFirstSentAt = null,
    banksNextReminderOn = null,
    banksRespondedAt = null,
    banksRespondedByName = null,
    // Files already on the process, offered as attachments (LF-356).
    processDocuments = [],
    canManage = false,
}) {
    const [collapsed, setCollapsed] = useCollapseMemory('banks-communication');
    const [tab, setTab] = useState('lembrete'); // lembrete | personalizar
    // Within "Personalizar Email": send now vs schedule. Two exclusive modes
    // instead of one form carrying both buttons — see the tab strip below for
    // what that ambiguity looked like on screen.
    const [customMode, setCustomMode] = useState('enviar'); // enviar | agendar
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

    // Quando o envio pendente chega à hora, avança o relógio para o texto passar
    // a "está a ser enviado…". Só isso: a caixa é retirada pelo SERVIDOR — a
    // sentinela de 30 s do Detail (LF-1087) já recarrega scheduledBankSends e
    // bankEmailLogs, por isso não há aqui nenhum reload próprio (recon 10/09,
    // MEDIUM-2: dois pollers na mesma página, um a reimplementar o guarda de
    // visitas em curso do outro).
    useEffect(() => {
        const timers = [];
        (scheduledBankSends || [])
            .filter((s) => s && s.status === 'pending')
            .forEach((s) => {
                const at = parseScheduledAt(s.scheduled_at);
                if (!Number.isFinite(at)) return;
                const delay = at - Date.now();
                if (delay <= 0) setNow(Date.now());
                else timers.push(setTimeout(() => setNow(Date.now()), delay + 500));
            });
        return () => timers.forEach(clearTimeout);
    }, [scheduledBankSends]);

    // Envios agendados que FALHARAM (LF-1119). Um agendamento dispara sem
    // ninguém a olhar — se falhar (dossier incompleto, ficheiros perdidos)
    // o único rasto era a coluna `error`, que nada mostrava, e a GC ficava
    // convencida de que o envio tinha saído. Mais recentes primeiro.
    const failedScheduled = useMemo(
        () => (scheduledBankSends || []).filter((s) => s.status === 'failed').slice().reverse(),
        [scheduledBankSends]
    );

    // Banks this process actually emailed, and which of them already replied.
    // Failed attempts (LF-1118) are history rows too, but a bank whose email
    // never left was NOT contacted — it must not count here.
    //
    // Keyed by the bank's CURRENT registry name (LF-100133): a bank renamed in
    // Bancos Mutuantes is still the bank this process already emailed.
    const contactedBankNames = useMemo(
        () => new Set((bankEmailLogs || []).filter((l) => !l.failed).map((l) => l.current_bank_name || l.bank_name)),
        [bankEmailLogs]
    );
    const responses = bankResponses || {};
    const hasContactedBanks = contactedBankNames.size > 0;

    // How many contacted banks are still to answer. Shown verbatim so "todos"
    // can never again be read as "the six banks on screen": the GC marked
    // Bankinter and CGD — the only two this process had emailed — and the page
    // announced that every bank had replied (LF-358).
    const contactedCount = contactedBankNames.size;
    const respondedContactedCount = useMemo(
        () => [...contactedBankNames].filter((name) => responses[name]?.responded).length,
        [contactedBankNames, responses]
    );

    // Muted and outstanding, counted separately from "responded".
    //
    // "2 de 3 já responderam" reads as "one still owes us an answer" — but that
    // one may be a bank the GC herself pulled out of the cadence, in which case
    // nobody is being waited on at all. Saying only the reply count invites her
    // to chase a silence she chose.
    const mutedContactedCount = useMemo(
        () => [...contactedBankNames].filter(
            (name) => !responses[name]?.responded && responses[name]?.reminders_muted
        ).length,
        [contactedBankNames, responses]
    );
    const outstandingContactedCount = contactedCount - respondedContactedCount - mutedContactedCount;

    // Banks on the pending schedule that have replied since it was created.
    const alreadyRepliedOnSchedule = useMemo(
        () => (nextScheduled?.bank_names || []).filter((name) => responses[name]?.responded),
        [nextScheduled, responses]
    );

    // How many daily reminders each bank already received — visible next to
    // the reply toggle so the GC sees the accumulated nudges at a glance.
    const reminderCounts = useMemo(() => {
        const counts = {};
        (bankEmailLogs || []).forEach((l) => {
            const name = l.current_bank_name || l.bank_name;
            if (l.is_reminder && !l.failed) counts[name] = (counts[name] || 0) + 1;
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
        // ones the GC has taken out of the cadence — the same set the daily
        // reminder targets (SendDailyBankReminders::remind). Checking the whole
        // registry sent "reforçamos o pedido enviado anteriormente" to banks
        // that never received the process. Before the first send (the box can
        // already be up on a draft or a pending schedule) there is nothing to
        // narrow by, so every bank stays available. Ticking one by hand still
        // works — that is how a bank is added to the conversation later.
        //
        // BOTH exits count, not just a reply: "retirar da seleção" (LF-355)
        // exists precisely so the GC can quieten a bank without recording an
        // answer that never came. The automatic cadence honours it; leaving it
        // out here meant the manual "Dispara o email agora" nudged a bank she
        // had deliberately pulled out, which is the whole point of the control.
        include: (contactedBankNames.size === 0 || contactedBankNames.has(b.bank_name))
            && !bankResponses?.[b.bank_name]?.responded
            && !bankResponses?.[b.bank_name]?.reminders_muted,
    })), [bankContacts, bankResponses, contactedBankNames]);

    const [banks, setBanks] = useState(initialBanks);

    // Inertia's router.post preserves component state by default, so this card
    // is not remounted after "Marcar resposta" / "Retirar dos lembretes". The
    // status column on the right reads the fresh props while the checkboxes on
    // the left kept their first-mount value — a row could read "✓ Respondeu"
    // with its box still ticked, and the next "Dispara o email agora" emailed
    // that bank. Re-sync whenever the derived set really changes, preserving
    // any box the GC has since ticked or unticked by hand.
    const touchedBanksRef = useRef(new Set());
    // bank_name -> Set of contact fields edited by hand and not yet saved.
    const dirtyFieldsRef = useRef(new Map());
    useEffect(() => {
        setBanks((prev) => {
            const previousById = new Map(prev.map((b) => [b.bank_name, b]));

            return initialBanks.map((fresh) => {
                const before = previousById.get(fresh.bank_name);
                if (!before) {
                    return fresh;
                }

                return {
                    ...fresh,
                    // Follow the server's resolved contact (an edit made in the
                    // Mapa matrix must not be overwritten by a stale value on the
                    // next send), except a field she is typing in right now.
                    ...syncContactFields(before, fresh, dirtyFieldsRef.current.get(fresh.bank_name)),
                    // …and her own tick, but never against a bank the server
                    // now says replied or was muted.
                    include: touchedBanksRef.current.has(fresh.bank_name)
                        ? before.include && fresh.include
                        : fresh.include,
                };
            });
        });
    }, [initialBanks]);

    // Same partial-send story as the modal: some banks got the email, one did
    // not, and the response is a validation error. The server flashes which ones
    // made it; untick exactly those so a retry is only the banks still missing.
    // Read from the page props, not from onError — Inertia hands that callback
    // the errors bag and nothing else.
    const partialSend = usePage().props?.flash?.bankSendPartial;
    const handledPartialRef = useRef(null);
    useEffect(() => {
        if (!partialSend?.sent?.length) {
            return;
        }
        const signature = JSON.stringify(partialSend);
        if (handledPartialRef.current === signature) {
            return;
        }
        handledPartialRef.current = signature;

        const done = new Set(partialSend.sent);
        done.forEach((n) => touchedBanksRef.current.add(n));
        setBanks((prev) => prev.map((b) => (done.has(b.bank_name) ? { ...b, include: false } : b)));
        handleToast({
            message: `Enviado a ${partialSend.sent.length} banco(s), falhou ${partialSend.failed?.length ?? 0}.`,
            description: `Já receberam: ${partialSend.sent.join(', ')}. Reenvia só a ${(partialSend.failed || []).join(', ')}.`,
            type: 'error',
        });
    }, [partialSend]);
    const [note, setNote] = useState('');
    const [subject, setSubject] = useState('');
    const [date, setDate] = useState('');
    const [time, setTime] = useState('');
    // Daily reminder hour editor (LF-118).
    const [dailyTime, setDailyTime] = useState(banksDailyReminderTime || '09:00');
    const [dailyInterval, setDailyInterval] = useState(Number(banksReminderInterval) || 1);
    const [editDaily, setEditDaily] = useState(false);

    // Anexos do email personalizado (LF-356): documentos já no processo e
    // ficheiros novos carregados aqui.
    const [attachedDocIds, setAttachedDocIds] = useState([]);
    const [uploads, setUploads] = useState([]);
    const fileInputRef = useRef(null);

    const remindersOn = !!banksAutoRemindersEnabled && !!banksDailyReminderTime;

    const setBank = (idx, patch) => setBanks((prev) => prev.map((b, i) => {
        if (i !== idx) {
            return b;
        }
        // Remember that this row's tick is hers, so the props re-sync above
        // does not undo it on the next reload.
        if ('include' in patch) {
            touchedBanksRef.current.add(b.bank_name);
        }

        // A contact field typed by hand is hers until it is saved: the props
        // re-sync must not replace it while she is still typing.
        for (const field of CONTACT_FIELDS) {
            if (field in patch) {
                markDirty(b.bank_name, field, true);
            }
        }

        return { ...b, ...patch };
    }));

    const markDirty = (bankName, field, on) => {
        const map = dirtyFieldsRef.current;
        const set = map.get(bankName) || new Set();
        if (on) set.add(field); else set.delete(field);
        map.set(bankName, set);
    };

    const recipients = () => banks
        .filter((b) => b.include && b.email.trim())
        .map((b) => ({
            bank_name: b.bank_name,
            email: b.email.trim(),
            gestor_nome: b.gestor_nome.trim() || null,
            gestor_contacto: b.gestor_contacto.trim() || null,
        }));

    const scheduledAt = () => (date && time ? `${date} ${time}:00` : null);

    const toggleDoc = (id) => setAttachedDocIds((prev) => (
        prev.includes(id) ? prev.filter((d) => d !== id) : [...prev, id]
    ));

    // The process documents grouped by holder, in the order the checklist
    // presents them ("1º Titular", "2º Titular", "Documentos Comuns").
    //
    // They arrive interleaved by creation order, and on a two-holder process
    // nearly every type exists twice — ungrouped, telling whose a row was meant
    // reading the suffix of every single one.
    //
    // On a single-holder process `holder` is null, so one group comes out with
    // no heading, which is how the list already read.
    const documentGroups = useMemo(() => {
        const byHolder = new Map();
        for (const doc of processDocuments) {
            const key = doc.holder || '';
            if (!byHolder.has(key)) byHolder.set(key, { key: key || 'sem-titular', label: doc.holder || null, docs: [] });
            byHolder.get(key).docs.push(doc);
        }
        return [...byHolder.values()];
    }, [processDocuments]);

    const allDocsSelected = processDocuments.length > 0
        && attachedDocIds.length === processDocuments.length;

    const toggleAllDocs = () => setAttachedDocIds(
        allDocsSelected ? [] : processDocuments.map((d) => d.id)
    );

    const addUploads = (fileList) => {
        const incoming = Array.from(fileList || []);
        const tooBig = incoming.filter((f) => f.size > MAX_ATTACHMENT_BYTES);
        if (tooBig.length) {
            handleToast({
                message: 'Anexo demasiado grande.',
                description: `${tooBig.map((f) => f.name).join(', ')} — o limite é 15 MB por ficheiro.`,
                type: 'error',
            });
        }
        const accepted = incoming.filter((f) => f.size <= MAX_ATTACHMENT_BYTES);
        setUploads((prev) => {
            const next = [...prev, ...accepted];
            if (next.length > MAX_ATTACHMENTS) {
                handleToast({ message: `No máximo ${MAX_ATTACHMENTS} anexos por email.`, type: 'error' });
                return next.slice(0, MAX_ATTACHMENTS);
            }
            return next;
        });
        if (fileInputRef.current) fileInputRef.current.value = '';
    };

    const removeUpload = (idx) => setUploads((prev) => prev.filter((_, i) => i !== idx));

    // Os três campos da grelha (gestor, email, contacto) ficam NESTE processo
    // (proposal_bank_managers) — o mesmo que o mapa de simulação usa para
    // "Dados do Gestor Responsável". Nunca vão para o cadastro partilhado do
    // banco (LF-100449): isso mudava o contacto nos processos de todas as
    // gestoras. Sem gravar ao sair do campo, escrever o nome do gestor e
    // recarregar a página perdia-o em silêncio.
    const persistBankField = (idx, field) => {
        const bank = banks[idx];
        if (!bank?.id || !canManage) return;
        const saved = (bankContacts || []).find((c) => c.bank_name === bank.bank_name);
        const current = (bank[field] || '').trim();
        if (((saved?.[field] || '')) === current) { markDirty(bank.bank_name, field, false); return; } // sem alteração
        router.patch(route('process.update-bank-manager', { id: proposalId }), { bank_name: bank.bank_name, [field]: current || null }, {
            preserveScroll: true,
            preserveState: true,
            // Saved: from here the card shows what the server resolves (clearing a
            // field falls back to the shared value instead of staying blank until
            // a reload).
            onSuccess: () => markDirty(bank.bank_name, field, false),
            onError: (e) => handleToast({ message: 'Não foi possível guardar', description: Object.values(e)[0] || 'Tenta novamente.', type: 'error' }),
        });
    };

    // Attachments ride along as real File objects; Inertia spots them and
    // switches the request to multipart on its own.
    const post = (routeName, payload, successMsg, { resetCompose = false } = {}) => {
        setBusy(true);
        router.post(route(routeName, { id: proposalId }), payload, {
            preserveScroll: true,
            onSuccess: () => {
                handleToast({ message: successMsg, type: 'success' });
                dirtyFieldsRef.current.clear(); // o servidor guardou o que seguiu
                if (resetCompose) {
                    setNote('');
                    setSubject('');
                    setAttachedDocIds([]);
                    setUploads([]);
                    setDate('');
                    setTime('');
                }
            },
            onError: (e) => handleToast({
                message: 'Não foi possível concluir',
                description: Object.values(e)[0],
                type: 'error',
            }),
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
    const cancelScheduled = () => {
        if (!nextScheduled?.id) return;
        post(
            'process.cancel-scheduled-bank-send',
            { scheduled_id: nextScheduled.id },
            'Envio agendado cancelado.'
        );
    };

    const handleSendReminderNow = () => {
        if (!validateBanks()) return;
        post('process.send-documents-to-banks', { note: DEFAULT_REMINDER, recipients: recipients(), document_ids: [] }, 'Lembrete enviado aos bancos.');
    };

    // Daily reminder (LF-118 + LF-355): the hour IS the switch — setting one
    // arms the cadence on this process, clearing it disarms it.
    const saveDailyTime = () => {
        if (!dailyTime) return handleToast({ message: 'Escolhe a hora do lembrete diário.', type: 'error' });
        setEditDaily(false);
        // The date the first one leaves on is in the box (banksNextReminderOn),
        // computed by the command — "a partir de amanhã" is only true daily.
        post('process.banks-daily-reminder', { time: dailyTime, interval: dailyInterval },
            `Lembretes automáticos ligados — ${reminderIntervalLabel(dailyInterval).toLowerCase()} às ${dailyTime}.`);
    };
    const disableDaily = () => {
        setEditDaily(false);
        post('process.banks-daily-reminder', { time: null }, 'Lembretes automáticos desligados.');
    };

    // Per-bank "already replied" (LF-118). It marks that bank and only that
    // bank — closing the cadence is always the explicit button (LF-358).
    const toggleBankResponded = (bankName, responded) => {
        post('process.bank-responded', { bank_name: bankName, responded },
            responded ? 'Banco marcado como respondido.' : 'Resposta do banco desmarcada.');
    };

    // "Retirar da seleção" (LF-355) — takes one bank out of the daily cadence
    // without claiming it answered. Marking a reply that never happened was the
    // only way to do this before, and it lied to the process's own record.
    const toggleBankMuted = (bankName, muted) => {
        post('process.bank-reminders-mute', { bank_name: bankName, muted },
            muted ? 'Banco retirado dos lembretes automáticos.' : 'Banco de volta aos lembretes automáticos.');
    };

    const composePayload = (extra = {}) => {
        const payload = {
            note,
            recipients: recipients(),
            document_ids: attachedDocIds,
            ...extra,
        };
        if (subject.trim()) payload.subject = subject.trim();
        if (uploads.length) payload.attachments = uploads;
        return payload;
    };

    // Aba "Personalizar Email": enviar já.
    const handleSendCustomNow = () => {
        if (!note.trim()) return handleToast({ message: 'Escreve o email para o banco.', type: 'error' });
        if (!validateBanks()) return;
        post('process.send-documents-to-banks', composePayload(), 'Email enviado aos bancos.', { resetCompose: true });
    };

    // Aba "Personalizar Email": agendar.
    const handleScheduleCustom = () => {
        if (!note.trim()) return handleToast({ message: 'Escreve o email para o banco.', type: 'error' });
        if (!validateBanks()) return;
        if (!scheduledAt()) return handleToast({ message: 'Escolhe a data e a hora do envio.', type: 'error' });
        post('process.schedule-bank-send', composePayload({ scheduled_at: scheduledAt() }), 'Envio agendado.', { resetCompose: true });
    };

    // 'responded' | 'reopen' | null — which channel confirmation dialog is open.
    // The app's own dialogs, never window.confirm (page-wide convention).
    const [confirmAction, setConfirmAction] = useState(null);
    // O modal fecha com animação: enquanto sai, continua a mostrar o texto da
    // ação que se confirmou (o estado já voltou a null), em vez de trocar para
    // o da outra ação durante 200 ms.
    const lastConfirmActionRef = useRef(null);
    if (confirmAction) lastConfirmActionRef.current = confirmAction;
    const shownConfirmAction = confirmAction ?? lastConfirmActionRef.current;

    const confirmChannelAction = () => {
        const responded = confirmAction === 'responded';
        setConfirmAction(null);
        post(
            'process.mark-banks-responded',
            { responded },
            responded ? 'Lembretes automáticos desligados.' : 'Processo de novo à espera dos bancos.'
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
                <p className="text-sm text-neutral-600">Ainda não foram enviados emails aos bancos neste processo.</p>
            ) : (
                <div className="space-y-2 max-h-[380px] lg:max-h-[640px] overflow-y-auto">
                    {/* Mais alto em desktop (LF-100174): com o texto de cada
                        email agora legível, 380px davam para dois envios. */}
                    {bankEmailLogs.map((log, i) => (
                        <div key={i} className="flex items-start gap-3 bg-neutral-50 rounded-lg px-3 py-2">
                            <div className="bg-accent text-black text-xs font-black w-9 h-9 rounded-full flex items-center justify-center shrink-0">
                                {(SHORT[log.bank_name] || log.bank_name || '?').slice(0, 3).toUpperCase()}
                            </div>
                            <div className="flex-1 min-w-0">
                                <div className="flex flex-wrap items-center gap-2">
                                    <p className="text-sm font-semibold text-neutral-900 truncate">{SHORT[log.bank_name] || log.bank_name}</p>
                                    {log.is_reminder && (
                                        <span className="text-xs font-bold text-neutral-600 bg-neutral-100 rounded-full px-2 py-0.5">lembrete</span>
                                    )}
                                    {log.failed && (
                                        <span className="text-xs font-bold text-red-700 bg-red-100 rounded-full px-2 py-0.5">falhou — não enviado</span>
                                    )}
                                </div>
                                {/* Porque é que este email NÃO saiu (LF-1118): um
                                    envio agendado ou lembrete falha sem ninguém ao
                                    ecrã, e o motivo vivia só no log do servidor. */}
                                {log.failed && log.failure_reason && (
                                    <p className="text-xs font-medium text-red-700">{log.failure_reason}</p>
                                )}
                                {/* O que o email dizia, não só que saiu (LF-1085):
                                    com vários lembretes e emails personalizados por
                                    banco as linhas eram indistinguíveis umas das
                                    outras. Registos anteriores a esta alteração não
                                    têm resumo — mostram só o assunto.
                                    O resumo deixou de ficar preso a duas linhas
                                    (LF-100174): um email de tamanho normal lê-se
                                    inteiro; os longos abrem com "Ver tudo". Os
                                    registos anteriores a esta alteração guardam só
                                    os primeiros 160 caracteres — é o que há. */}
                                {log.subject && (
                                    <p className="text-xs font-medium text-neutral-800 truncate" title={log.subject}>{log.subject}</p>
                                )}
                                <MessagePreview text={log.body_preview} className="text-xs text-neutral-600" />
                                {/* WHICH documents went, not just that some did
                                    (LF-353 made the partial send the normal way
                                    of working). The ZIP travels as one file, so
                                    this line is the only record of what each
                                    bank received.
                                    Three states, most informative first: full
                                    labels → categories only (what survives the
                                    RGPD purge) → the old "documentos em anexo",
                                    which is what rows written before this still
                                    show. */}
                                {(() => {
                                    const groups = docsGroups(log);
                                    if (!groups.length) return null;
                                    const total = groups.reduce((n, g) => n + (g.count ?? g.items.length), 0);

                                    return (
                                        <div className="mt-1 mb-0.5" title={docsTitle(groups)}>
                                            <p className="text-xs font-semibold text-neutral-600">
                                                {total} documento{total === 1 ? '' : 's'} enviado{total === 1 ? '' : 's'}
                                            </p>
                                            {groups.map((g, gi) => (
                                                <p key={gi} className="text-xs text-neutral-600 line-clamp-2">
                                                    {g.holder && (
                                                        <span className="font-semibold text-neutral-700">{g.holder}: </span>
                                                    )}
                                                    {g.items.join(', ')}
                                                </p>
                                            ))}
                                        </div>
                                    );
                                })()}
                                <p className="text-xs text-neutral-600 truncate">
                                    {log.recipient_email}
                                    {/* LF-1100: quem seguiu em CC. */}
                                    {log.cc?.length ? ` · CC: ${log.cc.join(', ')}` : ''}
                                    {log.has_documents && !docsGroups(log).length ? ' · documentos em anexo' : ''}
                                    {log.attachment_names?.length ? ` · ${log.attachment_names.join(', ')}` : ''}
                                </p>
                            </div>
                            <span className="text-xs text-neutral-600 whitespace-nowrap">{log.sent_at_formatted}</span>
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
                    {/* w-32, não w-28: a caixa e o intervalo comem 28px, e em
                        w-28 sobravam 84px para o nome — "Novobanco" precisa de
                        91 e transbordava por cima do campo do gestor. Largura
                        fixa (e não min-w) de propósito: é o que mantém os campos
                        alinhados de linha para linha quando há vários bancos. */}
                    <label className="flex items-center gap-2 sm:w-32 shrink-0 cursor-pointer">
                        <input
                            type="checkbox"
                            checked={b.include}
                            onChange={(e) => setBank(idx, { include: e.target.checked })}
                            className="w-5 h-5 rounded-none accent-accent cursor-pointer shrink-0"
                        />
                        <span className="font-bold text-sm text-neutral-900">{b.label}</span>
                    </label>
                    <input
                        type="text"
                        value={b.gestor_nome}
                        onChange={(e) => setBank(idx, { gestor_nome: e.target.value })}
                        onBlur={() => persistBankField(idx, 'gestor_nome')}
                        placeholder="Nome do Gestor Responsável"
                        className={`flex-1 min-w-0 rounded-lg text-sm px-3 py-1.5 border-0 focus:outline-none focus:ring-2 focus:ring-accent ${b.include ? 'bg-accent/20' : 'bg-neutral-50'}`}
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
                                : `border-0 ${b.include ? 'bg-accent/20' : 'bg-neutral-50'}`
                        }`}
                    />
                    <input
                        type="text"
                        value={b.gestor_contacto}
                        onChange={(e) => setBank(idx, { gestor_contacto: e.target.value })}
                        onBlur={() => persistBankField(idx, 'gestor_contacto')}
                        placeholder="Contacto"
                        className={`flex-1 min-w-0 rounded-lg text-sm px-3 py-1.5 border-0 focus:outline-none focus:ring-2 focus:ring-accent ${b.include ? 'bg-accent/20' : 'bg-neutral-50'}`}
                    />
                    {/* Per-bank state (LF-118/LF-355) — the column has a fixed
                        width on every row so the grid stays aligned; the
                        controls only exist for banks this process actually
                        emailed. Two separate decisions live here: the bank
                        answered, and the GC took it out of the cadence. Either
                        stops the reminders; only the first says anything about
                        the bank, which is why "retirar dos lembretes" had to
                        exist instead of faking a reply. */}
                    {hasContactedBanks && (
                        <div className="sm:w-[168px] shrink-0 flex flex-col items-start sm:items-end gap-0.5">
                            {contactedBankNames.has(b.bank_name) && (
                                responses[b.bank_name]?.responded ? (
                                    <Button className="text-success whitespace-nowrap" variant="secondary" size="sm"
                                        type="button"
                                        onClick={() => toggleBankResponded(b.bank_name, false)}
                                        disabled={!canManage || busy}
                                        title={`Respondeu em ${responses[b.bank_name].responded_at}. Clica para desmarcar.`}
                                    >
                                        ✓ Respondeu
                                    </Button>
                                ) : (
                                    <button
                                        type="button"
                                        onClick={() => toggleBankResponded(b.bank_name, true)}
                                        disabled={!canManage || busy}
                                        title={`Marca que ${b.label} já respondeu — só este banco, e deixa de receber os lembretes.`}
                                        className="text-xs font-bold text-neutral-700 border border-neutral-200 rounded-full px-3 py-1.5 hover:bg-neutral-50 disabled:opacity-60 whitespace-nowrap"
                                    >
                                        Marcar resposta
                                    </button>
                                )
                            )}
                            {/* The two mute states do NOT depend on the cadence
                                in the same way.

                                "Retirar dos lembretes" only means something
                                when there are reminders to be pulled out of. It
                                used to render unconditionally, and since NO
                                process has the cadence armed (that is the
                                guarantee L&F asked for — nothing leaves on its
                                own unless someone turns it on), in practice it
                                was always in the wrong state: the box said
                                "Lembretes automáticos desligados · Nenhum email
                                sai sozinho para um banco" and right beside it
                                offered to pull a bank out of a cadence that
                                does not exist. Clicking muted a bank against
                                nothing — and the mute PERSISTS, so turning the
                                reminders on later left that bank silent with
                                nothing on the enabling screen to say why.

                                "Fora dos lembretes · repor" stays visible even
                                with the cadence off: it is the only way back
                                for an already-muted bank, and hiding it would
                                strand it in that state. */}
                            {contactedBankNames.has(b.bank_name) && !responses[b.bank_name]?.responded && (
                                responses[b.bank_name]?.reminders_muted ? (
                                    <button
                                        type="button"
                                        onClick={() => toggleBankMuted(b.bank_name, false)}
                                        disabled={!canManage || busy}
                                        title={`Fora dos lembretes desde ${responses[b.bank_name].reminders_muted_at}. Clica para o repor.`}
                                        className="text-xs font-semibold text-amber-700 underline disabled:opacity-60 whitespace-nowrap"
                                    >
                                        Fora dos lembretes · repor
                                    </button>
                                ) : remindersOn ? (
                                    <button
                                        type="button"
                                        onClick={() => toggleBankMuted(b.bank_name, true)}
                                        disabled={!canManage || busy}
                                        title={`Tira ${b.label} dos lembretes automáticos sem registar uma resposta que não houve.`}
                                        className="text-xs text-neutral-600 hover:text-neutral-700 underline disabled:opacity-60 whitespace-nowrap"
                                    >
                                        Retirar dos lembretes
                                    </button>
                                ) : null
                            )}
                            {contactedBankNames.has(b.bank_name) && !responses[b.bank_name]?.responded && reminderCounts[b.bank_name] > 0 && (
                                <span className="text-xs text-neutral-600 whitespace-nowrap">
                                    {reminderCounts[b.bank_name]} lembrete{reminderCounts[b.bank_name] === 1 ? '' : 's'} enviado{reminderCounts[b.bank_name] === 1 ? '' : 's'}
                                </span>
                            )}
                        </div>
                    )}
                </div>
            ))}
        </div>
    );

    // Bloco de anexos do email personalizado (LF-356).
    const attachmentsBlock = (
        <div className="mb-4">
            <p className="text-sm text-neutral-700 mb-2 font-semibold">Anexos</p>

            {/* Grouped by holder, and without repeating the type.
                Every row used to read "Declaração de IRS + Nota de Liquidação ·
                1º Titular · Declaração de IRS + Nota de Liquidação" — the type
                twice, with the only new information ("1º Titular") last, behind
                the noise. With two holders that is ~14 documents interleaved by
                creation order (1º, 2º, 1º, 2º…) in a flat 160px box: telling
                whose was whose meant reading the suffix of every row. With a
                single holder there are no headings — nothing to tell apart. */}
            {processDocuments.length > 0 && (
                <div className="border border-neutral-100 rounded-2xl p-3 mb-3 max-h-[280px] overflow-y-auto">
                    <div className="flex items-center justify-between gap-3 mb-2">
                        <p className="text-xs text-neutral-600">
                            Documentos deste processo
                            {attachedDocIds.length > 0 && (
                                <span className="text-neutral-600"> · {attachedDocIds.length} selecionado{attachedDocIds.length === 1 ? '' : 's'}</span>
                            )}
                        </p>
                        {/* With 14 documents, "send everything" was 14 clicks. */}
                        <button
                            type="button"
                            onClick={toggleAllDocs}
                            className="text-xs font-bold text-accent-ink underline shrink-0"
                        >
                            {allDocsSelected ? 'Limpar seleção' : 'Selecionar todos'}
                        </button>
                    </div>

                    {documentGroups.map((group) => (
                        <div key={group.key} className="mb-3 last:mb-0">
                            {group.label && (
                                <p className="text-xs font-bold text-neutral-600 uppercase tracking-wide mb-1">
                                    {group.label}
                                </p>
                            )}
                            <div className={`space-y-1 ${group.label ? 'pl-1' : ''}`}>
                                {group.docs.map((doc) => (
                                    <label key={doc.id} className="flex items-center gap-2 cursor-pointer text-sm text-neutral-800">
                                        <input
                                            type="checkbox"
                                            checked={attachedDocIds.includes(doc.id)}
                                            onChange={() => toggleDoc(doc.id)}
                                            className="w-4 h-4 rounded-none accent-accent shrink-0"
                                        />
                                        <span className="truncate" title={`${doc.category || doc.type || ''} — ${doc.name}`}>
                                            {doc.name}
                                        </span>
                                        {/* Only when it adds something. The name
                                            is nearly always the type itself —
                                            or the type plus a discriminator
                                            ("Cartão de Cidadão (1)"), and
                                            repeating it after that says
                                            nothing either. */}
                                        {doc.type && !String(doc.name || '').startsWith(doc.type) && (
                                            <span className="text-xs text-neutral-600 truncate hidden sm:inline">· {doc.type}</span>
                                        )}
                                    </label>
                                ))}
                            </div>
                        </div>
                    ))}
                </div>
            )}

            <div className="flex flex-wrap items-center gap-3">
                <button
                    type="button"
                    onClick={() => fileInputRef.current?.click()}
                    disabled={!canManage || busy}
                    className="inline-flex items-center gap-2 border-2 border-accent text-accent-ink px-4 py-2 rounded-full text-sm font-bold hover:bg-accent/10 disabled:opacity-60"
                >
                    <FaPaperclip /> Anexar ficheiro
                </button>
                <input
                    ref={fileInputRef}
                    type="file"
                    multiple
                    // Mirrors the server's whitelist so the picker does not
                    // offer what the send will refuse. The server is the one
                    // that decides — this only saves a wasted upload.
                    accept={ALLOWED_ATTACHMENT_ACCEPT}
                    className="hidden"
                    onChange={(e) => addUploads(e.target.files)}
                />
                <span className="text-xs text-neutral-600">Até {MAX_ATTACHMENTS} ficheiros, 15 MB cada. Documentos, imagens ou ZIP.</span>
            </div>

            {uploads.length > 0 && (
                <div className="flex flex-wrap gap-2 mt-3">
                    {uploads.map((file, i) => (
                        <span key={`${file.name}-${i}`} className="inline-flex items-center gap-2 bg-neutral-50 rounded-full pl-3 pr-2 py-1 text-xs text-neutral-800 max-w-full">
                            <span className="truncate" title={file.name}>{file.name}</span>
                            <button type="button" onClick={() => removeUpload(i)} className="text-neutral-600 hover:text-red-600 shrink-0" title="Remover anexo">
                                <FaTimes />
                            </button>
                        </span>
                    ))}
                </div>
            )}
        </div>
    );

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            {/* Header */}
            <div className="flex items-center justify-between mb-4">
                <h2 className="text-xl font-bold text-neutral-900">Comunicação com os Bancos</h2>
                <div className="flex items-center gap-2">
                    <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent-ink p-1" title={collapsed ? 'Expandir' : 'Recolher'}>
                        <FaChevronDown className={`transition-transform ${collapsed ? '-rotate-90' : ''}`} />
                    </button>
                </div>
            </div>

            {!collapsed && (
                <>
                    {/* Canal "fechado" = automação desligada. A caixa continua
                        inteira: escrever a um banco tem de ser sempre possível
                        (L&F, 19/08 — LF-357). */}
                    {responded && (
                        <div className="flex flex-wrap items-center gap-2 bg-green-50 border border-green-200 rounded-2xl px-4 py-3 mb-5">
                            <span className="w-2.5 h-2.5 rounded-full bg-green-500 shrink-0" />
                            <p className="text-sm text-green-800">
                                Marcado como respondido por todos os bancos{banksRespondedAt ? <> em <strong>{banksRespondedAt}</strong></> : null}
                                {banksRespondedByName ? <> (por {banksRespondedByName})</> : null}. Os lembretes automáticos estão
                                desligados — escrever aos bancos continua disponível aqui.
                            </p>
                            {canManage && (
                                <button type="button" onClick={() => setConfirmAction('reopen')} disabled={busy} className="ml-auto text-xs font-semibold text-green-700 hover:underline shrink-0">
                                    Voltar a aguardar respostas
                                </button>
                            )}
                        </div>
                    )}

                    {/* Abas */}
                    <div className="flex flex-wrap gap-2 mb-4">
                        <button type="button" onClick={() => setTab('lembrete')}
                            className={`px-4 py-2 rounded-full text-sm font-bold transition-colors ${tab === 'lembrete' ? 'bg-primary text-white' : 'bg-neutral-50 text-neutral-700 hover:bg-neutral-100'}`}>
                            Lembretes
                        </button>
                        <button type="button" onClick={() => setTab('personalizar')}
                            className={`px-4 py-2 rounded-full text-sm font-bold transition-colors ${tab === 'personalizar' ? 'bg-primary text-white' : 'bg-neutral-50 text-neutral-700 hover:bg-neutral-100'}`}>
                            Personalizar Email
                        </button>
                    </div>

                    {tab === 'lembrete' ? (
                        <>
                            {/* Lembrete automático DIÁRIO (LF-118/LF-355): sai
                                todos os dias à hora definida, a partir do dia
                                seguinte ao primeiro envio, só aos bancos sem
                                resposta — e só se a GC o tiver ligado. */}
                            {remindersOn && !responded ? (
                                // Armed — but "armed" and "will actually send" are
                                // not the same thing. Once every contacted bank has
                                // replied or been pulled out, the cadence has nobody
                                // left to chase and goes out to no one. Promising a
                                // daily email in an amber warning while nothing can
                                // possibly be sent is the box telling the GC
                                // something untrue, so say the quiet state plainly
                                // and drop the alarm colour with it.
                                hasContactedBanks && outstandingContactedCount === 0 ? (
                                    <div className="flex flex-wrap items-center gap-2 bg-neutral-50 border border-neutral-100 text-neutral-800 rounded-2xl px-4 py-3 mb-4">
                                        <FaRegClock className="shrink-0 text-accent-ink" />
                                        <p className="text-sm">
                                            A cadência está <strong>ligada ({reminderIntervalLabel(banksReminderInterval).toLowerCase()}) às {banksDailyReminderTime}</strong>, mas neste momento
                                            não há nenhum banco por responder — <strong>não sai nenhum email</strong>. Volta a
                                            sair assim que repuseres um banco nos lembretes ou contactares um banco novo.
                                        </p>
                                        {canManage && (
                                            <button type="button" onClick={() => setEditDaily((v) => !v)} className="ml-auto text-sm font-bold underline shrink-0">
                                                Alterar horário ou frequência
                                            </button>
                                        )}
                                    </div>
                                ) : (
                                    <div className="flex flex-wrap items-center gap-2 bg-accent/90 text-black rounded-2xl px-4 py-3 mb-4">
                                        <FaExclamationTriangle className="shrink-0" />
                                        {/* States the date the next reminder
                                            actually leaves on, computed by the
                                            command that sends it. It used to
                                            name the first-send anchor and let
                                            the GC work the rest out — which put
                                            two unrelated times in one sentence
                                            (09:00 the reminder, 08:40 the send)
                                            and went stale: arming the cadence
                                            days after that send still starts
                                            tomorrow, while the sentence pointed
                                            at the day after the send. */}
                                        <p className="text-sm">
                                            O lembrete automático sai <strong>{reminderIntervalLabel(banksReminderInterval).toLowerCase()} às {banksDailyReminderTime}</strong>,
                                            apenas para os bancos que ainda não responderam
                                            {outstandingContactedCount > 0 && (
                                                <> — neste momento <strong>{outstandingContactedCount}</strong></>
                                            )}
                                            .
                                            {banksNextReminderOn && (
                                                <> O próximo sai a <strong>{banksNextReminderOn}</strong>.</>
                                            )}
                                        </p>
                                        {canManage && (
                                            <button type="button" onClick={() => setEditDaily((v) => !v)} className="ml-auto text-sm font-bold underline shrink-0">
                                                Alterar horário ou frequência
                                            </button>
                                        )}
                                    </div>
                                )
                            ) : (
                                <div className="bg-neutral-50 border border-neutral-100 rounded-2xl px-4 py-3 mb-4">
                                    <p className="text-sm text-neutral-800 font-semibold mb-1">Lembretes automáticos desligados</p>
                                    <p className="text-sm text-neutral-700">
                                        Nenhum email sai sozinho para um banco. Se quiseres a insistência neste
                                        processo, escolhe a hora e a frequência e liga-a — o primeiro lembrete sai ao fim
                                        do intervalo escolhido, contado a partir do dia em que os ligas (com
                                        «{reminderIntervalLabel(dailyInterval)}», {firstReminderPhrase(dailyInterval)}), nunca
                                        antes do dia seguinte ao envio da documentação, e repete-se com essa frequência,
                                        só para os bancos que ainda não responderem.
                                    </p>
                                </div>
                            )}

                            {(editDaily || !remindersOn) && canManage && !responded && (
                                <div className="flex flex-wrap items-center gap-3 mb-4">
                                    <label className="relative inline-flex items-center gap-2 bg-neutral-50 rounded-full px-4 py-2 text-sm text-neutral-800 cursor-pointer">
                                        <FaRegClock className="text-accent-ink" />
                                        <input type="time" value={dailyTime} onChange={(e) => setDailyTime(e.target.value)} className={SINGLE_ICON_DATETIME_INPUT} />
                                    </label>
                                    {/* LF-1098: frequência, ao lado da hora. */}
                                    <select
                                        aria-label="Frequência do lembrete automático"
                                        value={dailyInterval}
                                        onChange={(e) => setDailyInterval(Number(e.target.value))}
                                        className="bg-neutral-50 rounded-full px-4 py-2 text-sm text-neutral-800 border-0"
                                    >
                                        {REMINDER_INTERVALS.map((o) => (
                                            <option key={o.value} value={o.value}>{o.label}</option>
                                        ))}
                                    </select>
                                    <Button variant="dark" type="button" onClick={saveDailyTime} disabled={busy}
>
                                        {remindersOn ? 'Guardar horário e frequência' : 'Ligar lembretes automáticos'}
                                    </Button>
                                    {remindersOn && (
                                        <button type="button" onClick={disableDaily} disabled={busy}
                                            className="text-sm font-bold text-red-600 underline disabled:opacity-60">
                                            Desligar lembretes automáticos
                                        </button>
                                    )}
                                </div>
                            )}

                            {/* Um envio agendado, vindo de QUALQUER um dos dois
                                sítios que agendam: a aba "Personalizar Email" aqui
                                ao lado, e o "Agendar Envio" do modal dos documentos
                                ("Escreve aqui uma nota para o banco"). Os dois usam
                                o mesmo endpoint, e isto anunciava os dois como
                                "envio personalizado" — de modo que um dossier
                                agendado era descrito à GC como um email à medida,
                                que é precisamente a coisa que ele não leva. É o
                                `document_ids` que os distingue, e os bancos são
                                nomeados porque um agendamento é a única ação da
                                caixa cujo efeito só se vê no dia seguinte. */}
                            {nextScheduled && (
                                <div className={`flex flex-wrap items-center gap-2 rounded-2xl px-4 py-3 mb-4 ${nextScheduledDue ? 'bg-accent/90 text-black' : 'bg-neutral-50 text-neutral-800'}`}>
                                    {/* LF-100109: passada a hora, a caixa NÃO desaparece —
                                        PROD não corre o scheduler ao minuto, e sumir pela
                                        hora do relógio seria afirmar um envio que pode não
                                        ter saído. O texto passa a "está a ser enviado…" e a
                                        caixa só sai quando o servidor deixar de reportar o
                                        envio como pendente (efeito de reload lá em cima). */}
                                    {nextScheduledDue
                                        ? <FaSpinner className="shrink-0 animate-spin" />
                                        : <FaRegCalendarAlt className="shrink-0 text-accent-ink" />}
                                    <p className="text-sm">
                                        Há um{' '}
                                        <strong>
                                            {nextScheduled.has_documents
                                                ? 'envio de documentação'
                                                : 'email personalizado'}
                                        </strong>{' '}
                                        agendado para{' '}
                                        <strong>{String(nextScheduled.scheduled_at).slice(0, 10).split('-').reverse().join('-')}</strong>{' '}
                                        às <strong>{String(nextScheduled.scheduled_at).slice(11, 16)}</strong>
                                        {nextScheduled.bank_names?.length
                                            ? <>, para <strong>{nextScheduled.bank_names.join(', ')}</strong></>
                                            : null}
                                        .
                                        {nextScheduledDue && (
                                            <> <strong>Está a ser enviado…</strong> Assim que sair, passa ao histórico.</>
                                        )}
                                        {/* A GC pode ter marcado respostas DEPOIS de
                                            agendar. O envio sai na mesma — é
                                            documentação, não um lembrete — mas ela
                                            não tem por onde saber, e amanhã de manhã
                                            já não se lembra de o ter agendado. */}
                                        {alreadyRepliedOnSchedule.length > 0 && (
                                            <> Nota: <strong>{alreadyRepliedOnSchedule.join(', ')}</strong>{' '}
                                            {alreadyRepliedOnSchedule.length === 1 ? 'já respondeu' : 'já responderam'} entretanto.</>
                                        )}
                                    </p>
                                    {/* Stays while the SERVER still reports the send as pending,
                                        past its moment too: until the scheduler picks it up the
                                        server still cancels it, and that is exactly when a GC who
                                        spots a mistake needs the button. */}
                                    {canManage && (
                                        <button
                                            type="button"
                                            onClick={cancelScheduled}
                                            disabled={busy}
                                            title="Cancela este envio agendado. Nada é enviado."
                                            className="ml-auto text-sm font-bold underline shrink-0 text-neutral-800 hover:text-black disabled:opacity-60">
                                            Cancelar envio
                                        </button>
                                    )}
                                </div>
                            )}

                            {/* Envios agendados que falharam (LF-1119): sem isto
                                um agendamento bloqueado desaparecia — a linha
                                ficava 'failed' na base de dados e nada a
                                mostrava, e a GC assumia que o envio tinha saído. */}
                            {failedScheduled.map((s) => {
                                // LF-100476: um envio parado de propósito (processo
                                // devolvido, etapa recuada, documento invalidado)
                                // fica `failed` na base de dados, mas não é uma falha:
                                // mostra-se neutro e com o motivo.
                                const stopped = String(s.error || '').startsWith('Cancelado');
                                return (
                                <div key={`failed-${s.id}`} className={`flex flex-wrap items-start gap-2 rounded-2xl px-4 py-3 mb-4 border ${stopped ? 'bg-neutral-50 border-neutral-100 text-neutral-800' : 'bg-red-50 border-red-200 text-red-800'}`}>
                                    <span className={`text-xs font-bold px-2 py-1 rounded-full whitespace-nowrap shrink-0 ${stopped ? 'bg-neutral-50 text-neutral-800' : 'bg-red-100 text-red-700'}`}>
                                        {stopped
                                            ? 'Cancelado'
                                            : String(s.error || '').startsWith('Envio bloqueado')
                                                ? 'Falhou — dossier incompleto'
                                                : 'Falhou — não enviado'}
                                    </span>
                                    <p className="text-sm flex-1 min-w-[12rem]">
                                        O <strong>{s.has_documents ? 'envio de documentação' : 'email personalizado'}</strong>{' '}
                                        agendado para{' '}
                                        <strong>{String(s.scheduled_at).slice(0, 10).split('-').reverse().join('-')}</strong>{' '}
                                        às <strong>{String(s.scheduled_at).slice(11, 16)}</strong>
                                        {s.bank_names?.length
                                            ? <> (para <strong>{s.bank_names.join(', ')}</strong>)</>
                                            : null}{' '}
                                        não saiu.
                                        {s.error && <> {s.error}</>}
                                    </p>
                                </div>
                                );
                            })}

                            {hasContactedBanks && (
                                <p className="text-sm text-neutral-700 mb-3">
                                    {/* A concordância segue o número de bancos
                                        CONTACTADOS, que é o sujeito da frase —
                                        não o dos que responderam. Com um único
                                        banco contactado e nenhuma resposta, o
                                        plural dava "0 de 1 banco … já
                                        responderam". */}
                                    <strong>{respondedContactedCount} de {contactedCount}</strong> banco{contactedCount === 1 ? '' : 's'} contactado{contactedCount === 1 ? '' : 's'} neste
                                    processo {contactedCount === 1 ? 'já respondeu' : 'já responderam'}
                                    {mutedContactedCount > 0 && (
                                        <> · <strong>{mutedContactedCount}</strong> fora dos lembretes</>
                                    )}
                                    {' · '}
                                    <strong>{outstandingContactedCount}</strong> por responder.
                                    {' '}Marcar um banco marca só esse.
                                </p>
                            )}

                            <p className="text-sm text-neutral-700 mb-1">Edita a seleção de Bancos que receberá este lembrete:</p>
                            {/* Mesmos três campos que no modal dos documentos: ficam
                                neste processo (LF-100449). */}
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
                            {bankGrid}

                            <div className="flex flex-wrap items-center justify-end gap-3">
                                {canManage && !responded && (
                                    <Button variant="dark" type="button" onClick={() => setConfirmAction('responded')} disabled={busy}
>
                                        Todos os bancos responderam
                                    </Button>
                                )}
                                <Button variant="primary" type="button" onClick={handleSendReminderNow} disabled={busy || !canManage}
>
                                    {busy ? <FaSpinner className="animate-spin" /> : null} Dispara o email agora
                                </Button>
                            </div>
                        </>
                    ) : (
                        <>
                            <p className="text-sm text-neutral-700 mb-3 font-semibold">Envia um email personalizado ao Banco</p>

                            {/* Sending now and scheduling are opposite actions,
                                and they lived in the SAME form: "Enviar Agora"
                                sat inside the date/time block, under the
                                heading "Agenda a data e hora em que o email será
                                enviado", while "Agendar" sat alone at the
                                bottom, on the far side of the bank grid. The
                                immediate button read as the one confirming the
                                schedule, and the scheduling one went unnoticed —
                                and both appeared BEFORE the recipients were
                                picked.
                                They are now two exclusive modes, on the same tab
                                pattern SendToBanksModal already uses ("Enviar" /
                                "Agendar Envio"): one possible action at a time,
                                always last and always after the bank grid. The
                                date and time exist only in the mode using
                                them. */}
                            <div className="flex flex-wrap gap-2 mb-4">
                                <button type="button" onClick={() => setCustomMode('enviar')}
                                    className={`px-4 py-2 rounded-full text-sm font-bold transition-colors ${customMode === 'enviar' ? 'bg-primary text-white' : 'bg-neutral-50 text-neutral-700 hover:bg-neutral-100'}`}>
                                    Enviar
                                </button>
                                <button type="button" onClick={() => setCustomMode('agendar')}
                                    className={`px-4 py-2 rounded-full text-sm font-bold transition-colors ${customMode === 'agendar' ? 'bg-primary text-white' : 'bg-neutral-50 text-neutral-700 hover:bg-neutral-100'}`}>
                                    Agendar Envio
                                </button>
                            </div>

                            <input
                                type="text"
                                value={subject}
                                onChange={(e) => setSubject(e.target.value)}
                                placeholder="Assunto (opcional — sem ele vai o assunto do processo)"
                                className="w-full bg-neutral-50 rounded-full text-sm text-neutral-800 placeholder-neutral-400 px-4 py-3 border-0 focus:outline-none focus:ring-2 focus:ring-accent mb-3"
                            />
                            {/* 8 linhas e redimensionável (LF-100174). */}
                            <MessageTextarea
                                value={note}
                                onChange={(e) => setNote(e.target.value)}
                                placeholder="Insere aqui as tuas observações…"
                                className="mb-4"
                            />

                            {attachmentsBlock}

                            <p className="text-sm text-neutral-700 mb-3 font-semibold">Escolhe os Bancos que receberão este email</p>
                            {bankGrid}

                            {customMode === 'agendar' && (
                                <>
                                    <p className="text-sm text-neutral-700 mb-2 font-semibold">Agenda a data e hora em que o email será enviado</p>
                                    <div className="flex flex-wrap items-center gap-3 mb-4">
                                        <label className="relative inline-flex items-center gap-2 bg-neutral-50 rounded-full px-4 py-2 text-sm text-neutral-800 cursor-pointer">
                                            <FaRegCalendarAlt className="text-accent-ink" />
                                            <input type="date" value={date} onChange={(e) => setDate(e.target.value)} className={SINGLE_ICON_DATETIME_INPUT} />
                                        </label>
                                        <label className="relative inline-flex items-center gap-2 bg-neutral-50 rounded-full px-4 py-2 text-sm text-neutral-800 cursor-pointer">
                                            <FaRegClock className="text-accent-ink" />
                                            <input type="time" value={time} onChange={(e) => setTime(e.target.value)} className={SINGLE_ICON_DATETIME_INPUT} />
                                        </label>
                                    </div>
                                </>
                            )}

                            <div className="flex flex-wrap items-center justify-end gap-3">
                                {customMode === 'enviar' ? (
                                    <Button variant="primary" type="button" onClick={handleSendCustomNow} disabled={busy || !canManage}
>
                                        {busy ? <FaSpinner className="animate-spin" /> : null} Enviar Agora
                                    </Button>
                                ) : (
                                    <Button variant="primary" type="button" onClick={handleScheduleCustom} disabled={busy || !canManage}
>
                                        {busy ? <FaSpinner className="animate-spin" /> : null} Agendar
                                    </Button>
                                )}
                            </div>
                        </>
                    )}

                    {/* Histórico sempre visível por baixo */}
                    <div className="border-t border-neutral-50 mt-6 pt-5">
                        {historyBlock}
                    </div>
                </>
            )}

            {/* Confirmação de desligar/reativar a automação — no padrão dos dialogs da página. */}
            <Modal
                show={!!confirmAction}
                onClose={() => setConfirmAction(null)}
                maxWidth="lg"
                labelledBy="banks-confirm-action-title"
            >
                <div className="p-6">
                    <h2 id="banks-confirm-action-title" className="text-lg font-black text-primary mb-3">
                        {shownConfirmAction === 'responded' ? 'Todos os bancos responderam?' : 'Voltar a aguardar respostas?'}
                    </h2>
                    <p className="text-sm text-neutral-700 mb-4">
                        {shownConfirmAction === 'responded'
                            ? 'Os lembretes automáticos são desligados e os agendamentos por sair são cancelados. Continuas a poder escrever aos bancos por aqui, com anexos, a qualquer momento.'
                            : 'O processo volta a contar como estando à espera dos bancos. Podes reativar os lembretes automáticos na aba "Lembretes"; o histórico mantém-se.'}
                    </p>
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button variant="secondary" type="button" onClick={() => setConfirmAction(null)}>
                            Cancelar
                        </Button>
                        <Button variant="dark" type="button" onClick={confirmChannelAction} disabled={busy}>
                            {shownConfirmAction === 'responded' ? 'Desligar lembretes' : 'Reabrir'}
                        </Button>
                    </div>
                </div>
            </Modal>
        </div>
    );
}
