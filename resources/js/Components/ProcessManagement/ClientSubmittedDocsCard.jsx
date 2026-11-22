// ClientSubmittedDocsCard.jsx
//
// Painel "Documentos Submetidos pelo Cliente" — tabela única, agrupada por
// categoria, com:
//   • seleção múltipla (por documento) + ações em massa (Aprovar / Rejeitar /
//     Download / Enviar para bancos);
//   • estado POR documento e POR categoria (Por validar / Aprovado / Rejeitado /
//     Não submetido);
//   • cabeçalho com contador "X/Y Categorias Validadas", última submissão e
//     histórico;
//   • lembrete de submissão para categorias ainda não entregues.
//
// + OtherDocumentsCard: "Outros Documentos" — upload livre com escolha de
//   categoria e titular + zona drag-drop.
import React, { useId, useMemo, useState, useRef } from 'react';
import { router, usePage } from '@inertiajs/react';
import { FaChevronDown, FaEye, FaExclamationTriangle, FaEnvelope, FaSpinner, FaPlus } from 'react-icons/fa';
import { ExternalLink, Trash2 } from 'lucide-react';
import axios from 'axios';
import { handleToast } from '@/Components/toast';
import DeleteConfirmationDialog from '@/Components/DeleteConfirmationDialog';
import { maybeCompressImage } from '@/lib/compressImage';
import { validationCounterState } from '@/lib/docValidation';
import { useCollapseMemory, useCollapsedSectionsMemory } from '@/lib/collapseMemory';
import { uploadDisabledNotice } from '@/Utils/uploadDisabledNotice';
import { pressable, PRESSABLE_FOCUS } from "@/lib/pressable";
import Modal from '@/Components/Modal';
import { Button } from '@/Components/ui/button';
import { fieldClass } from '@/lib/fieldStyles';
import { cn } from '@/lib/utils';
import { useHolderNouns } from "@/lib/holderNouns";
import CitizenCardSuggestions, { CitizenCardExtractionAction, CitizenCardExtractionCheckbox, CitizenCardOcrUnavailable, useCitizenCardOcr } from './CitizenCardSuggestions';
import { citizenCardOcrAccess, citizenCardOcrNeedsReview } from '@/lib/citizenCardOcr';

// On a type whose documents are paused (Documentos Exigidos) no documents
// request goes out, so the client has no documents page: nothing the team
// uploads reaches him. The server says so per process.
function useDocumentsPaused() {
    return !!usePage().props?.proposal?.fundingProposal?.documents_paused;
}

// Cores da marca: accent (#EAB849, dourado), primary (#333, escuro).
const STATUS = {
    pending:       { label: 'Por validar',   dot: 'bg-cyan-400',  badge: 'bg-blue-100 text-blue-600' },
    approved:      { label: 'Aprovado',      dot: 'bg-green-500', badge: 'bg-green-100 text-green-700' },
    rejected:      { label: 'Rejeitado',     dot: 'bg-red-500',   badge: 'bg-red-100 text-red-500' },
    nao_submetido: { label: 'Não submetido', dot: 'bg-amber-400', badge: 'bg-red-500 text-white' },
    // Documento OPCIONAL por entregar: nunca bloqueia a submissão nem a aprovação
    // (LF-119, ex.: "Escritura do imóvel" na Transferência). Não pode vestir o
    // vermelho de "Não submetido" de um obrigatório em falta — usa um estilo
    // neutro para o gestor perceber logo que não está à espera de nada.
    nao_submetido_opcional: { label: 'Opcional — não entregue', dot: 'bg-neutral-200', badge: 'bg-neutral-50 text-neutral-600' },
    // Identification collected at registration that is not a Cartão de Cidadão:
    // on file, outside the validation cycle, so it carries no verdict.
    // Identification kept on file / staff uploads outside the cycle. Only the
    // dot renders (the per-file text is the ProvenanceBadge, "Carregado por X").
    arquivo:       { label: 'Carregado pela equipa', dot: 'bg-neutral-200', badge: 'bg-neutral-50 text-neutral-700' },
};

// The checklist slot the identification lands in is flagged `is_cc_slot` by
// $buildChecklistRow in ProcessManagementController (its kind, not its title,
// which the admin can edit).

const IDENTITY_TYPE_LABELS = {
    cc: 'Cartão de Cidadão',
    passport: 'Passaporte',
    titulo_residencia: 'Título de Residência',
    other: 'Outro Documento',
};

// LF-100369 B4 — os diálogos deste ficheiro são o Modal partilhado, que sai
// com animação. Enquanto sai, o estado que o abriu já voltou a null; isto
// devolve o último valor com que esteve aberto, para o conteúdo não ficar
// vazio (nem rebentar) durante esses 200 ms.
function useLastOpen(value) {
    const ref = useRef(value);
    if (value) ref.current = value;
    return value || ref.current;
}

// The delete confirmation shared by both cards — deleting a document is a hard
// delete (file removed from storage, row removed from the table), so the warning
// must read the same wherever the button sits.
//
// Block spans, not paragraphs: the dialog renders this inside a <p>.
//
// clientVisible tells the two cases apart: a file filed under a checklist
// category is published to the client's upload page, so deleting it also takes
// it from there. A free attachment (no category) never reaches the client — the
// controller filters on funding_required_document_id — and saying otherwise
// would be false.
/**
 * Copy for the delete confirmation.
 *
 * `clientVisible` — whether the file really is on the client's submission page.
 * Only a Cartão de Cidadão is merged there (DocumentUploadController filters
 * identity_document_type to cc/null), so a passport or título de residência is
 * internal and must not be described as disappearing from a page it never
 * reached.
 *
 * `canReject` — whether "Rejeitar Seleção" is on screen at all. Before the
 * client submits there is no validation chrome, so pointing at it would send
 * the user looking for a button that is not there.
 */
function deleteDocumentDescription(name, { clientVisible = true, canReject = true, docsApproved = false, docValidated = false } = {}) {
    return (
        <>
            <span className="block">
                Vais eliminar <strong>{name}</strong> definitivamente.
            </span>
            {/* LF-100101: eliminar um documento JÁ VALIDADO devolve o espaço a
                "Não submetido" e o cliente é avisado por email para o reenviar.
                Rejeitar é o caminho preferível — só se elimina em casos extremos. */}
            {docValidated && (
                <span className="block mt-3 rounded-lg bg-amber-50 border border-amber-300 p-3 text-sm text-amber-900">
                    {docsApproved ? (
                        /* Documentação já aprovada: a página do cliente recusa
                           reenvios, por isso o servidor NÃO manda o email
                           «Reenviar documento» — dizê-lo aqui seria mentir. O
                           caminho para pedir um ficheiro novo é «Invalidar»
                           (LF-1097): reabre a documentação, avisa o cliente com
                           o motivo e cancela os envios aos bancos pendentes. */
                        <>
                            Este documento <strong>já foi validado</strong> e a documentação está
                            aprovada. O cliente <strong>não é notificado</strong> — a página dele
                            está fechada a novos envios. Se precisas de um ficheiro novo, usa antes
                            <strong> Invalidar</strong>: reabre a documentação e avisa o cliente com o motivo.
                        </>
                    ) : (
                        <>
                            Este documento <strong>já foi validado</strong>. Ao eliminá-lo, o cliente é
                            notificado por email a pedir que o <strong>reenvie</strong>. Se só precisas de
                            uma correção, usa antes <strong>Rejeitar</strong>.
                        </>
                    )}
                </span>
            )}
            <span className="block mt-3 rounded-lg bg-red-50 border border-red-200 p-3 text-sm text-red-800">
                {/* After approval the client's page is locked to the "validated"
                    banner — the file is not there and the category cannot revert,
                    so promising either would be false. */}
                {docsApproved ? (
                    <>
                        A documentação já foi aprovada e a página do cliente está fechada — esta
                        eliminação não lhe é mostrada. O ficheiro é apagado do armazenamento e
                        deixa de existir no processo. Ninguém o consegue recuperar — terá de ser
                        carregado outra vez.
                    </>
                ) : clientVisible ? (
                    <>
                        O ficheiro desaparece também da página onde o cliente submete a documentação,
                        e a categoria volta a <strong>"Não submetido"</strong>. Nem tu nem ele
                        conseguem recuperar este ficheiro — terá de ser carregado outra vez.
                    </>
                ) : (
                    <>
                        O ficheiro é apagado do armazenamento e deixa de existir no processo.
                        Ninguém o consegue recuperar — terá de ser carregado outra vez.
                    </>
                )}
            </span>
            {clientVisible && canReject && (
                <span className="block mt-3 text-sm">
                    Para pedir uma correção, o caminho normal é <strong>Rejeitar Seleção</strong>:
                    o documento fica marcado como rejeitado e o cliente recebe a tua justificação
                    por email, sem perder nada. Eliminar deve ficar para casos excecionais — um
                    ficheiro enviado por engano ou com dados de outra pessoa.
                </span>
            )}
        </>
    );
}

// A titular's identification before the client submits: Cartão de Cidadão has two
// sides (front and back), every other type is a single document. Each slot shows
// the file or, when missing, the control to upload it.
export function IdentitySlots({ files = [], proposalId, holderId, identityType, canUpload, canDelete, onDelete, canExtractCitizenCard = false, citizenCardOcrReason = null, offerCitizenCardExtraction = true }) {
    const [uploading, setUploading] = useState(null);
    const [extractData, setExtractData] = useState(true);
    const ocr = useCitizenCardOcr(proposalId, holderId, `${identityType}:${canExtractCitizenCard}`);
    const inputRefs = useRef({});

    // The type is persisted on the titular, so it survives the files being
    // deleted; fall back to the documents, then to CC for legacy rows.
    const idType = identityType
        || files.find((f) => f.identity_document_type)?.identity_document_type
        || 'cc';
    const isTwoSided = idType === 'cc';

    const slots = isTwoSided
        ? [{ side: 'front', label: 'Frente do CC' }, { side: 'back', label: 'Verso do CC' }]
        : [{ side: 'single', label: IDENTITY_TYPE_LABELS[idType] || 'Documento de Identificação' }];

    const fileFor = (side) => files.find((f) => f.document_side === side)
        || (side === 'single' ? files.find((f) => !['front', 'back'].includes(f.document_side)) : null);

    // Files with no side (e.g. identification the client sent through the public
    // link) do not fit the slots — list them after so they stay visible.
    const slotted = new Set(slots.map((s) => fileFor(s.side)).filter(Boolean).map((f) => f.id));
    const extras = files.filter((f) => !slotted.has(f.id));

    const upload = async (file, side) => {
        if (!file || !proposalId || !holderId) return;
        const token = ocr.begin();
        const shouldExtract = isTwoSided && extractData && canExtractCitizenCard;
        setUploading(side);
        try {
            const formData = new FormData();
            formData.append('file', await maybeCompressImage(file).catch(() => file));
            formData.append('titular_type', 'account_holder');
            formData.append('titular_id', holderId);
            formData.append('document_type', idType);
            formData.append('side', side);
            const { data } = await axios.post(route('proposals.cc-documents.upload', { proposalId }), formData, {
                headers: { Accept: 'application/json' },
            });
            handleToast({ message: 'Documento carregado', type: 'success' });
            router.reload({ preserveScroll: true, preserveState: true });
            setUploading(null);
            if (shouldExtract) void ocr.extract(data.document?.id, token);
        } catch {
            handleToast({ message: 'Não foi possível carregar o documento', type: 'error' });
        } finally {
            setUploading(null);
        }
    };

    const row = (key, label, file) => (
        <div key={key} className="flex items-center gap-3 px-3 sm:px-4 py-3 hover:bg-neutral-50">
            <span className="w-32 shrink-0 text-xs font-bold text-primary uppercase">{label}</span>
            <span className="flex-1 min-w-0 truncate text-sm text-neutral-800" title={file?.name}>
                {file ? file.name : <span className="italic text-neutral-600">Por carregar</span>}
            </span>
            <div className="shrink-0 flex items-center gap-2 justify-end">
                {file ? (
                    <>
                        <a
                            href={route('documents.view', file.id)}
                            target="_blank"
                            rel="noreferrer"
                            className="inline-flex items-center gap-1.5 rounded-full border border-neutral-100 bg-white px-3 py-1.5 text-xs font-semibold text-neutral-800 hover:bg-neutral-50 shrink-0"
                        >
                            <FaEye className="text-accent-ink" /> Visualizar
                        </a>
                        {isTwoSided && canExtractCitizenCard && offerCitizenCardExtraction && <CitizenCardExtractionAction proposalId={proposalId} holderId={holderId} documentId={file.id} />}
                        {canDelete && (
                            <Button variant="dark" size="sm" className="gap-1.5 shrink-0"
                                type="button"
                                onClick={() => { ocr.begin(); onDelete(file); }}
                            >
                                <Trash2 size={13} className="text-accent-ink" /> Eliminar
                            </Button>
                        )}
                    </>
                ) : canUpload ? (
                    <>
                        <input
                            ref={(el) => { inputRefs.current[key] = el; }}
                            type="file"
                            accept={isTwoSided ? '.jpg,.jpeg,.png,.pdf' : 'image/*,.pdf'}
                            className="hidden"
                            onChange={(e) => { const f = e.target.files?.[0]; e.target.value = ''; upload(f, key); }}
                        />
                        <Button variant="primary" size="sm" className="gap-1.5 shrink-0"
                            type="button"
                            onClick={() => inputRefs.current[key]?.click()}
                            disabled={uploading !== null}
                        >
                            {uploading === key ? <FaSpinner className="animate-spin" /> : <FaPlus />} Carregar
                        </Button>
                    </>
                ) : null}
            </div>
        </div>
    );

    return (
        <div className="rounded-2xl overflow-hidden border border-neutral-50">
            <div className="flex items-center gap-3 bg-neutral-700 px-3 sm:px-4 py-3 text-white">
                <span className="font-semibold text-sm truncate flex-1">
                    {IDENTITY_TYPE_LABELS[idType] || 'Documento de Identificação'}
                </span>
            </div>
            <div className="divide-y divide-neutral-50 bg-white">
                {isTwoSided && canUpload && canExtractCitizenCard && <CitizenCardExtractionCheckbox checked={extractData} onChange={setExtractData} disabled={!!uploading} />}
                {isTwoSided && !canExtractCitizenCard && <CitizenCardOcrUnavailable reason={citizenCardOcrReason} />}
                {slots.map((s) => row(s.side, s.label, fileFor(s.side)))}
                {extras.map((f) => row(`extra-${f.id}`, 'Enviado pelo cliente', f))}
            </div>
            {canExtractCitizenCard && <CitizenCardSuggestions state={ocr.state} onConfirm={ocr.confirm} />}
        </div>
    );
}

/**
 * Identification that is not a Cartão de Cidadão rides on the CC checklist row,
 * because that row is what renders the identification before the client submits
 * (see IdentitySlots). Once the validation chrome is on, the row becomes the
 * client's CC category — and a passport sitting inside it reads as if it were a
 * Cartão de Cidadão, and inflates the category's count.
 *
 * So from that point it gets a row of its own, right after, under its real name.
 * Nothing moves on the server: the payload is the same, the split is only how it
 * is presented once the two things stop meaning the same.
 */
function splitIdentityOnly(cats) {
    const out = [];
    for (const cat of cats) {
        const onFile = cat.activeFiles.filter((f) => f.identity_only);
        if (!onFile.length) {
            out.push(cat);
            continue;
        }
        const rest = cat.activeFiles.filter((f) => !f.identity_only);
        out.push({ ...cat, files: rest, activeFiles: rest });
        out.push({
            ...cat,
            // One row per identity type — a holder only ever has one.
            title: IDENTITY_TYPE_LABELS[onFile[0].identity_document_type] || 'Documento de Identificação',
            files: onFile,
            activeFiles: onFile,
            category_status: 'arquivo',
            satisfied: false,
            identityOnlyRow: true,
        });
    }
    return out;
}

function StatusBadge({ status }) {
    const s = STATUS[status] || STATUS.pending;
    return (
        <span className={`inline-flex items-center rounded-full px-3 py-1 text-xs font-semibold ${s.badge}`}>
            {s.label}
        </span>
    );
}

/**
 * Provenance instead of a verdict, for files that sit outside the validation
 * cycle: identification kept on file (passport, título de residência) and staff
 * uploads made before the client's submission or after the approval closed the
 * cycle. Shows the uploader's first name and their role (user request 19/08);
 * legacy rows without an author fall back to the team.
 */
function ProvenanceBadge({ name, role, viaWhatsApp = false }) {
    const first = (name || '').trim().split(/\s+/)[0];
    // Filed from the WhatsApp conversation (LF-100371): the file came from the
    // client, so the badge says so first and who filed it second.
    if (viaWhatsApp) {
        return (
            <span
                className="text-xs leading-tight text-neutral-600 inline-block"
                title={`Recebido do cliente por WhatsApp e guardado por ${name || 'alguém da equipa'}${role ? ` (${role})` : ''}`}
            >
                Recebido por WhatsApp
                <br />
                {first ? `guardado por ${first}` : 'guardado pela equipa'}
            </span>
        );
    }
    const full = name
        ? `Carregado por ${name}${role ? ` (${role})` : ''}`
        : 'Carregado pela equipa';
    // Two stacked lines (name, then role) so it fits the fixed "Estado" column
    // instead of overflowing into the file name.
    return (
        <span className="text-xs leading-tight text-neutral-600 inline-block" title={full}>
            {first ? `Carregado por ${first}` : 'Carregado pela equipa'}
            {first && role ? <><br />{role}</> : null}
        </span>
    );
}

// LF-100418 — justificação sugerida no «Invalidar» quando a documentação passou
// o prazo de 3 meses (LF-299). Vai no email de devolução ao cliente; a GC pode
// editá-la antes de confirmar. Neutra em número: o email junta numa linha os
// documentos com a mesma justificação («Recibos, Extratos: …»). Também serve
// para reconhecer a ronda em curso (refreshRound): mudar o texto faz as rondas
// já abertas perderem o preenchimento (falha para o lado seguro: vazio).
export const REFRESH_INVALIDATE_NOTE = 'A documentação foi submetida há mais de 3 meses — é necessário enviar uma versão atualizada.';

export default function ClientSubmittedDocsCard({
    groups: groupsProp = null,
    categories = [],
    proposalId,
    canManage = false,
    canDelete = false,
    // Whether the documentation is approved — picks the delete-dialog copy
    // (after approval the client's page is locked, so the warning must not
    // promise effects there). Deleting stays available on every file in every
    // phase (user decision 19/08): the dialog informs, the user decides.
    docsApproved = false,
    lastSubmission = null,
    submissionHistory = [],
    onSendToBanks = null,
    // "Enviar para os bancos" stays available from "Documentos Aprovados" until
    // the process closes (Detail decides, from canSendDocumentsToBanks). It used
    // to vanish after the first send, which made the send a one-shot:
    // documentation arrives piecemeal, and the GC has to be able to forward what
    // landed today to one bank and what lands tomorrow to another (L&F, 19/08 —
    // LF-353). It then stopped at "Simulação banco", one stage short of the
    // normal flow — sending the report to the client moves the process on — so a
    // document that arrived by WhatsApp had no way out (L&F, 04/09 — LF-1151).
    canSendToBanks = false,
    // A saved draft keeps the button here (the box only takes over on a real
    // send or schedule) — say so, otherwise nothing on the page tells the GC
    // the note and the banks they wrote are waiting behind it.
    hasBankSendDraft = false,
    // The card opens before the client submits, to show the identification the
    // agent uploaded at creation. In that phase the title is different (nothing was
    // "submitted by the client") and the validation/submission chrome does not apply.
    title = 'Documentos Submetidos pelo Cliente',
    showSubmissionChrome = true,
    // Restore identification deleted by mistake: only before the client submits.
    canManageIdentity = false,
    // The page's permission check; the effective state per titular also needs
    // citizenCardOcr (backend: feature flag + RGPD consent, #691 F3).
    canExtractCitizenCard = false,
    citizenCardOcr = null,
    // Read-only outcome of the whole-documentation verdict.
    approvedAt = null,
    rejectionHistory = [],
    // Validation cycle state (Proposal::fundingValidationSummary). Drives the
    // closing step: the client is only emailed once every document has a verdict.
    validation = null,
    // LF-299: submitted documentation older than 3 months has to be re-collected.
    docsRefreshDue = false,
    docsRefreshDueAt = null,
    // Documentation returned and awaiting a new submission. The documents and
    // their verdicts stay on screen — they are what the client has to act on —
    // but nothing can be validated until he submits again.
    returnedAt = null,
    returnedNote = null,
    canResendReturn = false,
    canRemind = true,
    reminderOpen: reminderOpenProp,
    onReminderOpenChange,
    onResendReturn = null,
    resendingReturn = false,
    // Documentos que o cliente ainda não entregou, nas mesmas palavras que o
    // email usa, mais o estado dos lembretes (manual e automáticos).
    missingDocuments = [],
    clientName = null,
    clientEmail = null,
    reminderSentToday = false,
    lastReminderAt = null,
    onSendReminder = null,
    // Taking a copy of the documents is not validating them: it stays available
    // after the cycle closes, which is exactly when the team needs the file set
    // to send onwards. Same permission that already governs seeing them.
    canDownload = false,
    downloadHistory = [],
    // LF-1097 — invalidar um documento JÁ VALIDADO depois de a documentação
    // ter sido aprovada (Detail liga isto quando docsApproved e a etapa não é
    // terminal). Reabre o ciclo: o processo regressa a "Documentos
    // requisitados" e o cliente é notificado com a justificação.
    canInvalidate = false,
    // How many bank sends are still scheduled on this process. Invalidating
    // cancels them (they would carry the invalidated document), so the dialog
    // has to say it before the GC confirms.
    pendingBankSends = 0,
    // The stage the approval will leave the process in — "Documentos
    // Aprovados", or the stage a post-approval invalidation stored.
    stageAfterApproval = null,
    // LF-100442 — the team filed every required document: the credit manager
    // can close the documentation phase without the client's "Submeter".
    // null = not on offer; { blocker: null } = ready; { blocker: '…' } = why not yet.
    staffAdvance = null,
}) {
    const holderNouns = useHolderNouns();
    const documentsPaused = useDocumentsPaused();
    const isReturned = !!returnedAt && !showSubmissionChrome;
    // Everything that shows a document's verdict — statuses, dots, column header.
    // Present both while validating and while the documentation sits with the
    // client, since the verdicts are precisely what he was asked to fix.
    const showDocsChrome = showSubmissionChrome || isReturned;
    // Selection drives the validation actions AND the download, and the download
    // outlives the validation cycle — so the checkboxes cannot die with
    // canManage, which goes false the moment the documentation is approved.
    // Each action gates itself below.
    const selectable = showDocsChrome && (canManage || canDownload);
    // Validation is over once the documentation sits with the client: he has
    // been told what to correct, and nothing on this side may change until he
    // submits again. Before, the read-only rule came for free from `selectable`;
    // now that selection also serves the download, it has to be said out loud.
    const canValidate = canManage && !isReturned;

    // Aceita `groups` [{label, categories}] (dividido por titular) ou, em
    // retrocompatibilidade, `categories` (lista única → um grupo sem rótulo).
    const groups = useMemo(() => {
        const src = (groupsProp && groupsProp.length) ? groupsProp : [{ label: null, categories }];
        return src.map((g) => {
            const cats = (g.categories || []).map((c) => ({ ...c, activeFiles: (c.files || []).filter((f) => !f.purged) }));
            return {
                label: g.label,
                holderId: g.holderId ?? null,
                identityType: g.identityType ?? null,
                // Before submission the panel exists only to show the identification
                // uploaded at creation. The other categories hold nothing from the
                // client yet — listing them as "Não submetido" would be noise in a
                // phase where he has not even been asked to submit.
                categories: showDocsChrome
                    ? splitIdentityOnly(cats)
                    : cats.filter((c) => c.activeFiles.length > 0
                        || (c.is_cc_slot && canManageIdentity && g.holderId)),
            };
        }).filter((g) => showDocsChrome || g.categories.length > 0);
    }, [groupsProp, categories, showDocsChrome, canManageIdentity]);

    const allCats = useMemo(() => groups.flatMap((g) => g.categories), [groups]);
    // The identification row is a presentation split, not a checklist category —
    // counting it would make the client owe one document more than he does.
    const checklistCats = useMemo(() => allCats.filter((c) => !c.identityOnlyRow), [allCats]);
    // Um documento OPCIONAL por entregar não é uma categoria pendente: nunca
    // bloqueia a aprovação, por isso não pode inflacionar o denominador "X/Y"
    // (senão lia-se 6/7 com tudo o que é obrigatório já validado). Assim que é
    // entregue passa a ter um estado real e volta a contar como as outras.
    const countableCats = useMemo(
        () => checklistCats.filter((c) => !(c.is_required === false && c.category_status === 'nao_submetido')),
        [checklistCats],
    );
    const totalCats = countableCats.length;
    const validatedCats = countableCats.filter((c) => c.category_status === 'approved').length;
    const allFiles = useMemo(() => allCats.flatMap((c) => c.activeFiles), [allCats]);
    const totalFiles = allFiles.length;

    // LF-100102: permanent "por validar / rejeitados / tudo validado" counter.
    const counterState = useMemo(() => validationCounterState(validation), [validation]);

    const [selected, setSelected] = useState(() => new Set());
    // Secções (titular e categoria) recolhidas pela GC. Persistido por
    // utilizador e por processo — LF-1086.
    const [collapsed, setCollapsed] = useCollapsedSectionsMemory('docs:sections');
    const [busy, setBusy] = useState(false);
    // Which history tab the dialog is showing ('submissions' | 'returns'), or
    // null when closed. Both histories grow without bound, so they live in a
    // scrollable dialog instead of pushing the document list down the page.
    const [historyTab, setHistoryTab] = useState(null);
    const [expandedReturn, setExpandedReturn] = useState(0);
    const [reminding, setReminding] = useState(false);
    // Confirmação antes de enviar o lembrete: é um email para o cliente e a
    // equipa tem de ver a quem vai e o que lhe vai ser pedido.
    // LF-1461: a faixa do cartão do titular abre este mesmo diálogo (estado
    // controlado de fora quando vem por props).
    const [reminderOpenLocal, setReminderOpenLocal] = useState(false);
    const reminderOpen = reminderOpenProp ?? reminderOpenLocal;
    const setReminderOpen = (v) => { setReminderOpenLocal(v); onReminderOpenChange?.(v); };
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [deleting, setDeleting] = useState(false);
    // LF-1097 — invalidação de um documento validado (pós-aprovação): o
    // ficheiro alvo, a justificação obrigatória e o estado do pedido.
    const [invalidateTarget, setInvalidateTarget] = useState(null);
    // LF-100418 — o destino do botão «Ver documentos a invalidar» do aviso LF-299.
    const docsListRef = useRef(null);
    // A ronda de renovação continua depois do 1.º Invalidar: esse reabre a
    // documentação, o prazo perde a âncora e o aviso some (docsRefreshDue
    // passa a false). Enquanto a devolução em curso levar o motivo do prazo,
    // os documentos seguintes abrem com a mesma justificação.
    const refreshRound = docsRefreshDue
        || (isReturned && (returnedNote || '').includes(REFRESH_INVALIDATE_NOTE));
    const [invalidateNote, setInvalidateNote] = useState('');
    const [invalidating, setInvalidating] = useState(false);
    // Rejection notes, collected in the app's own dialog (native prompt() blocks
    // the page and looks nothing like the rest of the UI). One note per document
    // — the common field above them is only a shortcut to fill them all.
    const [rejectOpen, setRejectOpen] = useState(false);
    const [rejectCommonNote, setRejectCommonNote] = useState('');
    const [rejectNotes, setRejectNotes] = useState({});
    // Closing the cycle: offered as soon as no document is left to validate.
    const [finalizeOpen, setFinalizeOpen] = useState(false);
    const [downloadOpen, setDownloadOpen] = useState(false);
    const [finalizing, setFinalizing] = useState(false);
    const [advanceOpen, setAdvanceOpen] = useState(false);
    const [advancing, setAdvancing] = useState(false);
    // Diálogos (LF-100369 B4): ids dos títulos e o que mostram enquanto fecham.
    const dialogIds = useId();
    const shownHistoryTab = useLastOpen(historyTab);
    const shownValidation = useLastOpen(finalizeOpen && validation?.ready ? validation : null);
    const shownInvalidate = useLastOpen(invalidateTarget);

    const toggleFile = (id) => setSelected((prev) => {
        const next = new Set(prev);
        next.has(id) ? next.delete(id) : next.add(id);
        return next;
    });

    const toggleCategory = (cat) => {
        const ids = cat.activeFiles.map((f) => f.id);
        const allSel = ids.length > 0 && ids.every((id) => selected.has(id));
        setSelected((prev) => {
            const next = new Set(prev);
            ids.forEach((id) => (allSel ? next.delete(id) : next.add(id)));
            return next;
        });
    };

    // Bulk selection works on what still needs a verdict. Selecting documents
    // that already carry one made it a single click to undo finished work —
    // "Selecionar todos" + "Rejeitar Seleção" + "Aplicar a todos" would send
    // back the ones already approved, and the "N Selecionados" counter does not
    // distinguish. Changing an existing verdict stays possible, one document at
    // a time, which is the deliberate act it should be. With nothing pending
    // there is no other reading, so it falls back to every document.
    // identity_only: a passport or título de residência kept on file. It is shown
    // so it is not lost, but it does not satisfy the Cartão de Cidadão and is not
    // part of the cycle — so a bulk verdict must never reach for it. It stays
    // selectable, because the download does take it.
    // outside_cycle: a staff file added outside the validation window (before the
    // client submitted, or after the approval closed the cycle). Same treatment:
    // provenance badge instead of a verdict, out of bulk verdicts, downloadable.
    const pendingIds = useMemo(
        () => allFiles
            .filter((f) => !f.identity_only && !f.outside_cycle && (f.review_status || 'pending') === 'pending')
            .map((f) => f.id),
        [allFiles]
    );
    const pendingSet = useMemo(() => new Set(pendingIds), [pendingIds]);
    const hasJudged = totalFiles > pendingIds.length;

    // "Selecionar todos" means all of them: the download needs the approved ones
    // too, and a checkbox that quietly skips rows is worse than an action that
    // says what it will touch. The protection above moved into the validation
    // handlers, which narrow the selection to the pending documents and say so
    // on their own labels.
    const bulkIds = allFiles.map((f) => f.id);

    const allSelected = bulkIds.length > 0 && bulkIds.every((id) => selected.has(id));
    const toggleAll = () => setSelected(allSelected ? new Set() : new Set(bulkIds));

    // What a validation action would actually act on. Derived from the Set
    // rather than from selectedIds, which is declared further down.
    const selectedPendingIds = useMemo(
        () => pendingIds.filter((id) => selected.has(id)),
        [pendingIds, selected]
    );
    // True when the selection carries documents a bulk verdict will skip, so the
    // buttons can name the real number instead of the selection count.
    const selectionHasJudged = selectedPendingIds.length !== selected.size;

    const toggleGroupSel = (ids, allSel) => setSelected((prev) => {
        const next = new Set(prev);
        ids.forEach((id) => (allSel ? next.delete(id) : next.add(id)));
        return next;
    });

    const toggleCollapse = (title) => setCollapsed((prev) => {
        const next = new Set(prev);
        next.has(title) ? next.delete(title) : next.add(title);
        return next;
    });

    const selectedIds = [...selected];
    const clearSelection = () => setSelected(new Set());

    // LF-1088: the bulk bar only exists once the GC has actually picked
    // something. Standing there permanently with "0/12 Selecionados" and four
    // disabled buttons, it read as broken chrome — and it is the first thing
    // above the table, so it pushed the documents themselves down the page.
    // Ticking the first checkbox brings it in; clearing the last takes it away.
    const showBulkBar = selectable && selectedIds.length > 0;

    // The client is only told about the documentation once nothing is left to
    // validate, so every per-document action asks the fresh page state whether
    // the cycle just closed and, if so, offers to notify. Returns true when the
    // dialog took over, so the caller skips its toast — a toast sliding in under
    // an open dialog reads as two competing messages.
    //
    // "Nothing left" is the whole point of the pending check. One rejection is
    // enough to ENABLE the devolution (LF-352) but not to propose it: confirming
    // nulls docs_submitted_at, re-stamps docs_request_sent_at — restarting the
    // client's 30 days — rolls the stage back and emails him. Offering that
    // after the first of twelve verdicts invites the documentation to go back
    // with eleven files never opened. While anything is still pending the
    // header button is the only way in, and it is a deliberate click.
    const offerFinalize = (page) => {
        const fresh = page?.props?.docsValidation;
        if (!fresh?.ready || fresh.pending > 0) return false;
        setFinalizeOpen(true);
        return true;
    };

    // Bulk verdicts never touch a document that already has one: re-deciding is
    // deliberate, one document at a time. The selection may hold judged files
    // because it also feeds the download.
    const bulkApprove = () => {
        if (!selectedPendingIds.length) return;
        setBusy(true);
        router.post(route('process.docs.approve-selected', { proposalId }), { document_ids: selectedPendingIds }, {
            preserveScroll: true,
            onSuccess: (page) => {
                clearSelection();
                if (!offerFinalize(page)) handleToast({ message: 'Documentos aprovados', type: 'success' });
            },
            onError: () => handleToast({ message: 'Erro ao aprovar', type: 'error' }),
            onFinish: () => setBusy(false),
        });
    };

    // What the rejection dialog lists: every selected file still awaiting a
    // verdict, named the way the client will see it in the email, with the
    // titular it belongs to. Files that already have a verdict are filtered out
    // here, so the dialog, the notes map and the request all agree.
    const selectedForReject = useMemo(() => {
        const rows = [];
        for (const g of groups) {
            for (const c of g.categories) {
                for (const f of c.activeFiles) {
                    if (!selected.has(f.id) || !pendingSet.has(f.id)) continue;
                    // The label already names the category when it is specific
                    // ("Cartão de Cidadão (frente)"); otherwise fall back to the
                    // category and let the file name disambiguate underneath.
                    const label = f.label || f.name || '';
                    const title = label.startsWith(c.title) ? label : c.title;
                    rows.push({
                        id: f.id,
                        group: g.label,
                        title,
                        detail: f.name && f.name !== title ? f.name : null,
                    });
                }
            }
        }
        return rows;
    }, [groups, selected, pendingSet]);

    const rejectNotesReady = selectedForReject.length > 0
        && selectedForReject.every((r) => (rejectNotes[r.id] || '').trim().length >= 5);

    const bulkReject = () => {
        if (!selectedPendingIds.length) return;
        setRejectCommonNote('');
        setRejectNotes({});
        setRejectOpen(true);
    };

    const applyCommonNote = () => {
        const note = rejectCommonNote.trim();
        if (!note) return;
        setRejectNotes(Object.fromEntries(selectedForReject.map((r) => [r.id, note])));
    };

    const confirmBulkReject = () => {
        if (!rejectNotesReady) return;
        const notes = Object.fromEntries(selectedForReject.map((r) => [r.id, rejectNotes[r.id].trim()]));
        setBusy(true);
        router.post(route('process.docs.reject-selected', { proposalId }), { document_ids: selectedForReject.map((r) => r.id), notes }, {
            preserveScroll: true,
            onSuccess: (page) => {
                clearSelection();
                setRejectOpen(false);
                setRejectCommonNote('');
                setRejectNotes({});
                if (!offerFinalize(page)) handleToast({ message: 'Documentos rejeitados', type: 'success' });
            },
            onError: (errors) => handleToast({ message: errors?.notes || Object.values(errors || {})[0] || 'Erro ao rejeitar', type: 'error' }),
            onFinish: () => setBusy(false),
        });
    };

    // Preview of the closing email: documents sharing a justification are listed
    // together, exactly as buildRejectionNote assembles it server-side.
    const rejectedPreview = useMemo(() => {
        // Grouped by justification AND by holder, like buildRejectionNote: with
        // two holders the same category appears twice, and merging them would
        // hide whose document is being sent back.
        const groups = new Map();
        for (const item of (validation?.rejected_items || [])) {
            const note = (item.note || '').trim();
            const holder = (item.holder || '').trim();
            const key = `${note}\u0000${holder}`;
            if (!groups.has(key)) {
                groups.set(key, { note, holder, order: item.holder_order ?? Number.MAX_SAFE_INTEGER, labels: [] });
            }
            const group = groups.get(key);
            if (!group.labels.includes(item.label)) group.labels.push(item.label);
        }
        return [...groups.values()].sort((a, b) => a.order - b.order);
    }, [validation]);

    // Closes the cycle. The verdict itself is decided on the server from the
    // stored per-document state — this only confirms it.
    const finalizeValidation = () => {
        setFinalizing(true);
        router.post(route('process.docs.finalize', { proposalId }), {}, {
            preserveScroll: true,
            // Stage, badges and the approval timestamp all change — refetch.
            preserveState: false,
            // Read the outcome off the server flash instead of composing it
            // here. Whether the client's email actually went out is only known
            // server-side, and a message written locally could only ever guess
            // — it used to guess "Cliente foi notificado." every time, including
            // when nothing was sent.
            onSuccess: (page) => {
                const flash = page?.props?.flash || {};
                if (flash.warning) {
                    handleToast({ message: flash.warning, type: 'warning' });
                } else if (flash.success) {
                    handleToast({ message: flash.success, type: 'success' });
                }
            },
            onError: (errors) => handleToast({ message: errors?.docs_validate || 'Não foi possível concluir a validação', type: 'error' }),
            onFinish: () => setFinalizing(false),
        });
    };

    // LF-100442 — same outcome handling as finalizeValidation: whether the
    // client's email went out is only known server-side, so read the flash.
    const advanceWithoutClient = () => {
        setAdvancing(true);
        router.post(route('process.docs.advance-staff', { proposalId }), {}, {
            preserveScroll: true,
            preserveState: false,
            onSuccess: (page) => {
                const flash = page?.props?.flash || {};
                if (flash.warning) {
                    handleToast({ message: flash.warning, type: 'warning' });
                } else if (flash.success) {
                    handleToast({ message: flash.success, type: 'success' });
                }
            },
            onError: (errors) => handleToast({ message: errors?.docs_validate || 'Não foi possível avançar o processo', type: 'error' }),
            onFinish: () => {
                setAdvancing(false);
                setAdvanceOpen(false);
            },
        });
    };

    // What the download dialog lists, in the shape the archive will have: one
    // block per titular, so the summary promises exactly what comes out. Built
    // from the same walk as selectedForReject, minus the pending filter — every
    // selected file is downloadable, whatever its verdict.
    const selectedForDownload = useMemo(() => {
        const blocks = [];
        for (const g of groups) {
            const rows = [];
            for (const c of g.categories) {
                for (const f of c.activeFiles) {
                    if (!selected.has(f.id)) continue;
                    const label = f.label || f.name || '';
                    rows.push(label.startsWith(c.title) ? label : c.title);
                }
            }
            // g.label is null on a single-holder process, where the titular bar
            // is not drawn — but the group still HAS a holderId, and the archive
            // will file it under "1º Titular - Nome". Only the shared group has
            // no holder, and that is the one that is really "Documentos Comuns";
            // labelling the single-holder group that way promised an arrangement
            // the server does not produce.
            if (rows.length) blocks.push({ label: g.holderId ? g.label : 'Documentos Comuns', rows });
        }
        return blocks;
    }, [groups, selected]);

    const bulkDownload = () => {
        if (!selectedIds.length) return;
        setDownloadOpen(true);
    };

    // A single file comes down as itself; the server decides, from the same id
    // list, whether to build an archive.
    const confirmBulkDownload = () => {
        if (!selectedIds.length) return;
        window.location.href = route('process.docs.download-selected', { proposalId }) + '?ids=' + selectedIds.join(',');
        setDownloadOpen(false);
    };

    // The bank send is reachable with nothing ticked (it lives in the header,
    // not in the selection bar), so an empty selection means the whole set —
    // which is what "enviar a documentação para os bancos" means at this stage,
    // where every file on the process is approved. SendToBanksModal refuses an
    // empty document list, so passing the selection straight through would open
    // a dialog that cannot send. Ticking boxes narrows the send to those files.
    const bulkSendToBanks = () => {
        const ids = selectedIds.length ? selectedIds : bulkIds;
        if (!ids.length) return;
        if (onSendToBanks) { onSendToBanks(ids); return; }
        handleToast({ message: 'Selecione os bancos na secção respetiva', type: 'info' });
    };

    // LF-1097 — confirma a invalidação de um documento validado. O servidor
    // marca o documento como rejeitado, limpa a aprovação, devolve o processo a
    // "Documentos requisitados" e envia o email agregado de devolução — por
    // isso a página é refetchada por inteiro (preserveState: false).
    const confirmInvalidate = () => {
        if (!invalidateTarget || invalidateNote.trim().length < 5) return;
        setInvalidating(true);
        router.post(route('process.docs.invalidate', { proposalId }), {
            document_id: invalidateTarget.id,
            note: invalidateNote.trim(),
        }, {
            preserveScroll: true,
            preserveState: false,
            onSuccess: (page) => {
                // A mensagem é a do servidor: só ele sabe se o email de
                // devolução saiu mesmo (titular sem email, endereço inválido).
                // Prometer aqui «o cliente foi notificado» faria a GC deixar o
                // processo à espera de uma resposta que nunca vem.
                const flash = page?.props?.flash?.success;
                handleToast({
                    message: flash || 'Documento invalidado. O processo regressou a «Documentos requisitados».',
                    type: flash && flash.includes('ATENÇÃO') ? 'error' : 'success',
                });
                setInvalidateTarget(null);
                setInvalidateNote('');
            },
            onError: (errors) => handleToast({
                message: errors?.docs_invalidate || errors?.note || Object.values(errors || {})[0] || 'Não foi possível invalidar o documento',
                type: 'error',
            }),
            onFinish: () => setInvalidating(false),
        });
    };

    // Delete confirmation through the app's own dialog (the same one the rest of
    // the page uses) rather than a browser confirm().
    const confirmDeleteFile = () => {
        if (!deleteTarget) return;
        setDeleting(true);
        router.delete(route('process.delete-document', { documentId: deleteTarget.id }), {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'Documento eliminado', type: 'success' }),
            onError: () => handleToast({ message: 'Não foi possível eliminar o documento', type: 'error' }),
            onFinish: () => { setDeleting(false); setDeleteTarget(null); },
        });
    };


    // The stored note is one bullet per justification (see buildRejectionNote).
    const returnedLines = useMemo(
        () => (returnedNote || '').split('\n').map((l) => l.trim()).filter(Boolean),
        [returnedNote]
    );

    // Past devolutions only: the one still open with the client is already spelled
    // out above, and listing it twice made the panel read as two different events.
    const currentReturn = useMemo(
        () => (rejectionHistory || []).find((r) => r.at_formatted === returnedAt) || null,
        [rejectionHistory, returnedAt]
    );

    const pastReturns = useMemo(
        () => (rejectionHistory || []).filter((r) => !isReturned || r.at_formatted !== returnedAt),
        [rejectionHistory, isReturned, returnedAt]
    );

    const openHistory = (tab) => { setHistoryTab(tab); setExpandedReturn(0); };

    // Open on the first tab that has content, so the dialog never lands on an
    // empty list when another one has something to show. Submissions first: it
    // is the one people come here for.
    const defaultHistoryTab = submissionHistory.length > 0
        ? 'submissions'
        : (pastReturns.length > 0
            ? 'returns'
            : (downloadHistory.length > 0 ? 'downloads' : 'submissions'));

    const btnGold = 'rounded-full bg-accent px-4 py-2 text-xs font-bold text-accent-foreground hover:bg-accent-hover disabled:opacity-60 transition-colors';

    // LF-1110: atalho estático para o portal Hapi (serviço externo, sem
    // SSO/deep-link), pedido na reunião L&F de 27/08. Vive no cabeçalho da
    // secção de documentos e abre em novo separador. Visível em qualquer fase
    // do processo — antes da submissão o bloco de ações (showDocsChrome) não
    // existe, por isso o botão é definido uma vez e rendido nos dois ramos.
    const hapiPortalLink = (
        <a
            href="https://lfimovida.recolhadedocumentos.pt"
            target="_blank"
            rel="noopener noreferrer"
            title="Abre o portal Hapi num novo separador"
            className="inline-flex items-center gap-1.5 rounded-full border border-neutral-100 bg-white px-4 py-2 text-xs font-bold text-neutral-800 hover:bg-neutral-50 transition-colors shrink-0"
        >
            <ExternalLink size={13} className="text-accent-ink" /> Portal Hapi
        </a>
    );

    // LF-100442 — tudo carregado pela equipa: a gestora pode fechar a fase
    // documental sem esperar pelo cliente. Rendido antes da primeira submissão
    // e também com a documentação devolvida (reject() limpa a submissão), por
    // isso é definido uma vez, como o atalho do Hapi. LF-1516: com documentos
    // em falta fica à vista, desativado, e a nota diz quais.
    const staffAdvanceButton = staffAdvance && (
        <button
            type="button"
            onClick={() => setAdvanceOpen(true)}
            disabled={!!staffAdvance.blocker}
            className="rounded-full bg-green-600 px-4 py-2 text-xs font-bold text-white hover:bg-green-700 disabled:bg-neutral-200 disabled:text-neutral-500 disabled:cursor-not-allowed transition-colors"
        >
            ✓ Avançar para Documentos Aprovados
        </button>
    );
    // LF-1516 — o que falta para avançar, agrupado por titular/sócio-gerente
    // (e os documentos partilhados no fim). Antes da submissão as categorias
    // vazias não aparecem no painel, por isso esta caixa é o único sítio que
    // as nomeia. Com um só titular o cabeçalho seria ruído; com vários fica
    // sempre, mesmo que só um deva documentos. Com muitos documentos
    // (processo acabado de pedir) começa fechada.
    const staffAdvanceMissing = staffAdvance?.missing || [];
    const staffAdvanceMissingCount = staffAdvanceMissing.reduce((n, g) => n + g.documents.length, 0);
    const staffAdvanceGroupTitles = !!staffAdvance?.multi_holder || staffAdvanceMissing.some((g) => !g.holder);
    const staffAdvanceMissingBox = staffAdvanceMissingCount > 0 && (
        <details
            open={staffAdvanceMissingCount <= 6}
            className="group mt-3 w-full rounded-lg border border-amber-200 bg-amber-50 p-3 text-left text-xs sm:w-[30rem] sm:ml-auto"
        >
            <summary className="flex cursor-pointer list-none items-center gap-2 font-bold text-amber-800 [&::-webkit-details-marker]:hidden">
                <FaExclamationTriangle className="shrink-0 text-amber-500" aria-hidden="true" />
                <span className="flex-1">{staffAdvance.blocker}</span>
                <FaChevronDown className="shrink-0 text-amber-600 transition-transform group-open:rotate-180" aria-hidden="true" />
            </summary>
            <div className="mt-3 space-y-3">
                {staffAdvanceMissing.map((group, i) => (
                    <div key={i}>
                        {staffAdvanceGroupTitles && (
                            <p className="mb-1.5 font-semibold text-neutral-800">
                                {group.holder || 'Documentos do processo'}
                                {group.holder && group.name && <span className="font-normal text-neutral-600"> · {group.name}</span>}
                            </p>
                        )}
                        <ul className="flex flex-wrap gap-1.5">
                            {group.documents.map((doc, j) => (
                                <li key={j} className="rounded-full border border-amber-200 bg-white px-2.5 py-1 text-neutral-800">{doc}</li>
                            ))}
                        </ul>
                    </div>
                ))}
            </div>
            <p className="mt-3 border-t border-amber-200 pt-2 text-neutral-600">
                {staffAdvanceMissingCount === 1 ? 'Carrega-o' : 'Carrega-os'} em «Outros Documentos» com a categoria certa: sem categoria, o ficheiro não conta.
            </p>
        </details>
    );
    const staffAdvanceNote = staffAdvance && (staffAdvanceMissingBox || (
        <p className={`mt-2 text-xs text-right ${staffAdvance.blocker ? 'text-amber-700' : 'text-neutral-600'}`}>
            {staffAdvance.blocker || 'Todos os documentos obrigatórios estão carregados — não é preciso esperar pela submissão do cliente.'}
        </p>
    ));

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            {/* Cabeçalho */}
            <div className="flex flex-wrap items-start justify-between gap-3 mb-4">
                <div>
                    <h2 className="text-xl font-bold text-neutral-900">{title}</h2>
                    {showSubmissionChrome && (
                        <p className="text-accent-ink font-bold text-sm mt-1">{validatedCats}/{totalCats} Categorias Validadas</p>
                    )}
                    {/* LF-100102: contador permanente de documentos por validar. O
                        número já é calculado no servidor (validation.pending) e até
                        agora só aparecia num toast de erro. Três estados: por validar
                        (azul), rejeitados a aguardar nova submissão (âmbar) e tudo
                        validado (verde) — nunca dizer "tudo validado" com documentos
                        rejeitados por reenviar. */}
                    {showSubmissionChrome && counterState && (
                        counterState.tone === 'pending' ? (
                            <p className="text-blue-600 font-semibold text-sm mt-0.5">
                                Ainda falta validar {counterState.count} {counterState.count === 1 ? 'documento' : 'documentos'}.
                            </p>
                        ) : counterState.tone === 'rejected' ? (
                            <p className="text-amber-700 font-semibold text-sm mt-0.5">
                                {counterState.count} {counterState.count === 1 ? 'documento rejeitado' : 'documentos rejeitados'} — aguarda nova submissão.
                            </p>
                        ) : (
                            <p className="text-green-700 font-semibold text-sm mt-0.5">
                                Todos os documentos submetidos estão validados.
                            </p>
                        )
                    )}
                    {isReturned && (
                        <p className="text-amber-700 font-bold text-sm mt-1">Devolvida ao cliente — aguarda nova submissão</p>
                    )}
                    {/* Before the client submits, this panel holds what the team
                        already filed — the identification collected at creation and
                        any document uploaded through "Outros Documentos" or filed from
                        the WhatsApp conversation (LF-100371). Saying so avoids it being
                        read as a checklist the client failed to fill. */}
                    {!showDocsChrome && (
                        <p className="text-sm text-neutral-600 mt-1 max-w-xl">
                            Identificação recolhida no registo do processo e documentos carregados
                            pela equipa — em «Outros Documentos» ou guardados a partir da conversa
                            WhatsApp. {documentsPaused
                                ? 'Neste tipo de financiamento ainda não há pedido de documentos ao cliente.'
                                : 'A checklist de validação aparece quando o cliente submeter a documentação.'}
                        </p>
                    )}
                </div>
                {showDocsChrome ? (
                    <div className="text-right">
                        {isReturned ? (
                            <>
                                <p className="text-sm text-neutral-600">Devolvida em <span className="font-bold text-neutral-900">{returnedAt}</span></p>
                                {lastSubmission && (
                                    <p className="text-xs text-neutral-600">Última submissão em {lastSubmission}</p>
                                )}
                            </>
                        ) : (
                            <>
                                {lastSubmission && (
                                    <p className="text-sm text-neutral-600">Última submissão em <span className="font-bold text-neutral-900">{lastSubmission}</span></p>
                                )}
                                {approvedAt && (
                                    <p className="text-sm text-green-700 font-semibold mt-1">✅ Documentação aprovada em {approvedAt}</p>
                                )}
                            </>
                        )}
                        <div className="mt-2 flex flex-wrap gap-2 justify-end">
                            {hapiPortalLink}
                            {/* One way in, three tabs. Submissions, devolutions and
                                downloads all open the same dialog on a different tab,
                                so a button each was three doors to one room — and the
                                third never got one. The counts live on the tabs. */}
                            <button type="button" onClick={() => openHistory(defaultHistoryTab)} className={btnGold}>
                                Histórico do processo
                            </button>
                            {/* The devolution email carries the link and the notes, so
                                it is the message to repeat here — not the original
                                document request, which says nothing about the fixes.
                                Same red as "Devolver ao cliente" so both read as the
                                same subject, but outlined: this one only repeats a
                                message and changes nothing in the process. */}
                            {isReturned && canResendReturn && onResendReturn && (
                                <button
                                    type="button"
                                    onClick={onResendReturn}
                                    disabled={resendingReturn}
                                    className="rounded-full border border-red-600 px-4 py-2 text-xs font-bold text-red-700 hover:bg-red-50 disabled:opacity-60 transition-colors"
                                >
                                    {resendingReturn ? 'A reenviar…' : 'Reenviar email de devolução'}
                                </button>
                            )}
                            {/* Um só lembrete, com o email a listar tudo o que
                                falta. Não aparece no estado devolvido: aí o que
                                o cliente tem de fazer é corrigir, e essa
                                mensagem é a do email de devolução. */}
                            {canManage && canRemind && !isReturned && missingDocuments.length > 0 && onSendReminder && (
                                <Button variant="primary" size="sm" className="gap-1.5"
                                    type="button"
                                    onClick={() => setReminderOpen(true)}
                                    disabled={reminding || reminderSentToday}
                                    title={reminderSentToday
                                        ? 'Já foi enviado um lembrete a este cliente hoje'
                                        : `Envia ao cliente a lista dos ${missingDocuments.length} documentos em falta`}
                                >
                                    {reminding ? <FaSpinner className="animate-spin" /> : <FaEnvelope />}
                                    {reminderSentToday
                                        ? 'Lembrado hoje'
                                        : `Lembrar cliente (${missingDocuments.length} em falta)`}
                                </Button>
                            )}
                            {/* The step that notifies the client. Approving still
                                requires every document validated and no slot
                                missing; devolving needs only one rejection
                                (LF-352) and stays available for the rest of the
                                review, which is why it is a button and not
                                something the panel opens by itself. */}
                            {canManage && validation?.ready && (
                                <button
                                    type="button"
                                    onClick={() => setFinalizeOpen(true)}
                                    className={`rounded-full px-4 py-2 text-xs font-bold text-white transition-colors ${
                                        validation.ready === 'approve'
                                            ? 'bg-green-600 hover:bg-green-700'
                                            : 'bg-red-600 hover:bg-red-700'
                                    }`}
                                >
                                    {validation.ready === 'approve' ? '✓ Concluir e aprovar' : 'Devolver ao cliente'}
                                </button>
                            )}
                            {/* O envio aos bancos vive aqui, e não na barra de
                                seleção: desde a LF-1088 essa barra só existe
                                depois de a GC marcar uma checkbox, e era a
                                única porta para este passo — uma GC que volta
                                ao processo com um rascunho guardado não via
                                sinal nenhum dele. Sem seleção envia o conjunto
                                todo; marcar documentos restringe o envio a
                                esses. */}
                            {/* LF-100442 — devolvida ao cliente: a equipa pode
                                substituir o que ele tinha de corrigir e avançar.
                                LF-1516: até lá fica desativado, com o motivo. */}
                            {staffAdvance && staffAdvanceButton}
                            {canSendToBanks && (
                                <button
                                    type="button"
                                    onClick={bulkSendToBanks}
                                    title={hasBankSendDraft
                                        ? 'Há um rascunho guardado — a nota e os bancos são recuperados ao abrir.'
                                        : 'Sem documentos marcados envia a documentação toda; marca documentos para enviar só esses.'}
                                    className={btnGold}
                                >
                                    {hasBankSendDraft ? 'Continuar rascunho de envio' : 'Enviar para os bancos'}
                                </button>
                            )}
                        </div>
                        {staffAdvance && staffAdvanceNote}
                        {/* Quando saiu o último lembrete — só interessa enquanto o
                            cliente ainda deve documentos. */}
                        {canManage && !isReturned && missingDocuments.length > 0 && lastReminderAt && (
                            <p className="mt-2 text-right text-xs text-neutral-600">
                                Último lembrete em {lastReminderAt}.
                            </p>
                        )}
                    </div>
                ) : staffAdvance ? (
                    <div className="ml-auto max-w-lg text-right">
                        <div className="flex flex-wrap gap-2 justify-end">
                            {hapiPortalLink}
                            {staffAdvanceButton}
                        </div>
                        {staffAdvanceNote}
                    </div>
                ) : (
                    // Antes da submissão não há bloco de ações — o atalho para o
                    // portal Hapi rende sozinho, encostado à direita do cabeçalho.
                    hapiPortalLink
                )}
            </div>

            {/* What the client was asked to correct. Rendered as the list it is —
                cramming it into a sentence made it unreadable. */}
            {isReturned && returnedLines.length > 0 && (
                <div className="mb-4 rounded-2xl border border-amber-300 bg-amber-50 p-4">
                    <p className="text-xs font-black uppercase text-amber-700 mb-2">O que foi pedido corrigir</p>
                    <ul className="space-y-1.5 max-h-40 overflow-y-auto pr-1">
                        {returnedLines.map((line, i) => (
                            <li key={i} className="text-sm text-amber-900 leading-snug">{line}</li>
                        ))}
                    </ul>
                    <p className="text-xs text-amber-700 mt-3">
                        Enviado ao cliente por email em {returnedAt}
                        {currentReturn?.by_name ? ` por ${currentReturn.by_name}` : ''}.
                        {' '}A validação reabre quando ele voltar a submeter.
                    </p>
                </div>
            )}

            {/* LF-299: a documentação submetida tem de ser atualizada de 3 em 3
                meses. Passado esse prazo, a GC vê este aviso para pedir ao cliente
                documentos atualizados (recibos, extratos e responsabilidades
                recentes) antes de seguir com a análise. */}
            {/* LF-100418 (MEDIUM-1 da revisão do #211) — o aviso só sinalizava.
                Passa a dar o caminho que já existe para pedir um ficheiro novo:
                «Invalidar» em cada documento desatualizado (LF-1097), que reabre
                a documentação e manda ao cliente o email de devolução com o
                motivo, pelas Definições de Email. O botão leva à lista (não
                envia nada, daí o nome), e a justificação do Invalidar vem
                preenchida com o motivo do prazo (editável). Um pedido de renovação em bloco (que documentos,
                que email) fica para decisão da L&F. */}
            {showDocsChrome && docsRefreshDue && (
                <div className="mb-4 rounded-2xl border border-amber-300 bg-amber-50 p-4 flex items-start gap-2">
                    <FaExclamationTriangle className="text-amber-500 mt-0.5 shrink-0" />
                    <div className="flex-1 min-w-0">
                        <p className="text-sm text-amber-900 leading-snug">
                            <strong>Documentação submetida há mais de 3 meses.</strong>{' '}
                            Os documentos do cliente têm de ser atualizados de 3 em 3 meses
                            {docsRefreshDueAt ? <> (por atualizar desde <strong>{docsRefreshDueAt}</strong>)</> : null} —
                            pede-lhe uma nova submissão (recibos, extratos e mapa de responsabilidades
                            recentes) antes de avançar.
                        </p>
                        {canInvalidate && (
                            <>
                                <p className="text-sm text-amber-900 leading-snug mt-2">
                                    Usa <strong>Invalidar</strong> em cada documento desatualizado: o cliente
                                    recebe o email de devolução com o motivo e a página dele volta a aceitar envios.
                                    Cada invalidação reenvia esse email com a lista completa do que já foi pedido.
                                </p>
                                <button
                                    type="button"
                                    onClick={() => {
                                        // Leva o scroll E o foco à lista: quem usa teclado ou
                                        // leitor de ecrã continua a partir dali.
                                        docsListRef.current?.scrollIntoView?.({ behavior: 'smooth', block: 'start' });
                                        docsListRef.current?.focus?.({ preventScroll: true });
                                    }}
                                    className="mt-3 inline-flex items-center gap-1.5 rounded-full border border-amber-500 bg-white px-3 py-1.5 text-xs font-bold text-amber-800 hover:bg-amber-100"
                                >
                                    Ver documentos a invalidar
                                </button>
                            </>
                        )}
                    </div>
                </div>
            )}

            {/* Bulk action bar — only the genuinely multi-select actions live
                here, since LF-1088 hid the whole bar until something is ticked:
                validating (while the cycle is open) and downloading. The bank
                send moved up to the header, where it is reachable with an empty
                selection. Each action still gates itself on its own permission. */}
            {showBulkBar && (
                <div className="rounded-t-2xl bg-neutral-700 px-4 py-3 flex flex-wrap items-center gap-2">
                    <span className="text-white font-semibold text-sm mr-2">{selectedIds.length}/{totalFiles} Selecionados</span>
                    <div className="flex flex-wrap gap-2 sm:ml-auto">
                        {canValidate && (
                            <>
                                {/* Com documentos já validados dentro da seleção, o botão
                                    diz quantos é que a ação vai mesmo apanhar. */}
                                <button
                                    type="button"
                                    onClick={bulkApprove}
                                    disabled={busy || !selectedPendingIds.length}
                                    title={selectionHasJudged ? 'Só os documentos por validar são aprovados' : undefined}
                                    className={btnGold}
                                >
                                    {busy ? <FaSpinner className="animate-spin inline" /> : (
                                        selectionHasJudged && selectedPendingIds.length
                                            ? `Aprovar ${selectedPendingIds.length}`
                                            : 'Aprovar Seleção'
                                    )}
                                </button>
                                <button
                                    type="button"
                                    onClick={bulkReject}
                                    disabled={busy || !selectedPendingIds.length}
                                    title={selectionHasJudged ? 'Só os documentos por validar são devolvidos' : undefined}
                                    className={btnGold}
                                >
                                    {selectionHasJudged && selectedPendingIds.length
                                        ? `Rejeitar ${selectedPendingIds.length}`
                                        : 'Rejeitar Seleção'}
                                </button>
                            </>
                        )}
                        {canDownload && (
                            <button type="button" onClick={bulkDownload} className={btnGold}>
                                Download seleção
                            </button>
                        )}
                    </div>
                </div>
            )}

            {/* Cabeçalho de colunas. Selecionar só faz sentido enquanto há algo
                para validar — devolvida ao cliente, a lista é de leitura. */}
            {showDocsChrome && (
                <div ref={docsListRef} tabIndex={-1} className={`focus:outline-none flex items-center gap-3 px-4 py-3 border-b border-neutral-100 ${showBulkBar ? '' : 'rounded-t-2xl bg-white'}`}>
                    {selectable && (
                        <input
                            type="checkbox"
                            checked={allSelected}
                            onChange={toggleAll}
                            title={canValidate && hasJudged
                                ? 'Seleciona todos os documentos. As ações de validação atuam apenas sobre os que ainda estão por validar.'
                                : 'Seleciona todos os documentos'}
                            className="w-4 h-4 rounded-none accent-accent cursor-pointer"
                        />
                    )}
                    <span className="font-bold text-primary text-sm flex-1 min-w-0">
                        {selectable ? 'Selecionar todos' : 'Documento'}
                    </span>
                    {/* Same fixed widths as the row cells below — the columns
                        only read as a table if the headers sit exactly over them. */}
                    <span className="w-40 shrink-0 text-sm font-bold text-primary text-center">Estado</span>
                    <span className="w-[216px] shrink-0 text-sm font-bold text-primary text-center">Ações</span>
                </div>
            )}

            {/* Grupos (por titular) → categorias → documentos */}
            <div className="space-y-3 pt-2">
                {groups.map((group, gi) => {
                    const groupKey = `group::${group.label ?? '_'}::${gi}`;
                    const groupCollapsed = collapsed.has(groupKey);
                    const groupIds = group.categories.flatMap((c) => c.activeFiles.map((f) => f.id));
                    // Same rule as the header checkbox — see bulkIds: marking a
                    // titular marks everything of his, and the validation actions
                    // are the ones that skip the documents already judged.
                    const groupBulkIds = groupIds;
                    const groupAllSel = groupBulkIds.length > 0 && groupBulkIds.every((id) => selected.has(id));

                    return (
                        <div key={groupKey} className="space-y-2">
                            {/* Barra do titular (dourada) — só quando há rótulo (2 titulares) */}
                            {group.label && (
                                <div className="flex items-center gap-3 bg-accent px-3 sm:px-4 py-2.5 text-accent-foreground rounded-lg">
                                    {selectable && groupIds.length > 0 && (
                                        <input
                                            type="checkbox"
                                            checked={groupAllSel}
                                            onChange={() => toggleGroupSel(groupBulkIds, groupAllSel)}
                                            className="w-4 h-4 rounded-none accent-white cursor-pointer"
                                        />
                                    )}
                                    {/* The chevron belongs inside the button: as a sibling
                                        it looked clickable and did nothing. */}
                                    <button type="button" onClick={() => toggleCollapse(groupKey)} className="flex flex-1 items-center gap-2 text-left min-w-0">
                                        <span className="font-bold text-sm truncate flex-1">{group.label}</span>
                                        <FaChevronDown className={`text-xs shrink-0 transition-transform ${groupCollapsed ? '-rotate-90' : ''}`} />
                                    </button>
                                </div>
                            )}

                            {!groupCollapsed && group.categories.map((cat) => {
                    const s = STATUS[cat.category_status] || STATUS.nao_submetido;
                    const catKey = `${group.label ?? '_'}::${cat.title}`;
                    const isCollapsed = collapsed.has(catKey);
                    // A category whose only files sit outside the validation cycle
                    // (staff uploads before submission / after approval) keeps the
                    // "nao_submetido" status — those files never fill it — but the
                    // files themselves must render, so "not submitted" only means
                    // the empty presentation when there is truly nothing to show.
                    const notSubmitted = cat.category_status === 'nao_submetido' && cat.activeFiles.length === 0;
                    // LF-119: um documento opcional por entregar é um estado
                    // benigno — não pinta de vermelho nem conta como pendente.
                    const isOptional = cat.is_required === false;
                    const isOptionalEmpty = notSubmitted && isOptional;

                    // Before submission the identification gets its own presentation:
                    // one slot per side, with upload on whichever is missing. Outside
                    // that phase it is a category like any other, so validation works.
                    if (!showDocsChrome && cat.is_cc_slot) {
                        return (
                            <IdentitySlots
                                key={catKey}
                                files={cat.activeFiles}
                                proposalId={proposalId}
                                holderId={group.holderId}
                                identityType={group.identityType}
                                canUpload={canManageIdentity}
                                canExtractCitizenCard={citizenCardOcrAccess(citizenCardOcr, group.holderId, canExtractCitizenCard).allowed}
                                citizenCardOcrReason={citizenCardOcrAccess(citizenCardOcr, group.holderId, canExtractCitizenCard).reason}
                                offerCitizenCardExtraction={citizenCardOcrNeedsReview(citizenCardOcr, group.holderId)}
                                canDelete={canDelete}
                                onDelete={(f) => setDeleteTarget({
                                    id: f.id,
                                    name: f.name,
                                    isIdentity: true,
                                    // Only the Cartão de Cidadão reaches the client's page.
                                    clientVisible: (f.identity_document_type || 'cc') === 'cc',
                                    // No validation has started in this state.
                                    canReject: false,
                                })}
                            />
                        );
                    }

                    return (
                        <div key={catKey} className="rounded-2xl overflow-hidden border border-neutral-50">
                            {/* Barra da categoria */}
                            <div className="flex items-center gap-3 bg-neutral-700 px-3 sm:px-4 py-3 text-white">
                                {/* With no submission chrome there is no status to
                                    announce: the identification came from the agent, it
                                    is not "por validar" waiting on anyone. */}
                                {showDocsChrome && (isOptionalEmpty ? (
                                    <span className="w-2.5 h-2.5 rounded-full shrink-0 bg-neutral-200" />
                                ) : notSubmitted ? (
                                    <FaExclamationTriangle className="text-amber-400 text-sm shrink-0" />
                                ) : (
                                    <span className={`w-2.5 h-2.5 rounded-full shrink-0 ${s.dot}`} />
                                ))}
                                <button
                                    type="button"
                                    onClick={() => !notSubmitted && toggleCollapse(catKey)}
                                    className="flex flex-1 items-center gap-2 text-left min-w-0"
                                >
                                    <span className="font-semibold text-sm truncate">
                                        {cat.title}
                                        {isOptional ? <span className="font-normal text-neutral-600"> (opcional)</span> : ''}
                                        {!notSubmitted && cat.activeFiles.length > 0 ? ` (${cat.activeFiles.length})` : ''}
                                    </span>
                                </button>

                                {notSubmitted ? (
                                    /* Sem botão por categoria: o lembrete é um só,
                                       no cabeçalho, e o email lista tudo o que
                                       falta de uma vez. */
                                    <div className="flex items-center gap-2 shrink-0">
                                        <StatusBadge status={isOptionalEmpty ? 'nao_submetido_opcional' : 'nao_submetido'} />
                                    </div>
                                ) : (
                                    <button type="button" onClick={() => toggleCollapse(catKey)} className="shrink-0 p-1">
                                        <FaChevronDown className={`text-xs text-neutral-600 transition-transform ${isCollapsed ? '-rotate-90' : ''}`} />
                                    </button>
                                )}
                            </div>

                            {/* Documentos */}
                            {!isCollapsed && !notSubmitted && (
                                <div className="divide-y divide-neutral-50 bg-white">
                                    {cat.activeFiles.map((f) => (
                                        <div key={f.id} className="flex items-center gap-3 px-3 sm:px-4 py-3 hover:bg-neutral-50">
                                            {selectable && (
                                                <input
                                                    type="checkbox"
                                                    checked={selected.has(f.id)}
                                                    onChange={() => toggleFile(f.id)}
                                                    className="w-4 h-4 rounded-none accent-accent cursor-pointer"
                                                />
                                            )}
                                            <span className="flex-1 min-w-0 truncate text-sm text-neutral-800 pl-1" title={f.name}>{f.name}</span>
                                            {(showDocsChrome || f.outside_cycle) && (
                                                <div className="w-40 shrink-0 flex justify-center text-center">
                                                    {/* Files outside the validation cycle show WHO filed
                                                        them instead of a verdict: identification kept on
                                                        file (does not replace the CC the client is asked
                                                        for) and staff uploads made before the client's
                                                        submission or after the approval closed the cycle.
                                                        The provenance also shows pre-submission, where the
                                                        chrome is off but a staff file needs explaining. */}
                                                    {(f.identity_only || f.outside_cycle)
                                                        ? <ProvenanceBadge name={f.uploaded_by} role={f.uploaded_by_role} viaWhatsApp={!!f.via_whatsapp} />
                                                        : <StatusBadge status={f.review_status || 'pending'} />}
                                                </div>
                                            )}
                                            <div className="w-[216px] shrink-0 flex flex-wrap items-center gap-2 justify-center">
                                                {cat.is_cc_slot && (!f.identity_document_type || f.identity_document_type === 'cc') && (() => {
                                                    const access = citizenCardOcrAccess(citizenCardOcr, group.holderId, canExtractCitizenCard);
                                                    if (access.allowed) return !citizenCardOcrNeedsReview(citizenCardOcr, group.holderId) ? null : <CitizenCardExtractionAction key={`${proposalId}:${group.holderId}:${f.id}`} proposalId={proposalId} holderId={group.holderId} documentId={f.id} />;
                                                    return access.visible ? <span className="text-xs text-neutral-600" title={access.reason}>Extração do CC indisponível</span> : null;
                                                })()}
                                                <a
                                                    href={route('documents.view', f.id)}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="inline-flex items-center gap-1.5 rounded-full border border-neutral-100 bg-white px-3 py-1.5 text-xs font-semibold text-neutral-800 hover:bg-neutral-50 shrink-0"
                                                >
                                                    <FaEye className="text-accent-ink" /> Visualizar
                                                </a>
                                                {/* LF-1097 — invalidar um documento validado depois de a
                                                    documentação estar aprovada. Só documentos do ciclo
                                                    (com veredicto aprovado); os ficheiros da equipa e a
                                                    identificação em arquivo não têm veredicto a anular. */}
                                                {canInvalidate
                                                    && f.review_status === 'approved'
                                                    && !f.identity_only
                                                    && !f.outside_cycle && (
                                                    <button
                                                        type="button"
                                                        onClick={() => { setInvalidateNote(refreshRound ? REFRESH_INVALIDATE_NOTE : ''); setInvalidateTarget(f); }}
                                                        title="Invalida este documento: o processo regressa a «Documentos requisitados» e o cliente é notificado"
                                                        className="inline-flex items-center gap-1.5 rounded-full border border-red-600 px-3 py-1.5 text-xs font-bold text-red-700 hover:bg-red-50 shrink-0"
                                                    >
                                                        Invalidar
                                                    </button>
                                                )}
                                                {/* Available on EVERY file in every phase (user
                                                    decision 19/08): uniform with "Outros
                                                    Documentos" — the dialog states the phase's
                                                    consequences and whoever holds the permission
                                                    decides. */}
                                                {canDelete && (
                                                    <Button variant="dark" size="sm" className="gap-1.5 shrink-0"
                                                        type="button"
                                                        onClick={() => setDeleteTarget({
                                                            id: f.id,
                                                            name: f.name,
                                                            isIdentity: !!f.identity_only,
                                                            // Identification that is not a CC never
                                                            // reaches the client and is not part of
                                                            // the cycle, so neither sentence applies.
                                                            clientVisible: !f.identity_only,
                                                            // Only point at "Rejeitar Seleção" where
                                                            // the button is actually on screen — it is
                                                            // gone once the documentation is returned
                                                            // or approved — and never for staff files
                                                            // (outside_cycle): they carry no verdict,
                                                            // so rejecting is not a path for them.
                                                            canReject: canValidate && !f.identity_only && !f.outside_cycle,
                                                            // LF-100101: a validated document deleted
                                                            // notifies the client to reenviar — warn here.
                                                            // Matches the backend exactly (it fires on
                                                            // review_status==='approved'); no identity /
                                                            // outside-cycle exclusion, or the dialog and
                                                            // the email would disagree.
                                                            docValidated: f.review_status === 'approved',
                                                        })}
                                                    >
                                                        <Trash2 size={13} className="text-accent-ink" /> Eliminar
                                                    </Button>
                                                )}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    );
                            })}
                        </div>
                    );
                })}
                {checklistCats.length === 0 && (
                    <p className="text-sm text-neutral-600 italic py-6 text-center">
                        {showDocsChrome
                            ? 'Sem documentos pedidos para este processo.'
                            : 'Aguarda a submissão da documentação pelo cliente.'}
                    </p>
                )}
            </div>

            {/* Histórico — submissões e devoluções. Ambos crescem sem limite ao
                longo de um processo, por isso vivem num diálogo com scroll, e não
                empilhados por cima da lista de documentos. */}
            <Modal
                show={!!historyTab}
                onClose={() => setHistoryTab(null)}
                maxWidth="lg"
                labelledBy={`${dialogIds}-history`}
                panelClassName="max-h-[85vh] flex flex-col"
            >
                        <div className="p-6 pb-0">
                            <h2 id={`${dialogIds}-history`} className="text-lg font-black text-primary mb-4">Histórico do processo</h2>
                            <div className="flex gap-2 border-b border-neutral-200">
                                {[
                                    { key: 'submissions', label: `Submissões (${submissionHistory.length})` },
                                    ...(pastReturns.length > 0 ? [{
                                        // With a devolution still open, the one the client is
                                        // acting on lives in the amber block above — this tab
                                        // holds only the earlier ones, and says so.
                                        key: 'returns',
                                        label: `${isReturned ? 'Devoluções anteriores' : 'Devoluções'} (${pastReturns.length})`,
                                    }] : []),
                                    ...(downloadHistory.length > 0 ? [{ key: 'downloads', label: `Downloads (${downloadHistory.length})` }] : []),
                                ].map((tab) => (
                                    <button
                                        key={tab.key}
                                        type="button"
                                        onClick={() => setHistoryTab(tab.key)}
                                        aria-pressed={shownHistoryTab === tab.key}
                                        className={`px-3 pb-2 text-sm font-bold border-b-2 -mb-px transition-colors motion-reduce:transition-none focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent ${
                                            shownHistoryTab === tab.key
                                                ? 'border-accent text-primary'
                                                : 'border-transparent text-neutral-600 hover:text-neutral-800'
                                        }`}
                                    >
                                        {tab.label}
                                    </button>
                                ))}
                            </div>
                        </div>

                        <div className="flex-1 min-h-0 overflow-y-auto p-6 pt-4">
                            {shownHistoryTab === 'submissions' && (
                                submissionHistory.length > 0 ? (
                                    <ul className="space-y-3">
                                        {submissionHistory.map((h, i) => (
                                            <li key={i} className="flex items-start gap-3">
                                                <span className="mt-1.5 w-2 h-2 rounded-full bg-accent shrink-0" />
                                                <div className="min-w-0">
                                                    <p className="text-sm font-bold text-neutral-800">{h.date}</p>
                                                    {h.label ? <p className="text-xs text-neutral-600">{h.label}</p> : null}
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                ) : (
                                    <p className="text-sm text-neutral-600 italic">
                                        {lastSubmission ? `Submissão registada em ${lastSubmission}.` : 'Sem histórico de submissões registado.'}
                                    </p>
                                )
                            )}

                            {/* Quem tirou cópia da documentação do cliente. São dados
                                pessoais: sem este registo, uma exportação não deixava
                                rasto nenhum. */}
                            {shownHistoryTab === 'downloads' && (
                                <ul className="space-y-3">
                                    {downloadHistory.map((h, i) => (
                                        <li key={i} className="flex items-start gap-3">
                                            <span className="mt-1.5 w-2 h-2 rounded-full bg-accent shrink-0" />
                                            <div className="min-w-0">
                                                <p className="text-sm font-bold text-neutral-800">{h.date}</p>
                                                <p className="text-xs text-neutral-600">
                                                    {h.by_name || 'Utilizador desconhecido'}
                                                    {h.count ? ` — ${h.count} ${h.count === 1 ? 'documento' : 'documentos'}` : ''}
                                                </p>
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            )}

                            {shownHistoryTab === 'returns' && (
                                /* Collapsed by default beyond the first: with many
                                   devolutions the notes alone would be a wall of text. */
                                <div className="space-y-2">
                                    {pastReturns.map((r, i) => {
                                        const lines = (r.note || '').split('\n').map((l) => l.trim()).filter(Boolean);
                                        // The note carries one line per (titular, justification),
                                        // so on a 2-holder process a single common reason produces
                                        // two lines. Count the distinct justifications instead —
                                        // "2 motivos" for one reason repeated would be wrong.
                                        const reasons = new Set(lines.map((line) => {
                                            const body = line.replace(/^•\s*/, '');
                                            const sep = body.indexOf(': ');
                                            return (sep === -1 ? body : body.slice(sep + 2)).trim().toLowerCase();
                                        }));
                                        const isOpen = expandedReturn === i;
                                        return (
                                            <div key={i} className="rounded-lg border border-warning/20 bg-warning-light overflow-hidden">
                                                <button
                                                    type="button"
                                                    onClick={() => setExpandedReturn(isOpen ? -1 : i)}
                                                    aria-expanded={isOpen}
                                                    className="w-full flex items-center gap-2 px-3 py-2.5 text-left hover:bg-warning/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-accent"
                                                >
                                                    <div className="flex-1 min-w-0">
                                                        <p className="text-sm font-bold text-neutral-900">{r.at_formatted}</p>
                                                        <p className="text-xs text-warning truncate">
                                                            {r.by_name ? `${r.by_name} · ` : ''}
                                                            {reasons.size} {reasons.size === 1 ? 'motivo' : 'motivos'}
                                                        </p>
                                                    </div>
                                                    <FaChevronDown className={`text-xs text-warning shrink-0 transition-transform motion-reduce:transition-none ${isOpen ? '' : '-rotate-90'}`} />
                                                </button>
                                                {isOpen && (
                                                    <ul className="px-3 pb-3 space-y-1">
                                                        {lines.map((line, j) => (
                                                            <li key={j} className="text-xs text-neutral-900 italic leading-snug">{line}</li>
                                                        ))}
                                                    </ul>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </div>

                        <div className="flex justify-end p-6 pt-0">
                            <Button variant="secondary" type="button" onClick={() => setHistoryTab(null)}>
                                Fechar
                            </Button>
                        </div>
            </Modal>

            {/* LF-1097 — confirmação da invalidação, com justificação obrigatória:
                é o que o cliente recebe por email para saber o que corrigir. */}
            <Modal
                show={!!invalidateTarget}
                onClose={() => setInvalidateTarget(null)}
                closeable={!invalidating}
                maxWidth="lg"
                labelledBy={`${dialogIds}-invalidate`}
            >
                <div className="p-6">
                        <h2 id={`${dialogIds}-invalidate`} className="text-xl font-bold text-neutral-900 mb-2">Invalidar documento validado</h2>
                        <p className="text-sm text-neutral-800 mb-3">
                            Vais invalidar <strong>{shownInvalidate?.name}</strong>.
                        </p>
                        <div className="rounded-lg bg-red-50 border border-red-200 p-3 text-sm text-red-800 mb-4">
                            {isReturned ? (
                                <>
                                    A devolução já está com o cliente: este documento <strong>junta-se às correções
                                    pedidas</strong> e o cliente recebe de novo o email de devolução com todas as
                                    justificações. A etapa e o prazo não mudam.
                                </>
                            ) : (
                                <>
                                    O processo <strong>regressa a «Documentos requisitados»</strong>, a janela de
                                    30 dias do cliente recomeça, a página de submissão volta a aceitar uploads e
                                    o cliente recebe o email de devolução com a tua justificação. Quando ele
                                    voltar a submeter, o processo regressa a «Documentos em validação».
                                </>
                            )}
                        </div>
                        {pendingBankSends > 0 && (
                            <div className="rounded-lg bg-amber-50 border border-amber-200 p-3 text-sm text-amber-900 mb-4">
                                {pendingBankSends === 1
                                    ? 'O envio agendado aos bancos é cancelado'
                                    : `Os ${pendingBankSends} envios agendados aos bancos são cancelados`}
                                {' '}— levariam este documento. Podes voltar a agendar depois de aprovares a documentação corrigida.
                            </div>
                        )}
                        <label className="block text-xs font-black uppercase text-neutral-600 mb-1">
                            Justificação (obrigatória)
                        </label>
                        <textarea
                            aria-label="Justificação (obrigatória)"
                            value={invalidateNote}
                            onChange={(e) => setInvalidateNote(e.target.value)}
                            rows={3}
                            maxLength={1000}
                            placeholder="Ex.: O documento está desatualizado — é necessária uma versão mais recente."
                            className={cn(fieldClass({ multiline: true }), "w-full")}
                        />
                        {invalidateNote.trim().length > 0 && invalidateNote.trim().length < 5 && (
                            <p className="text-xs text-red-600 mt-1">Mínimo 5 caracteres.</p>
                        )}
                        <div className="flex flex-wrap justify-end gap-2 mt-4">
                            <Button variant="secondary" type="button" onClick={() => setInvalidateTarget(null)} disabled={invalidating}>
                                Cancelar
                            </Button>
                            <Button variant="danger" type="button" onClick={confirmInvalidate} disabled={invalidating || invalidateNote.trim().length < 5}>
                                {invalidating ? 'A invalidar…' : 'Invalidar e notificar cliente'}
                            </Button>
                        </div>
                </div>
            </Modal>

            <DeleteConfirmationDialog
                isOpen={!!deleteTarget}
                onClose={() => !deleting && setDeleteTarget(null)}
                onConfirm={confirmDeleteFile}
                // "do cliente" is only true for what he submitted; the
                // identification came from the agent at registration.
                title={deleteTarget?.isIdentity ? 'Eliminar documento de identificação' : 'Eliminar documento do cliente'}
                description={deleteDocumentDescription(deleteTarget?.name, {
                    clientVisible: deleteTarget?.clientVisible !== false,
                    canReject: deleteTarget?.canReject !== false,
                    docsApproved,
                    docValidated: !!deleteTarget?.docValidated,
                })}
                confirmText="Eliminar mesmo assim"
                loading={deleting}
            />

            {/* Rejection note for the selected documents — same dialog chrome as
                the upload confirmation above. */}
            {/* max-w-2xl e caixas redimensionáveis (LF-100174): o motivo
                é o que o cliente lê no email, e em duas linhas de
                max-w-lg a GC escrevia às cegas. Os motivos são curtos
                por natureza (um por documento), por isso ficam mais
                pequenos do que as caixas de mensagem — mas puxam-se. */}
            <Modal
                show={rejectOpen}
                onClose={() => setRejectOpen(false)}
                closeable={!busy}
                maxWidth="2xl"
                labelledBy={`${dialogIds}-reject`}
                panelClassName="max-h-[85vh] flex flex-col p-6"
            >
                        <h2 id={`${dialogIds}-reject`} className="text-lg font-black text-primary mb-3">
                            Rejeitar {selectedForReject.length} documento{selectedForReject.length === 1 ? '' : 's'}
                        </h2>
                        <p className="text-sm text-neutral-700 mb-4">
                            Cada documento leva a sua justificação — é o que o cliente recebe por email para saber
                            o que tem de corrigir.
                        </p>

                        {/* Shortcut for the common case: same reason for everything. */}
                        {selectedForReject.length > 1 && (
                            <div className="mb-4 rounded-2xl bg-neutral-50 border border-neutral-200 p-3">
                                <label htmlFor={`${dialogIds}-reject-common`} className="block text-xs font-bold text-neutral-700 mb-1">Motivo comum</label>
                                <textarea
                                    id={`${dialogIds}-reject-common`}
                                    value={rejectCommonNote}
                                    onChange={(e) => setRejectCommonNote(e.target.value)}
                                    rows={4}
                                    maxLength={1000}
                                    placeholder="Ex.: Os documentos estão ilegíveis. Volta a submeter com melhor qualidade."
                                    className={cn(fieldClass({ multiline: true }), 'bg-white border-neutral-300 w-full min-h-0 resize-y')}
                                />
                                <div className="flex justify-end mt-2">
                                    <Button variant="dark" size="sm"
                                        type="button"
                                        onClick={applyCommonNote}
                                        disabled={!rejectCommonNote.trim()}
                                    >
                                        Aplicar a todos
                                    </Button>
                                </div>
                            </div>
                        )}

                        <div className="flex-1 min-h-0 overflow-y-auto space-y-3 pr-1">
                            {selectedForReject.map((row) => {
                                const value = rejectNotes[row.id] || '';
                                const short = value.trim().length > 0 && value.trim().length < 5;
                                return (
                                    <div key={row.id}>
                                        <label htmlFor={`${dialogIds}-reject-${row.id}`} className="block text-sm font-bold text-neutral-800">
                                            {row.group ? <span className="text-neutral-600 font-semibold">{row.group} · </span> : null}
                                            {row.title}
                                        </label>
                                        {row.detail && <p className="text-xs text-neutral-600 mb-1">{row.detail}</p>}
                                        <textarea
                                            id={`${dialogIds}-reject-${row.id}`}
                                            value={value}
                                            onChange={(e) => setRejectNotes((prev) => ({ ...prev, [row.id]: e.target.value }))}
                                            rows={3}
                                            maxLength={1000}
                                            placeholder="Motivo desta rejeição…"
                                            aria-invalid={short || undefined}
                                            className={cn(fieldClass({ multiline: true, invalid: short }), 'w-full min-h-0 resize-y')}
                                        />
                                        {short && <p className="text-xs text-danger">Mínimo 5 caracteres.</p>}
                                    </div>
                                );
                            })}
                        </div>

                        <div className="flex flex-wrap justify-end gap-2 mt-4">
                            <Button variant="secondary" type="button" onClick={() => setRejectOpen(false)} disabled={busy}>
                                Cancelar
                            </Button>
                            <Button
                                type="button"
                                variant="danger"
                                onClick={confirmBulkReject}
                                disabled={busy || !rejectNotesReady}
                            >
                                {busy
                                    ? <><FaSpinner className="animate-spin" /> A rejeitar…</>
                                    : `Rejeitar ${selectedForReject.length}`}
                            </Button>
                        </div>
            </Modal>

            {/* LF-100442 — closing the documentation phase without the client. */}
            <Modal
                show={!!(advanceOpen && staffAdvance && !staffAdvance.blocker)}
                onClose={() => setAdvanceOpen(false)}
                closeable={!advancing}
                maxWidth="lg"
                labelledBy={`${dialogIds}-advance`}
            >
                <div className="p-6">
                        <h2 id={`${dialogIds}-advance`} className="text-xl font-bold text-neutral-900 mb-3">Avançar sem a submissão do cliente?</h2>
                        <p className="text-sm text-neutral-700 mb-3">
                            Todos os documentos obrigatórios estão carregados. Ao confirmar, o processo avança para{' '}
                            <strong>{stageAfterApproval || 'Documentos Aprovados'}</strong> sem esperar que o cliente carregue em
                            «Submeter documentos».
                        </p>
                        <ul className="text-sm text-neutral-700 mb-4 list-disc pl-5 space-y-1">
                            <li>O <strong>Cartão de Cidadão</strong> de cada {holderNouns.one} fica validado por ti.</li>
                            <li>O cliente recebe o aviso de documentação validada e deixa de poder submeter documentos pelo link.</li>
                            <li>Fica registado no histórico que foste tu a avançar.</li>
                        </ul>
                        <div className="flex flex-wrap justify-end gap-2">
                            <Button variant="secondary" type="button" onClick={() => setAdvanceOpen(false)} disabled={advancing}>
                                Cancelar
                            </Button>
                            <Button variant="primary" type="button" onClick={advanceWithoutClient} disabled={advancing}>
                                {advancing ? <><FaSpinner className="animate-spin" /> A avançar…</> : 'Aprovar e notificar cliente'}
                            </Button>
                        </div>
                </div>
            </Modal>

            {/* Closing the cycle — the only place an email about the documentation
                goes out to the client. */}
            <Modal
                show={finalizeOpen && !!validation?.ready}
                onClose={() => setFinalizeOpen(false)}
                closeable={!finalizing}
                maxWidth="lg"
                labelledBy={`${dialogIds}-finalize`}
            >
                {shownValidation?.ready && (
                    <div className="p-6">
                        <h2 id={`${dialogIds}-finalize`} className="text-lg font-black text-primary mb-3">
                            {shownValidation.ready === 'approve' ? 'Concluir validação e aprovar?' : 'Devolver documentação ao cliente?'}
                        </h2>

                        {shownValidation.ready === 'approve' ? (
                            <p className="text-sm text-neutral-700 mb-4">
                                Os <strong>{shownValidation.total}</strong> documentos submetidos estão todos aprovados e não
                                falta nenhum documento obrigatório. Ao confirmar, o processo avança para{' '}
                                <strong>{stageAfterApproval || 'Documentos Aprovados'}</strong> e o cliente recebe um email a confirmar — deixa de
                                poder submeter documentos por este link.
                            </p>
                        ) : (
                            <>
                                <p className="text-sm text-neutral-700 mb-3">
                                    <strong>{shownValidation.rejected}</strong> de <strong>{shownValidation.total}</strong> documentos
                                    foram rejeitados. Ao confirmar, o cliente recebe um email com as notas abaixo, o processo
                                    volta a <strong>Documentos requisitados</strong> e a página de submissão reabre para ele corrigir.
                                    {shownValidation.missing_slots > 0 && (
                                        <> Ainda {shownValidation.missing_slots === 1 ? 'falta' : 'faltam'}{' '}
                                        <strong>{shownValidation.missing_slots}</strong> documento{shownValidation.missing_slots === 1 ? '' : 's'} por
                                        submeter — o cliente pode enviá-los na mesma altura.</>
                                    )}
                                </p>
                                {/* A devolução deixou de exigir veredicto em tudo
                                    (LF-352), por isso pode ser confirmada a meio da
                                    revisão. Quando isso acontece a GC tem de o ver:
                                    os documentos por validar ficam por rever e o
                                    prazo do cliente recomeça do zero. */}
                                {shownValidation.pending > 0 && (
                                    <p className="text-sm text-neutral-900 rounded-lg border border-warning/30 bg-warning-light px-3 py-2 mb-3">
                                        Ainda há <strong>{shownValidation.pending}</strong> documento{shownValidation.pending === 1 ? '' : 's'} por
                                        validar. Ao devolver agora, {shownValidation.pending === 1 ? 'esse documento fica' : 'esses documentos ficam'}{' '}
                                        por rever, o cliente recebe apenas os motivos acima e os <strong>30 dias</strong> do prazo recomeçam.
                                    </p>
                                )}
                                <div className="max-h-52 overflow-y-auto rounded-lg border border-neutral-200 bg-neutral-50 p-3 mb-3 space-y-2">
                                    {rejectedPreview.map((row, i) => (
                                        <div key={i} className="text-xs">
                                            <p className="font-semibold text-neutral-800">
                                                {row.holder ? <span className="text-accent-ink">{row.holder} — </span> : null}
                                                {row.labels.join(', ')}
                                            </p>
                                            {row.note ? (
                                                <p className="text-neutral-700 italic">{row.note}</p>
                                            ) : (
                                                <p className="text-warning italic">Sem nota — o cliente só recebe o nome do documento.</p>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            </>
                        )}

                        <div className="flex flex-wrap justify-end gap-2">
                            <Button variant="secondary" type="button" onClick={() => setFinalizeOpen(false)} disabled={finalizing}>
                                Cancelar
                            </Button>
                            <Button
                                type="button"
                                variant={shownValidation.ready === 'approve' ? 'primary' : 'danger'}
                                onClick={finalizeValidation}
                                disabled={finalizing}
                            >
                                {finalizing
                                    ? <><FaSpinner className="animate-spin" /> A enviar…</>
                                    : (shownValidation.ready === 'approve' ? 'Aprovar e notificar cliente' : 'Devolver e notificar cliente')}
                            </Button>
                        </div>
                    </div>
                )}
            </Modal>

            {/* Confirmação do lembrete — mostra o destinatário e a lista exata
                que o email vai levar, para ninguém enviar às cegas. */}
            {/* Confirmação do download da seleção. Mostra o que vai sair já
                agrupado por titular, que é a arrumação que o ZIP vai ter. */}
            <Modal
                show={downloadOpen}
                onClose={() => setDownloadOpen(false)}
                maxWidth="lg"
                labelledBy={`${dialogIds}-download`}
            >
                    <div className="p-6">
                        <h2 id={`${dialogIds}-download`} className="text-lg font-black text-primary mb-3">
                            {selectedIds.length === 1 ? 'Download do documento?' : `Download de ${selectedIds.length} documentos?`}
                        </h2>
                        <p className="text-sm text-neutral-700 mb-3">
                            {selectedIds.length === 1
                                ? 'O ficheiro é transferido com o nome com que aparece no painel.'
                                : `Os ficheiros são agrupados num ficheiro .zip, numa pasta por ${holderNouns.one}.`}
                        </p>
                        <div className="max-h-52 overflow-y-auto rounded-lg border border-neutral-200 bg-neutral-50 p-3 mb-3 space-y-2">
                            {selectedForDownload.map((block, i) => (
                                <div key={i} className="text-xs">
                                    {block.label ? (
                                        <p className="font-semibold text-accent-ink">{block.label}</p>
                                    ) : null}
                                    {block.rows.map((row, j) => (
                                        <p key={j} className="text-neutral-800">• {row}</p>
                                    ))}
                                </div>
                            ))}
                        </div>
                        <div className="flex flex-wrap justify-end gap-2">
                            <Button variant="secondary" type="button" onClick={() => setDownloadOpen(false)}>
                                Cancelar
                            </Button>
                            <Button variant="dark" type="button" onClick={confirmBulkDownload}>
                                Download
                            </Button>
                        </div>
                    </div>
            </Modal>

            <Modal
                show={reminderOpen}
                onClose={() => setReminderOpen(false)}
                closeable={!reminding}
                maxWidth="lg"
                labelledBy={`${dialogIds}-reminder`}
            >
                    <div className="p-6">
                        <h2 id={`${dialogIds}-reminder`} className="text-lg font-black text-primary mb-3">Enviar lembrete ao cliente?</h2>
                        <p className="text-sm text-neutral-700 mb-3">
                            {clientName ? <><strong>{clientName}</strong></> : `O ${holderNouns.first}`}
                            {clientEmail ? <> ({clientEmail})</> : ''} recebe um email com a lista dos{' '}
                            <strong>{missingDocuments.length}</strong> documento{missingDocuments.length === 1 ? '' : 's'} em
                            falta e o link para os enviar. O processo não é alterado.
                        </p>
                        <div className="max-h-52 overflow-y-auto rounded-lg border border-neutral-200 bg-neutral-50 p-3 mb-3 space-y-1">
                            {missingDocuments.map((doc, i) => (
                                <p key={i} className="text-xs text-neutral-800">• {doc}</p>
                            ))}
                        </div>
                        <p className="text-xs text-neutral-600 mb-4">
                            Este email também sai automaticamente, sozinho, ao longo do prazo de submissão.
                            {lastReminderAt ? ` O último lembrete saiu em ${lastReminderAt}.` : ''}
                        </p>
                        <div className="flex flex-wrap justify-end gap-2">
                            <Button variant="secondary" type="button" onClick={() => setReminderOpen(false)} disabled={reminding}>
                                Cancelar
                            </Button>
                            <Button variant="dark"
                                type="button"
                                onClick={() => {
                                    setReminding(true);
                                    onSendReminder({ onFinish: () => { setReminding(false); setReminderOpen(false); } });
                                }}
                                disabled={reminding}
                            >
                                {reminding ? <><FaSpinner className="animate-spin" /> A enviar…</> : 'Enviar lembrete'}
                            </Button>
                        </div>
                    </div>
            </Modal>
        </div>
    );
}

// ---------------------------------------------------------------------------
// "Outros Documentos" — upload livre de anexos exteriores ao formulário, com
// escolha de categoria e titular + zona de drag-drop.
// ---------------------------------------------------------------------------
export function OtherDocumentsCard({
    proposalId,
    canExtractCitizenCard: canExtractCitizenCardOnPage = false,
    citizenCardOcr = null,
    categoryOptions = [],
    holderOptions = [],
    existingDocuments = [],
    canUpload = true,
    canDelete = true,
    // LF-253: quando falso (Consultor), o card mostra só o upload — a lista de
    // "Documentos carregados" fica escondida, para o consultor poder submeter
    // sem ver os documentos do processo.
    canView = true,
    // What each category already holds, so an upload can warn instead of silently
    // piling on. Identification is singled out: it is stored encrypted and split
    // by side, and re-uploading a side replaces it rather than adding.
    categoryCounts = {},
    identityCategoryId = null,
    identitySlotsByHolder = {},
    // Where the process stands relative to the validation cycle — picks the
    // category-destination copy: pre-submission, open cycle, or post-approval.
    docsSubmitted = false,
    docsApproved = false,
    // LF-100200: um processo apagado por retirada de consentimento não é um
    // processo aprovado — a caixa desativada tem de dizer o que aconteceu.
    rgpdWithdrawn = false,
    rgpdRejectionKind = null,
}) {
    const holderNouns = useHolderNouns();
    const documentsPaused = useDocumentsPaused();
    // A caixa arranca aberta; o que se guarda é o estado recolhido (LF-1086).
    const [collapsed, setCollapsed] = useCollapseMemory('other-documents');
    const open = !collapsed;
    const [catOpen, setCatOpen] = useState(true);
    const [holderOpen, setHolderOpen] = useState(true);
    const [categoryId, setCategoryId] = useState(null);
    const [holderId, setHolderId] = useState(holderOptions[0]?.id ?? null);
    const [uploading, setUploading] = useState(false);
    const [dragOver, setDragOver] = useState(false);
    const inputRef = useRef(null);
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [deleting, setDeleting] = useState(false);

    const confirmDeleteExisting = () => {
        if (!deleteTarget) return;
        setDeleting(true);
        router.delete(route('process.delete-document', { documentId: deleteTarget.id }), {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'Documento eliminado', type: 'success' }),
            onError: () => handleToast({ message: 'Não foi possível eliminar o documento', type: 'error' }),
            onFinish: () => { setDeleting(false); setDeleteTarget(null); },
        });
    };

    const isIdentity = identityCategoryId !== null && categoryId === identityCategoryId;
    const identity = identitySlotsByHolder[holderId] || { type: 'cc', sides: {} };
    const identityTwoSided = identity.type === 'cc';
    const [extractData, setExtractData] = useState(true);
    const ccAccess = citizenCardOcrAccess(citizenCardOcr, holderId, canExtractCitizenCardOnPage);
    const canExtractCitizenCard = ccAccess.allowed;
    const ocr = useCitizenCardOcr(proposalId, holderId, `${categoryId}:${identity.type}:${canExtractCitizenCard}`);
    const identitySides = identityTwoSided
        ? [{ side: 'front', label: 'Frente do CC' }, { side: 'back', label: 'Verso do CC' }]
        : [{ side: 'single', label: IDENTITY_TYPE_LABELS[identity.type] || 'Documento de Identificação' }];

    // What the client actually sees of an identification upload. The public page
    // merges identity documents into the CC slot (DocumentUploadController::show,
    // $ccIdentityByHolder) — but only those whose identity_document_type is cc,
    // and deleteUpload lets him remove exactly those until approval. A passport
    // or título de residência is filtered out of both, so it stays internal.
    const identityVisibility = identityTwoSided && documentsPaused
        ? {
            tone: 'border-neutral-200 bg-neutral-50 text-neutral-600',
            node: (
                <><strong>Documento interno, por agora.</strong> Neste tipo de financiamento ainda não há pedido
                de documentos ao cliente, por isso ele não o vê. Fica guardado cifrado, e carregar de novo
                substitui o lado (frente/verso) que escolheres.</>
            ),
        }
        : identityTwoSided
        ? (docsApproved
            ? {
                // After approval the client's page is locked to the banner —
                // he does not see this upload.
                tone: 'border-neutral-100 bg-neutral-50 text-neutral-700',
                node: (
                    <><strong>A página do cliente já está fechada</strong> — ele não volta a ver o
                    Cartão de Cidadão. Fica guardado cifrado, e carregar de novo substitui o lado
                    (frente/verso) que escolheres.</>
                ),
            }
            : {
                tone: 'border-amber-300 bg-amber-50 text-amber-900',
                node: (
                    // View-only for the client: uploaded by the team it arrives
                    // implicitly validated, so his page never offers to remove it.
                    <><strong>O cliente vai ver este documento.</strong> O Cartão de Cidadão aparece na
                    página onde ele submete a documentação — pode abri-lo, mas não removê-lo: carregado
                    pela equipa, fica desde já validado. Fica guardado cifrado, e carregar de novo
                    substitui o lado (frente/verso) que escolheres.</>
                ),
            })
        : {
            tone: 'border-neutral-100 bg-neutral-50 text-neutral-700',
            node: (
                <><strong>Documento de identificação.</strong> Fica guardado cifrado e <strong>não</strong>
                {' '}aparece na página do cliente — só o Cartão de Cidadão aparece lá. Carregar de novo
                substitui o ficheiro.</>
            ),
        };

    // Files picked but not yet sent: identification needs a side, and any category
    // that already has content asks for confirmation first.
    const [pending, setPending] = useState(null);
    const [pendingSide, setPendingSide] = useState(null);
    const dialogIds = useId();
    const shownPending = useLastOpen(pending);

    const selectedCategory = categoryOptions.find((c) => c.id === categoryId) || null;
    const categoryTitle = selectedCategory?.title || null;
    // A shared category belongs to the process, not to a titular — see the
    // is_per_holder note where docCategoryOptions is built.
    const categoryIsShared = selectedCategory ? selectedCategory.is_per_holder === false : false;
    const uploadHolderId = categoryIsShared ? null : holderId;

    const existingCount = categoryId
        ? (categoryCounts[`${categoryId}:${uploadHolderId}`] ?? categoryCounts[`${categoryId}:shared`] ?? 0)
        : 0;

    const startUpload = (fileList) => {
        const files = [...(fileList || [])];
        if (!files.length || !canUpload) return;
        if (isIdentity) {
            setPendingSide(identitySides[0].side);
            setPending({ files: [files[0]], kind: 'identity' });
            return;
        }
        // Anything filed under a category is published straight to the client's
        // upload page (uploadDocument stamps submitted_at), so it always gets a
        // confirmation. Free attachments — no category — stay internal.
        if (categoryId) {
            setPending({ files, kind: 'category' });
            return;
        }
        doUpload(files);
    };

    const doUpload = async (files, side = null) => {
        if (!files.length) return;
        const token = ocr.begin();
        const shouldExtract = !!side && identityTwoSided && extractData && canExtractCitizenCard;
        let uploadedDocumentId = null;
        setUploading(true);
        try {
            for (const file of files) {
                const fd = new FormData();
                fd.append('file', file);
                if (side) {
                    // Identification goes through its own endpoint: encrypted, on the
                    // private disk, and replacing whatever occupied that side.
                    fd.append('titular_type', 'account_holder');
                    fd.append('titular_id', holderId);
                    fd.append('document_type', identity.type);
                    fd.append('side', side);
                    // eslint-disable-next-line no-await-in-loop
                    const { data } = await axios.post(route('proposals.cc-documents.upload', { proposalId }), fd, {
                        headers: { Accept: 'application/json' },
                    });
                    uploadedDocumentId = data.document?.id;
                } else {
                    if (uploadHolderId) fd.append('holder_id', uploadHolderId);
                    if (categoryId) fd.append('funding_required_document_id', categoryId);
                    else fd.append('document_type', 'other');
                    // Accept: application/json makes a failed validation come back
                    // as a 422 the catch below can read. Without it Laravel answers
                    // with a 302 redirect that axios follows silently — the upload
                    // failed and the user still saw the green toast (§13.7).
                    // eslint-disable-next-line no-await-in-loop
                    await axios.post(route('process.upload-document', { proposalId }), fd, {
                        headers: { Accept: 'application/json' },
                    });
                }
            }
            handleToast({ message: files.length > 1 ? 'Documentos carregados' : 'Documento carregado', type: 'success' });
            router.reload({ preserveScroll: true, preserveState: true });
            setUploading(false);
            setPending(null);
            if (shouldExtract) void ocr.extract(uploadedDocumentId, token);
        } catch (e) {
            const errors = e?.response?.data?.errors;
            handleToast({
                message: 'Erro ao carregar o documento',
                type: 'error',
                description: (errors && Object.values(errors).flat()[0]) || e?.response?.data?.message,
            });
        } finally {
            setUploading(false);
            setPending(null);
            setPendingSide(null);
        }
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            <div className="flex items-center justify-between">
                <h2 className="text-xl font-bold text-neutral-900">Outros Documentos</h2>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="p-1">
                    <FaChevronDown className={`text-accent-ink transition-transform ${open ? '' : '-rotate-90'}`} />
                </button>
            </div>

            {open && (
                <>
                    <p className="text-sm text-neutral-600 mt-1 mb-4">
                        {canUpload
                            ? 'Recebeste um documento exterior ao formulário? Adiciona-o aqui:'
                            : 'Documentos carregados pela equipa neste processo.'}
                    </p>

                    {/* Nothing can be added once the documentation is approved, so
                        the category/titular pickers and the destination notice are
                        noise — the card is then just the list of what is there. */}
                    {canUpload && (
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        {/* Categoria — escolha única, com "Sem categoria" como opção
                            explícita: era a opção por omissão, mas nada na página dizia
                            que existia nem o que mudava. */}
                        <div>
                            <button
                                type="button"
                                onClick={() => setCatOpen((v) => !v)}
                                aria-expanded={catOpen}
                                className="w-full text-left rounded-full border-2 border-accent/40 px-4 py-3 flex items-center justify-between gap-3 focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                            >
                                <span className="min-w-0">
                                    <span className="block text-sm font-semibold text-neutral-800">Categoria <span className="font-normal text-neutral-600">(opcional)</span></span>
                                    <span className="block text-xs text-neutral-600 truncate">{categoryTitle || 'Sem categoria — documento interno'}</span>
                                </span>
                                <FaChevronDown className={`text-accent-ink shrink-0 transition-transform ${catOpen ? '' : '-rotate-90'}`} />
                            </button>
                            {catOpen && (
                                <div className="mt-2 rounded-2xl border border-neutral-100 max-h-32 overflow-y-auto divide-y divide-neutral-50">
                                    <label className="flex items-center gap-2 px-3 py-2 text-sm text-neutral-700 cursor-pointer hover:bg-neutral-50">
                                        <input
                                            type="radio"
                                            name="other-doc-category"
                                            checked={categoryId === null}
                                            onChange={() => setCategoryId(null)}
                                            className="w-4 h-4 accent-accent"
                                        />
                                        <span>Sem categoria <span className="text-xs text-neutral-600">— só para uso interno</span></span>
                                    </label>
                                    {categoryOptions.length === 0 && (
                                        <p className="px-3 py-2 text-xs text-neutral-600 italic">Sem categorias disponíveis.</p>
                                    )}
                                    {categoryOptions.map((c) => (
                                        <label key={c.id} className="flex items-center gap-2 px-3 py-2 text-sm text-neutral-700 cursor-pointer hover:bg-neutral-50">
                                            <input
                                                type="radio"
                                                name="other-doc-category"
                                                checked={categoryId === c.id}
                                                onChange={() => setCategoryId(c.id)}
                                                className="w-4 h-4 accent-accent"
                                            />
                                            {c.title}
                                        </label>
                                    ))}
                                </div>
                            )}
                        </div>

                        {/* Titular — sempre um selecionado: um anexo sem titular não
                            aparece em lado nenhum da página (holderDocuments é
                            indexado por titular). */}
                        <div>
                            <button
                                type="button"
                                onClick={() => setHolderOpen((v) => !v)}
                                aria-expanded={holderOpen}
                                className="w-full text-left rounded-full border-2 border-accent/40 px-4 py-3 flex items-center justify-between gap-3 focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                            >
                                <span className="min-w-0">
                                    <span className="block text-sm font-semibold text-neutral-800">{holderNouns.one === 'sócio-gerente' ? 'De que sócio-gerente é o documento' : 'Titular do documento'}</span>
                                    <span className="block text-xs text-neutral-600 truncate">
                                        {categoryIsShared
                                            ? 'Não se aplica — documento comum ao processo'
                                            : (holderOptions.find((h) => h.id === holderId)?.label || `Sem ${holderNouns.many}`)}
                                    </span>
                                </span>
                                <FaChevronDown className={`text-accent-ink shrink-0 transition-transform ${holderOpen ? '' : '-rotate-90'}`} />
                            </button>
                            {holderOpen && (
                                <div className={`mt-2 rounded-2xl border border-neutral-100 divide-y divide-neutral-50 ${categoryIsShared ? 'opacity-50 pointer-events-none' : ''}`}>
                                    {holderOptions.length === 0 && (
                                        <p className="px-3 py-2 text-xs text-neutral-600 italic">Sem {holderNouns.many}.</p>
                                    )}
                                    {holderOptions.map((h) => (
                                        <label key={h.id} className="flex items-center gap-2 px-3 py-2 text-sm text-neutral-700 cursor-pointer hover:bg-neutral-50">
                                            <input
                                                type="radio"
                                                name="other-doc-holder"
                                                checked={!categoryIsShared && holderId === h.id}
                                                onChange={() => setHolderId(h.id)}
                                                className="w-4 h-4 accent-accent"
                                            />
                                            {h.label}
                                        </label>
                                    ))}
                                </div>
                            )}
                        </div>
                    </div>
                    )}

                    {/* Onde o ficheiro vai parar. É a diferença que importa e não
                        estava dita em lado nenhum antes de o upload arrancar. */}
                    {canUpload && (
                    <div className={`mt-4 rounded-2xl border p-3 text-sm leading-snug ${!categoryId || (documentsPaused && !isIdentity) ? 'border-neutral-100 bg-neutral-50 text-neutral-700' : (isIdentity ? identityVisibility.tone : 'border-amber-300 bg-amber-50 text-amber-900')}`}>
                        {!categoryId && (
                            <><strong>Documento interno.</strong> Sem categoria, o ficheiro fica só nesta página — o cliente não o vê nem é notificado.</>
                        )}
                        {categoryId && isIdentity && identityVisibility.node}
                        {/* A staff upload never enters validation (the client emailed
                            it to the GC — implicitly validated), and after approval
                            the client's page is closed, so he no longer sees it. */}
                        {categoryId && !isIdentity && documentsPaused && (
                            <><strong>Documento interno, por agora.</strong> Fica em <strong>{categoryTitle}</strong> como carregado pela equipa; neste tipo de financiamento ainda não há pedido de documentos ao cliente, por isso ele não o vê.</>
                        )}
                        {categoryId && !isIdentity && !documentsPaused && !docsSubmitted && !docsApproved && (
                            <><strong>O cliente vai ver este documento.</strong> Fica em <strong>{categoryTitle}</strong>, na lista onde ele submete a documentação — deixa de lhe ser pedido e fica registado como carregado pela equipa, sem precisar de validação.</>
                        )}
                        {categoryId && !isIdentity && !documentsPaused && docsSubmitted && !docsApproved && (
                            <><strong>O cliente vai ver este documento.</strong> Fica em <strong>{categoryTitle}</strong>, na mesma lista onde ele submete a documentação, como carregado pela equipa — não entra na validação.</>
                        )}
                        {categoryId && !isIdentity && !documentsPaused && docsApproved && (
                            <><strong>A página do cliente já está fechada</strong> — ele não volta a ver este documento. Fica em <strong>{categoryTitle}</strong> como carregado pela equipa; a validação já está concluída e não é reaberta.</>
                        )}
                    </div>
                    )}
                    {canUpload && isIdentity && identityTwoSided && canExtractCitizenCard && <CitizenCardExtractionCheckbox checked={extractData} onChange={setExtractData} disabled={uploading} />}
                    {canUpload && isIdentity && identityTwoSided && !canExtractCitizenCard && <CitizenCardOcrUnavailable reason={ccAccess.reason} />}
                    {canExtractCitizenCard && <CitizenCardSuggestions state={ocr.state} onConfirm={ocr.confirm} />}

                    {/* Zona de drag-drop — desativada quando não é possível carregar
                        (ex.: documentos já aprovados). */}
                    {canUpload ? (
                        <div
                            onDragOver={(e) => { e.preventDefault(); setDragOver(true); }}
                            onDragLeave={() => setDragOver(false)}
                            onDrop={(e) => { e.preventDefault(); setDragOver(false); startUpload(e.dataTransfer.files); }}
                            {...pressable(() => !uploading && inputRef.current?.click(), "Escolher ficheiros para carregar")}
                            className={`mt-4 rounded-2xl border-2 border-dashed px-4 py-10 text-center cursor-pointer transition-colors ${PRESSABLE_FOCUS} ${dragOver ? 'border-accent bg-accent/5' : 'border-neutral-200 hover:border-accent/60'}`}
                        >
                            <input
                                ref={inputRef}
                                type="file"
                                multiple
                                accept=".pdf,.jpg,.jpeg,.png"
                                className="hidden"
                                onChange={(e) => { startUpload(e.target.files); e.target.value = ''; }}
                            />
                            {uploading ? (
                                <FaSpinner className="animate-spin mx-auto text-2xl text-accent-ink" />
                            ) : (
                                <FaPlus className="mx-auto text-2xl text-neutral-800" />
                            )}
                            <p className="mt-2 text-sm font-bold text-neutral-800">Arrasta para aqui o teu documento</p>
                            <p className="text-xs text-neutral-600">Ou clica para fazer upload</p>
                        </div>
                    ) : (
                        <div className="mt-4 rounded-2xl border-2 border-dashed border-neutral-100 bg-neutral-50 px-4 py-10 text-center cursor-not-allowed">
                            <FaPlus className="mx-auto text-2xl text-neutral-600" />
                            <p className="mt-2 text-sm font-bold text-neutral-600">{uploadDisabledNotice({ rgpdWithdrawn, rgpdRejectionKind }).title}</p>
                            <p className="text-xs text-neutral-600">{uploadDisabledNotice({ rgpdWithdrawn, rgpdRejectionKind }).detail}</p>
                        </div>
                    )}

                    {/* Documentos já carregados como "outros" (anexos livres).
                        LF-253: escondido de quem só pode submeter (canView=false). */}
                    {canView && existingDocuments.length > 0 && (
                        <div className="mt-5">
                            <p className="text-xs font-bold text-neutral-600 uppercase tracking-wide mb-2">Documentos carregados</p>
                            <div className="rounded-2xl border border-neutral-50 divide-y divide-neutral-50">
                                {existingDocuments.map((d) => {
                                    // A slot upload is named after its own category (see
                                    // fieldLabel() on the controller), sometimes with a
                                    // "(n)" suffix — repeating it under the name reads as
                                    // a bug, so the meta line drops it in that case.
                                    const categoryIsName = d.categoryLabel
                                        && (d.name || '').replace(/\s*\(\d+\)\s*$/, '') === d.categoryLabel;
                                    const meta = [categoryIsName ? null : d.categoryLabel, d.holderLabel].filter(Boolean).join(' · ');
                                    return (
                                    <div key={d.id} className="flex items-center gap-3 px-3 sm:px-4 py-2.5 hover:bg-neutral-50">
                                        {/* Name on top, then who it belongs to and, for a
                                            slot upload, the category it was filed under. */}
                                        <div className="flex-1 min-w-0">
                                            <p className="truncate text-sm text-neutral-800" title={d.name}>{d.name}</p>
                                            {meta && <p className="truncate text-xs text-neutral-600" title={meta}>{meta}</p>}
                                        </div>
                                        <a
                                            href={route('documents.view', d.id)}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="inline-flex items-center gap-1.5 rounded-full border border-neutral-100 bg-white px-3 py-1.5 text-xs font-semibold text-neutral-800 hover:bg-neutral-50 shrink-0"
                                        >
                                            <FaEye className="text-accent-ink" /> Visualizar
                                        </a>
                                        {canDelete && (
                                            <Button variant="dark" size="sm" className="gap-1.5 shrink-0"
                                                type="button"
                                                onClick={() => setDeleteTarget({ id: d.id, name: d.name, clientVisible: d.clientVisible !== false })}
                                            >
                                                <Trash2 size={13} className="text-accent-ink" /> Eliminar
                                            </Button>
                                        )}
                                    </div>
                                    );
                                })}
                            </div>
                        </div>
                    )}
                </>
            )}


            {/* Upload confirmation. Every category upload is confirmed, because it
                reaches the client's page either way; identification also asks which
                side and says plainly that the side will be replaced. */}
            <Modal
                show={!!pending}
                onClose={() => setPending(null)}
                closeable={!uploading}
                maxWidth="md"
                labelledBy={`${dialogIds}-upload`}
            >
                {shownPending && (
                    <div className="p-6">
                        <h2 id={`${dialogIds}-upload`} className="text-lg font-black text-primary mb-3">
                            {shownPending.kind === 'identity' ? 'Documento de identificação' : 'Adicionar documento à categoria'}
                        </h2>

                        {/* Slot uploads are published on the spot (submitted_at) and the
                            client's page lists them by name: he sees the file appear, can
                            open it and can even remove it. Identification carries no
                            funding_required_document_id, so it is not in that list — but a
                            Cartão de Cidadão is merged into the CC slot separately and is
                            just as visible (see identityVisibility). */}
                        {shownPending.kind === 'identity' ? (
                            <div className={`mb-4 rounded-lg border p-3 ${identityVisibility.tone}`}>
                                <p className="text-sm leading-snug">{identityVisibility.node}</p>
                            </div>
                        ) : documentsPaused ? (
                            // LF-1494: no documents request for this type, so no link.
                            <div className="mb-4 rounded-lg border border-neutral-200 bg-neutral-50 p-3">
                                <p className="text-sm text-neutral-600 leading-snug">
                                    <strong>Documento interno, por agora.</strong> Fica
                                    {categoryTitle ? <> em <strong>{categoryTitle}</strong></> : null}
                                    {' '}como carregado pela equipa; neste tipo de financiamento ainda não há pedido de
                                    documentos ao cliente, por isso ele não o vê.
                                </p>
                            </div>
                        ) : docsApproved ? (
                            // After the approval the client's page is locked to the
                            // "Documentação validada" banner — promising he can open
                            // or remove the file would be false.
                            <div className="mb-4 rounded-lg border border-neutral-200 bg-neutral-50 p-3">
                                <p className="text-sm text-neutral-700 leading-snug">
                                    <strong>A documentação já foi aprovada</strong> e a página do cliente está fechada
                                    — ele não volta a ver este link. O ficheiro fica
                                    {categoryTitle ? <> em <strong>{categoryTitle}</strong></> : null}
                                    {' '}como carregado pela equipa, sem reabrir a validação.
                                </p>
                            </div>
                        ) : (
                            <div className="mb-4 rounded-lg border border-warning/30 bg-warning-light p-3">
                                <p className="text-sm text-neutral-900 leading-snug">
                                    {/* View-only for the client: a staff upload arrives
                                        implicitly validated, so his page never offers to
                                        remove it (deleteUpload refuses it server-side). */}
                                    <strong>O cliente vai ver este documento.</strong> Esta categoria está sincronizada
                                    com o link que ele recebeu por email: o ficheiro aparece
                                    {categoryTitle ? <> em <strong>{categoryTitle}</strong></> : null}
                                    {' '}com o nome que tem agora. Ele pode abri-lo, mas não removê-lo — carregado
                                    pela equipa, fica desde já validado.
                                </p>
                            </div>
                        )}

                        {shownPending.kind === 'identity' ? (
                            <fieldset>
                                <legend className="text-sm text-neutral-700 mb-3">
                                    A que parte do documento corresponde <strong>{shownPending.files[0]?.name}</strong>?
                                </legend>
                                <div className="space-y-2 mb-4">
                                    {identitySides.map((s) => (
                                        <label key={s.side} className="flex items-center gap-2 text-sm text-neutral-800 cursor-pointer">
                                            <input
                                                type="radio"
                                                name="identity-side"
                                                checked={pendingSide === s.side}
                                                onChange={() => setPendingSide(s.side)}
                                                className="accent-accent"
                                            />
                                            <span>{s.label}</span>
                                            {identity.sides[s.side] && (
                                                <span className="text-xs text-warning">— já existe “{identity.sides[s.side]}”, será substituído</span>
                                            )}
                                        </label>
                                    ))}
                                </div>
                            </fieldset>
                        ) : (
                            existingCount > 0 ? (
                                <p className="text-sm text-neutral-700 mb-4">
                                    Esta categoria já tem <strong>{existingCount}</strong> documento{existingCount === 1 ? '' : 's'}.
                                    {' '}Ao continuar, {shownPending.files.length === 1 ? 'o ficheiro é acrescentado' : 'os ficheiros são acrescentados'} aos que já lá estão — nada é substituído.
                                </p>
                            ) : (
                                <p className="text-sm text-neutral-700 mb-4">
                                    {/* A staff upload never enters validation — it is
                                        filed as a team upload in every phase. */}
                                    {shownPending.files.length === 1 ? 'O ficheiro fica' : 'Os ficheiros ficam'} nesta categoria
                                    como carregado{shownPending.files.length === 1 ? '' : 's'} pela equipa —
                                    {docsApproved
                                        ? ' a validação já está concluída.'
                                        : ' não precisa de validação.'}
                                </p>
                            )
                        )}

                        <div className="flex flex-wrap justify-end gap-2">
                            <Button variant="secondary" type="button" onClick={() => setPending(null)} disabled={uploading}>
                                Cancelar
                            </Button>
                            <Button variant="dark"
                                type="button"
                                onClick={() => doUpload(shownPending.files, shownPending.kind === 'identity' ? pendingSide : null)}
                                disabled={!pending || uploading || (shownPending.kind === 'identity' && !pendingSide)}
                            >
                                {uploading
                                    ? <><FaSpinner className="animate-spin" /> A carregar…</>
                                    : (shownPending.kind !== 'identity' && existingCount > 0 ? 'Acrescentar' : 'Carregar')}
                            </Button>
                        </div>
                    </div>
                )}
            </Modal>

            <DeleteConfirmationDialog
                isOpen={!!deleteTarget}
                onClose={() => !deleting && setDeleteTarget(null)}
                onConfirm={confirmDeleteExisting}
                title="Eliminar documento"
                description={deleteDocumentDescription(deleteTarget?.name, {
                    clientVisible: deleteTarget?.clientVisible !== false,
                    // Everything in this card is a staff upload — implicitly
                    // validated, never verdicted — so "Rejeitar Seleção" is not
                    // a path for these files.
                    canReject: false,
                    docsApproved,
                })}
                confirmText="Eliminar mesmo assim"
                loading={deleting}
            />
        </div>
    );
}
