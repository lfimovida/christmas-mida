import { router, useForm } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import { FaInfoCircle } from "react-icons/fa";
import SeoHead from "@/Components/SeoHead";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import Modal from "@/Components/Modal";
import { Button } from "@/Components/ui/button";
import { maybeCompressImage } from "@/lib/compressImage";
import { financingTypeLabel } from "@/lib/financingTypes";
import PortalAutoFetch from "@/Components/PortalRobot/PortalAutoFetch";
import { identityAllCc, identitySlotTargets, uploadsForTarget } from "@/lib/identitySlot";

const MAX_UPLOAD_BYTES = 16 * 1024 * 1024; // 16MB — matches server max:16384 and PHP upload_max_filesize
const SIZE_ERROR_MESSAGE = "O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.";

// "Como obter" guidance for documents the client has to fetch from official
// portals, keyed by the exact required-document title (see the seeder). Add
// entries here to give step-by-step help + links for other documents too.
const DOC_INSTRUCTIONS = {
    // LF-100418 (LF-205) — as Notas do Crédito Pessoal dão o link do formulário
    // do Banco de Portugal e dizem que se entra com as credenciais do Portal
    // das Finanças; o subtítulo («No portal do Banco de Portugal.») não levava
    // o cliente lá. O documento é o mesmo em todos os tipos de financiamento.
    "Mapa de Responsabilidades do Banco de Portugal": {
        links: [{ url: "https://www.bportugal.pt/area-cidadao/formulario/227", label: "Banco de Portugal — Mapa de Responsabilidades" }],
        steps: [
            "Abre o formulário do Mapa de Responsabilidades no site do Banco de Portugal (ligação abaixo).",
            "Entra com as tuas credenciais do Portal das Finanças (NIF + senha de acesso).",
            "Descarrega o mapa em PDF e carrega-o aqui no campo de quem o entrega.",
        ],
    },
    "Declaração de IRS + Nota de Liquidação": {
        links: [{ url: "https://www.portaldasfinancas.gov.pt", label: "Portal das Finanças" }],
        steps: [
            "Entra no Portal das Finanças e autentica-te (NIF + senha de acesso ou Chave Móvel Digital).",
            "Descarrega a última declaração de IRS entregue e a respetiva Nota de Liquidação, em PDF.",
            "Carrega aqui os dois documentos — podes adicionar vários ficheiros no mesmo campo.",
        ],
    },
    "Certidão Predial Negativa – AT": {
        links: [{ url: "https://www.portaldasfinancas.gov.pt", label: "Portal das Finanças" }],
        steps: [
            "Entra no Portal das Finanças e autentica-te (NIF + senha de acesso ou Chave Móvel Digital).",
            "Procura por «Obter Certidões» e pede a certidão de inexistência de prédios (certidão negativa).",
            "Descarrega o PDF e carrega-o aqui no campo de quem o entrega.",
        ],
    },
    "Certidão de Não Dívida – AT e Segurança Social": {
        links: [
            { url: "https://www.portaldasfinancas.gov.pt", label: "Portal das Finanças" },
            { url: "https://www.seg-social.pt", label: "Segurança Social Direta" },
        ],
        steps: [
            "Nas Finanças: autentica-te e pede a «Certidão de Dívida e Não Dívida à Autoridade Tributária». Descarrega o PDF.",
            "Na Segurança Social Direta: autentica-te e pede a «Declaração de Situação Contributiva». Descarrega o PDF.",
            "Carrega aqui os dois documentos — podes adicionar vários ficheiros no mesmo campo.",
        ],
    },
    "Certidão de Domicílio Fiscal – AT": {
        links: [{ url: "https://www.portaldasfinancas.gov.pt", label: "Portal das Finanças" }],
        steps: [
            "Entra no Portal das Finanças e autentica-te (NIF + senha de acesso ou Chave Móvel Digital).",
            "Procura por «Comprovativo de Morada Fiscal» / domicílio fiscal e gera o comprovativo.",
            "Descarrega o PDF e carrega-o aqui no campo de quem o entrega.",
        ],
    },
};

function DocumentUploadSlot({ token, requiredDocId, holderId, holderLabel, holderName, uploaded = [], onFile, disabled, ccSide = null, sideLabel = null, singleFile = false, showRejections = false }) {
    const fileInputRef = useRef(null);
    const [isUploading, setIsUploading] = useState(false);
    const [removingId, setRemovingId] = useState(null);
    const [confirmId, setConfirmId] = useState(null);
    const [errorMessage, setErrorMessage] = useState(null);

    // A slot can hold several files — upload each selected file in turn.
    // Images are compressed client-side (large phone photos shrink from ~8MB
    // to ~1MB JPEG); non-images are size-checked against the same 16MB cap
    // the server enforces, so the user gets a fast, clear error instead of a
    // 422 after the bytes are already on the wire.
    const uploadFiles = async (fileList) => {
        const files = Array.from(fileList || []);
        if (!files.length || disabled) return;
        setErrorMessage(null);
        setIsUploading(true);
        for (const original of files) {
            let file = original;

            if (file.type.startsWith("image/")) {
                try {
                    file = await maybeCompressImage(file);
                } catch (err) {
                    if (err?.imageTooLarge) {
                        setErrorMessage(SIZE_ERROR_MESSAGE);
                        continue;
                    }
                    // Other compression errors fall through — maybeCompressImage
                    // already returns the original file in that case.
                }
            } else if (file.size > MAX_UPLOAD_BYTES) {
                setErrorMessage(SIZE_ERROR_MESSAGE);
                continue;
            }

            await new Promise((resolve) => {
                const formData = new FormData();
                formData.append("required_document_id", requiredDocId);
                if (holderId) formData.append("account_holder_id", holderId);
                if (ccSide) formData.append("cc_side", ccSide);
                formData.append("file", file);
                router.post(route("public.docs.upload", { token }), formData, {
                    forceFormData: true,
                    preserveScroll: true,
                    onError: (errors) => setErrorMessage(errors?.file || "Falha ao enviar."),
                    onFinish: resolve,
                });
            });
        }
        setIsUploading(false);
        if (fileInputRef.current) fileInputRef.current.value = "";
    };

    const removeFile = (documentId) => {
        if (disabled) return;
        setErrorMessage(null);
        setRemovingId(documentId);
        router.delete(route("public.docs.delete", { token }), {
            data: { document_id: documentId },
            preserveScroll: true,
            onError: (errors) => setErrorMessage(errors?.file || "Falha ao remover."),
            onFinish: () => setRemovingId(null),
        });
    };

    return (
        <div className="flex flex-col gap-1 min-w-0">
            {holderLabel && (
                <p className="text-xs text-neutral-600 font-medium">
                    {holderLabel}{holderName ? ` — ${holderName}` : ""}
                </p>
            )}
            {sideLabel && (
                <p className="text-xs font-bold text-neutral-800 uppercase">{sideLabel}</p>
            )}
            {onFile ? (
                <div className="flex items-start gap-2 bg-green-50 border border-green-200 rounded-lg px-3 py-2">
                    <span>✅</span>
                    <div className="text-sm text-green-800">
                        <strong>{onFile.type_label}</strong> — já recebido
                        <p className="text-xs text-green-700 mt-0.5">
                            Já entregaste este documento ao teu consultor no início do processo. Não precisas de o enviar novamente.
                        </p>
                    </div>
                </div>
            ) : (
                <div className="flex flex-col gap-2">
                    {uploaded.map((f) => {
                    // A file the team sent back: it is the one the client has to
                    // replace, so it says so on the file itself, with the reason,
                    // instead of leaving him to match the note at the top of the
                    // page against the list by hand. Only while the devolution is
                    // open — after he re-submits, the page is no longer a
                    // correction screen.
                    const rejected = showRejections && f.review_status === 'rejected';
                    const tone = rejected
                        ? 'bg-red-50 border-red-300'
                        : (f.submitted === false ? 'bg-amber-50 border-amber-200' : 'bg-green-50 border-green-200');

                    // Once the credit team has approved a file, the client can no
                    // longer delete it (deleteUpload refuses too) — it is a hard
                    // delete that would take a finished verdict with it and tell
                    // nobody. The wording stays neutral on purpose: the verdict is
                    // not final until the cycle is closed, and a document approved
                    // today can still be sent back before that, so telling the
                    // client "aprovado" would be announcing a decision that can
                    // change — and the process notifies him once, at the end.
                    // Files the team filed through "Outros Documentos" are locked
                    // the same way: the client emailed them to the GC in the first
                    // place, so they arrive implicitly validated — removing one
                    // here would silently undo the team's work (deleteUpload
                    // refuses them server-side too).
                    const lockedByTeam = f.review_status === 'approved' || f.staff_upload;

                    // Rejected files put the actions on their own row: these
                    // slots sit in a two-column grid, and "Remover e enviar
                    // outro" next to the name squeezed the file name down to
                    // "compro…" — exactly the thing the client needs to read to
                    // know which file is being talked about.
                    const actions = confirmId === f.id ? (
                        <>
                            <span className="text-xs text-neutral-700 whitespace-nowrap">Remover? É permanente.</span>
                            <button
                                type="button"
                                onClick={() => { setConfirmId(null); removeFile(f.id); }}
                                className="text-xs font-bold text-red-600 hover:text-red-700 whitespace-nowrap"
                            >
                                Sim
                            </button>
                            <button
                                type="button"
                                onClick={() => setConfirmId(null)}
                                className="text-xs text-neutral-600 hover:text-neutral-800 whitespace-nowrap"
                            >
                                Não
                            </button>
                        </>
                    ) : (
                        <>
                            {f.view_url && (
                                <a
                                    href={f.view_url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="text-xs font-semibold text-brand-linkedin hover:underline whitespace-nowrap"
                                    title="Abrir numa nova aba"
                                >
                                    👁 Ver
                                </a>
                            )}
                            {!disabled && !lockedByTeam && (
                                <button
                                    type="button"
                                    // A rejected file skips the confirmation: removing it
                                    // is precisely what the devolution asked the client to
                                    // do, so "Remover? É permanente." second-guesses an
                                    // instruction we gave him one line above. The step
                                    // stays for every other file — those the client is
                                    // deleting on his own initiative, where the team has
                                    // not decided anything yet and the delete is a hard one.
                                    onClick={() => (rejected ? removeFile(f.id) : setConfirmId(f.id))}
                                    className={`whitespace-nowrap disabled:opacity-50 ${
                                        rejected
                                            ? 'rounded-full bg-red-600 px-2 py-1 text-xs font-bold text-white hover:bg-red-700'
                                            : 'text-xs text-red-600 hover:text-red-700'
                                    }`}
                                    disabled={removingId === f.id}
                                    title={rejected ? 'Remove este ficheiro e carrega o novo por baixo' : 'Remover documento'}
                                >
                                    {removingId === f.id ? "A remover…" : (rejected ? "Remover e enviar outro" : "✕ Remover")}
                                </button>
                            )}
                        </>
                    );

                    return (
                        <div key={f.id} className={`flex flex-col gap-1 border rounded-lg px-3 py-2 ${tone}`}>
                            <div className="flex items-center justify-between gap-2">
                                <div className="flex items-center gap-2 min-w-0">
                                    <span>{rejected ? '⚠️' : (f.submitted === false ? '🕒' : '✅')}</span>
                                    <span className={`text-sm truncate ${rejected ? 'text-red-800 font-semibold' : (f.submitted === false ? 'text-amber-800' : 'text-green-800')}`} title={f.name}>
                                        {f.name}
                                        {f.is_identity && !rejected && <span className="ml-1 text-xs text-green-700">· do início do processo</span>}
                                        {f.submitted === false && !rejected && <span className="ml-1 text-xs font-semibold">· por submeter</span>}
                                    </span>
                                </div>
                                {!rejected && (
                                    <div className="flex items-center gap-3 flex-shrink-0">{actions}</div>
                                )}
                            </div>
                            {/* LF-1560: on its own line, so a truncated file name never hides it */}
                            {f.origin_label && !rejected && (
                                <p className="text-xs text-green-700 leading-snug">{f.origin_label}</p>
                            )}

                            {/* Kept to one line: with every file approved this note
                                repeats down the whole page. A single-file slot (the
                                two sides of the CC) hides "+ Adicionar mais" once it
                                holds a file, so pointing there would be a dead end —
                                those say to talk to the consultant instead. */}
                            {lockedByTeam && !disabled && (
                                <p className="text-xs text-green-700 leading-snug">
                                    {f.staff_upload && f.review_status !== 'approved'
                                        ? 'Adicionado pela nossa equipa — não pode ser removido.'
                                        : 'Em análise pela nossa equipa — já não pode ser removido.'}
                                    {singleFile
                                        ? ' Para o substituir, fala com o teu consultor.'
                                        : ' Podes enviar outra versão em «+ Adicionar mais».'}
                                </p>
                            )}

                            {rejected && (
                                <>
                                    <p className="text-xs font-bold text-red-800 uppercase tracking-wide">A corrigir</p>
                                    {f.review_note && (
                                        <p className="text-xs text-red-800 leading-snug">{f.review_note}</p>
                                    )}
                                    <div className="flex items-center justify-end gap-3 flex-wrap mt-1">{actions}</div>
                                </>
                            )}
                        </div>
                    );
                    })}

                    {/* Single-file slots (CC frente/verso) only need one upload —
                        hide the upload button once a file is there. */}
                    {(!disabled && !(singleFile && uploaded.length >= 1)) ? (
                        <button
                            type="button"
                            onClick={() => fileInputRef.current?.click()}
                            disabled={isUploading}
                            className={`flex items-center justify-center gap-2 rounded-full px-3 py-2 text-xs font-semibold disabled:opacity-50 ${
                                uploaded.length
                                    ? "border-2 border-dashed border-neutral-200 text-neutral-700 hover:border-accent hover:text-accent-ink"
                                    : "bg-accent text-accent-foreground hover:opacity-90"
                            }`}
                        >
                            {isUploading ? "A enviar…" : uploaded.length ? "+ Adicionar mais" : (ccSide === 'front' ? "Carregar frente" : ccSide === 'back' ? "Carregar verso" : "Carregar")}
                        </button>
                    ) : (
                        disabled && uploaded.length === 0 && (
                            <div className="bg-white border-2 border-dashed border-neutral-200 rounded-lg px-3 py-2">
                                <span className="text-sm text-neutral-600">Sem ficheiro</span>
                            </div>
                        )
                    )}
                </div>
            )}
            <input
                ref={fileInputRef}
                type="file"
                multiple
                accept=".pdf,.jpg,.jpeg,.png"
                onChange={(e) => uploadFiles(e.target.files)}
                className="hidden"
            />
            {errorMessage && <p className="text-xs text-red-600">{errorMessage}</p>}
        </div>
    );
}

/**
 * LF-1460 — a secção «Imóvel» da página de documentos. Os ficheiros chegam à
 * gestora logo que são carregados (não há validação); «Enviar à gestora» só a
 * avisa de que o cliente terminou.
 */
function PropertyDocumentsSection({ token, propertyRequest }) {
    const [sending, setSending] = useState(false);
    const [error, setError] = useState(null);
    const slots = propertyRequest.slots || [];
    const canUpload = !!propertyRequest.canUpload;
    const required = slots.filter((s) => s.is_required);
    const requiredFilled = required.filter((s) => (s.uploaded || []).length > 0).length;
    const anyFile = slots.some((s) => (s.uploaded || []).length > 0);

    const send = () => {
        if (sending || !anyFile) return;
        setSending(true);
        setError(null);
        router.post(route("public.docs.property-submit", { token }), {}, {
            preserveScroll: true,
            onError: (errors) => setError(errors?.property_submit || "Não foi possível enviar. Tenta novamente."),
            onFinish: () => setSending(false),
        });
    };

    return (
        <section id="imovel" className="min-w-0 scroll-mt-4 border-2 border-accent rounded-2xl p-3 sm:p-6 my-8">
            <div className="text-center mb-5">
                <div className="inline-block bg-accent rounded-full px-6 py-2">
                    <h3 className="text-black font-black text-lg sm:text-xl">Imóvel</h3>
                </div>
                <p className="text-neutral-800 mt-3 text-sm sm:text-base">
                    {propertyRequest.bankName
                        ? <>Para o <strong>{propertyRequest.bankName}</strong> pedir a avaliação do imóvel, envia-nos os documentos abaixo.</>
                        : <>Para o banco pedir a avaliação do imóvel, envia-nos os documentos abaixo.</>}
                    {' '}<span className="text-sm text-neutral-600">({requiredFilled} de {required.length} obrigatórios carregados)</span>
                </p>
                {propertyRequest.submittedAtFormatted && (
                    <p className="text-sm text-green-700 mt-2">
                        ✅ Avisaste a tua gestora em <strong>{propertyRequest.submittedAtFormatted}</strong>. Se faltar algum, podes acrescentá-lo aqui.
                    </p>
                )}
                {!canUpload && propertyRequest.refusal && (
                    <p className="text-sm text-neutral-700 mt-2">{propertyRequest.refusal}</p>
                )}
            </div>

            {/* minmax(0,1fr) + min-w-0: um nome de ficheiro comprido não pode
                alargar o cartão para fora da secção (revisão B, 400px). */}
            <div className="grid grid-cols-[minmax(0,1fr)] gap-4">
                {slots.map((slot, i) => (
                    <div key={slot.id} className="min-w-0 bg-white border border-neutral-100 rounded-2xl p-3 sm:p-4 shadow-sm">
                        <div className="flex items-start gap-4">
                            <div className="text-accent-ink font-black text-3xl leading-none flex-shrink-0">{i + 1}</div>
                            <div className="flex-1 min-w-0">
                                <h4 className="font-bold text-black text-base">
                                    {slot.title}
                                    {!slot.is_required && <span className="ml-2 align-middle text-xs font-semibold text-neutral-600">(opcional)</span>}
                                </h4>
                                {slot.subtitle && <p className="text-sm text-neutral-700 mt-1">{slot.subtitle}</p>}
                                <div className="mt-3">
                                    <DocumentUploadSlot
                                        token={token}
                                        requiredDocId={slot.id}
                                        uploaded={slot.uploaded || []}
                                        disabled={!canUpload}
                                    />
                                </div>
                            </div>
                        </div>
                    </div>
                ))}
            </div>

            {canUpload && (
                <div className="flex flex-col items-center gap-2 mt-6">
                    <button
                        type="button"
                        onClick={send}
                        disabled={!anyFile || sending}
                        className={`px-8 py-3 rounded-full text-sm font-bold transition-colors ${anyFile && !sending ? 'bg-accent text-black hover:bg-accent-hover' : 'bg-neutral-100 text-neutral-600 cursor-not-allowed'}`}
                    >
                        {sending ? 'A enviar…' : 'Enviar à gestora'}
                    </button>
                    <p className="text-xs text-neutral-600 max-w-md text-center">
                        Os ficheiros ficam guardados assim que os carregas. Quando terminares, avisa a tua gestora.
                    </p>
                    {error && <p role="alert" className="text-sm text-red-600 font-semibold">{error}</p>}
                </div>
            )}
        </section>
    );
}

export default function DocumentsRequest({
    token,
    financingType,
    awaitingRgpd = false,
    awaitingRgpdHolders = [],
    isSubmitted,
    isApproved,
    analysisClosed = false,
    rejectionPending,
    canSubmit,
    hasPending,
    ccMissing,
    submittedAtFormatted,
    approvedAtFormatted,
    advancedByTeam = false,
    rejectionNote,
    rejectedAtFormatted,
    firstHolder,
    hasSecondHolder,
    holderCount = 1,
    holderNouns = { one: 'titular', many: 'titulares' },
    requiredDocuments,
    propertyRequest = null,
    // LF-1560 (fatia 2) — «Obter automaticamente» (null = a página de sempre).
    portalRobot = null,
    // LF-100551: o processo foi concluído — o servidor não manda nada do
    // processo (nem titulares, nem documentos) e a página diz só isso.
    linkUnavailable = false,
}) {
    // Optional documents (is_required === false) don't count towards the required
    // progress nor trigger the "missing documents" warning — they can still be
    // uploaded, they just never block the submission.
    const requiredOnly = (requiredDocuments || []).filter((req) => req.is_required !== false);
    const totalSlots = requiredOnly.reduce((acc, req) => acc + (req.slots?.length || 0), 0);
    const filledSlots = requiredOnly.reduce(
        (acc, req) => acc + (req.slots?.filter(s => (s.uploaded?.length || 0) > 0 || s.on_file).length || 0),
        0
    );
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [showConfirm, setShowConfirm] = useState(false);
    const [showInfo, setShowInfo] = useState(false);
    // Recusa do servidor ao submeter (ex.: pedido já encerrado): sem isto o botão
    // parava de rodar e o cliente não via nada (LF-100470).
    const [submitError, setSubmitError] = useState(null);
    const missingSlots = Math.max(0, totalSlots - filledSlots);

    const postSubmit = () => {
        setShowConfirm(false);
        if (!canSubmit || isSubmitting) return;
        setIsSubmitting(true);
        setSubmitError(null);
        router.post(route('public.docs.submit', { token }), {}, {
            preserveScroll: true,
            onError: (errors) => setSubmitError(errors?.submit || 'Não foi possível submeter os documentos. Tenta novamente.'),
            onFinish: () => setIsSubmitting(false),
        });
    };
    const submitDocuments = () => {
        if (!canSubmit || isSubmitting) return;
        // Partial submission is allowed — warn before submitting an incomplete set.
        if (missingSlots > 0) {
            setShowConfirm(true);
            return;
        }
        postSubmit();
    };

    // Lifecycle: the link stays editable until the staff approves. Partial
    // submissions don't lock it — the client can keep adding documents and
    // re-submit. Only approval makes the page final (read-only).
    //
    // A titular without RGPD also freezes it: we may not process his documents
    // before he consents, and the backend refuses uploads and submissions
    // while that is true, so the page must not offer them.
    // LF-1460 (revisão A do #535): com o processo para lá da fase documental a
    // secção da análise é só de leitura — o servidor recusa upload e submissão.
    const inEditMode = !isApproved && !awaitingRgpd && !analysisClosed;

    // Revisão B do #535: depois da análise, quem chega aqui vem pelos documentos
    // do imóvel — a página abre nessa secção e a análise fica numa linha.
    const focusProperty = !!propertyRequest && !awaitingRgpd && (isApproved || analysisClosed);
    useEffect(() => {
        if (!focusProperty) return;
        try {
            document.getElementById('imovel')?.scrollIntoView({ block: 'start' });
        } catch (e) { /* sem scroll, a página continua utilizável */ }
    }, [focusProperty]);

    // "Maria Santos" / "Maria Santos e João Silva"
    const awaitingNames = (awaitingRgpdHolders || []).length > 1
        ? `${awaitingRgpdHolders.slice(0, -1).join(', ')} e ${awaitingRgpdHolders[awaitingRgpdHolders.length - 1]}`
        : (awaitingRgpdHolders || [])[0];

    // Um só rodapé partilhado (variante credit) para as duas formas da página.
    const footer = <GuestFooter variant="credit" />;

    if (linkUnavailable) {
        return (
            <div className="min-h-screen bg-neutral-100 flex flex-col font-sans">
                <SeoHead title="Documentos necessários" noindex />
                <div className="flex-1 w-full px-4 py-8 sm:py-12">
                    <div className="mx-auto w-full max-w-xl rounded-2xl bg-white shadow-[0_12px_40px_rgba(0,0,0,0.08)] px-5 sm:px-10 py-8 sm:py-10">
                        <div className="mb-5">
                            <ApplicationLogo className="h-10" />
                        </div>
                        <h1 className="text-black font-black text-lg sm:text-2xl">Este link já não está disponível</h1>
                        <p className="mt-4 text-sm text-neutral-700">
                            O processo a que este link diz respeito já foi concluído, pelo que os documentos deixaram
                            de estar acessíveis por esta via. Para qualquer esclarecimento, contacte a sua Gestora de
                            Crédito.
                        </p>
                    </div>
                </div>
                {footer}
            </div>
        );
    }

    return (
        <div className="min-h-screen bg-neutral-100 flex flex-col font-sans">
            <SeoHead title="Documentos necessários" noindex />

            <div className="flex-1 w-full px-4 py-8 sm:py-12">
                <div className="mx-auto w-full max-w-4xl rounded-2xl bg-white shadow-[0_12px_40px_rgba(0,0,0,0.08)] px-6 sm:px-12 py-10 sm:py-12">
                    {/* Header web — logo + tipo + título + pill */}
                    <div className="text-center">
                        <div className="flex justify-center mb-6">
                            <ApplicationLogo className="h-12" />
                        </div>
                        {financingType && (
                            <p className="text-sm font-black">
                                <span className="text-accent-ink">#</span><span className="text-black">{financingTypeLabel(financingType)}</span>
                            </p>
                        )}
                        <h1 className="text-black font-black text-2xl sm:text-3xl mt-2">
                            Documentos necessários para
                        </h1>
                        <div className="inline-block bg-accent rounded-full px-8 py-3 mt-3">
                            <h2 className="text-black font-black text-xl sm:text-2xl">
                                {focusProperty ? 'Avaliação do Imóvel' : 'Análise de Crédito'}
                            </h2>
                        </div>
                    </div>

                    <main className="w-full mt-8 sm:mt-10">
                {/* Returned documentation — first thing a returning client sees, so
                    they know right away what to fix. Disappears once he submits
                    again: telling him to correct what he has just sent reads as if
                    the submission had not gone through. */}
                {inEditMode && rejectionPending && rejectionNote && (
                    <div className="bg-orange-50 border-l-4 border-orange-500 rounded-lg p-4 mb-5">
                        <p className="text-sm font-bold text-orange-900">
                            ⚠️ A nossa equipa devolveu a tua documentação
                            {rejectedAtFormatted && <span className="font-normal text-xs text-orange-800"> — {rejectedAtFormatted}</span>}
                        </p>
                        <p className="text-sm text-orange-900 whitespace-pre-line leading-relaxed mt-1">
                            {rejectionNote}
                        </p>
                        <p className="text-sm text-orange-900 mt-2">
                            Corrige o que está indicado e volta a clicar em <strong>Submeter documentos</strong>.
                        </p>
                    </div>
                )}

                {/* Sensitive-link warning — token in the URL is the only access
                    control on this page, so the client needs to know up-front
                    that sharing the link == sharing access to their personal
                    documents. Visible regardless of state (edit / submitted /
                    approved) because the link stays valid in all of them. */}
                <div className="bg-red-50 border-l-4 border-red-500 rounded-lg p-3 mb-4 flex items-start gap-2">
                    <span className="text-lg leading-none">🔒</span>
                    <p className="text-sm text-red-900">
                        <strong>Este link é pessoal e intransmissível.</strong> Contém os teus documentos e dados pessoais — não o partilhes com ninguém. Se achas que foi exposto, avisa de imediato o teu consultor.
                    </p>
                </div>

                {/* Greeting — short version when not in edit mode (submitted/approved),
                    full intro asking for documents only while the client can still upload. */}
                {inEditMode ? (
                    <div className="text-center mb-6">
                        <h3 className="text-xl sm:text-2xl font-bold text-black">
                            Olá{firstHolder?.name ? `, ${firstHolder.name}` : ''}!
                        </h3>
                        <p className="text-neutral-800 mt-1">
                            Para avançarmos com a análise do teu financiamento, envia os documentos abaixo.
                        </p>
                    </div>
                ) : (
                    firstHolder?.name && (
                        <h3 className="text-xl sm:text-2xl font-bold text-black text-center mb-6">
                            Olá, {firstHolder.name}!
                        </h3>
                    )
                )}

                {/* Waiting on a titular's RGPD — the page accepts nothing until
                    then, so say so plainly instead of showing dead buttons.
                    Sits above the approved banner because it can only happen
                    on a process that is NOT approved. */}
                {awaitingRgpd && (
                    <div className="bg-blue-50 border border-blue-200 rounded-2xl p-8 text-center my-8">
                        <p className="text-3xl mb-4">✍️</p>
                        <h3 className="text-xl font-bold text-blue-800 mb-2">
                            Falta a autorização de tratamento de dados
                        </h3>
                        <p className="text-blue-700 leading-relaxed">
                            {awaitingNames ? (
                                <>Estamos à espera que <strong>{awaitingNames}</strong> assine a autorização de tratamento de dados (RGPD), enviada por email.</>
                            ) : (
                                <>Estamos à espera que todos os {holderNouns.many} assinem a autorização de tratamento de dados (RGPD), enviada por email.</>
                            )}
                            {' '}Só depois disso podemos receber e tratar os documentos.
                        </p>
                        <p className="text-blue-700 text-sm mt-3">
                            Os documentos que já nos enviaste estão guardados — não precisas de os voltar a carregar.
                        </p>
                    </div>
                )}

                {/* LF-1460: análise fechada — numa linha quando a página é do imóvel. */}
                {focusProperty && (
                    <p className="text-sm text-green-800 bg-green-50 border border-green-200 rounded-2xl px-4 py-2 my-4 text-center">
                        ✅ {isApproved
                            ? <>Documentação da análise validada{approvedAtFormatted ? <> em <strong>{approvedAtFormatted}</strong></> : null}.</>
                            : <>A fase de documentos da análise já terminou.</>}
                    </p>
                )}

                {/* Fase documental terminada pela etapa, sem pedido do imóvel. */}
                {!focusProperty && analysisClosed && !isApproved && !awaitingRgpd && (
                    <div className="bg-blue-50 border border-blue-200 rounded-2xl p-8 text-center my-8">
                        <p className="text-3xl mb-4">📁</p>
                        <h3 className="text-xl font-bold text-blue-800 mb-2">A fase de documentos terminou</h3>
                        <p className="text-blue-700">
                            O teu processo já seguiu para a fase seguinte. Se precisares de enviar mais algum documento, fala com a tua gestora.
                        </p>
                    </div>
                )}

                {/* Approved — terminal positive state */}
                {isApproved && !focusProperty && (
                    <div className="bg-green-50 border border-green-200 rounded-2xl p-8 text-center my-8">
                        <p className="text-3xl mb-4">✅</p>
                        <h3 className="text-xl font-bold text-green-800 mb-2">
                            Documentação validada
                        </h3>
                        <p className="text-green-700">
                            {advancedByTeam
                                ? <>A nossa equipa validou a tua documentação em</>
                                : <>A nossa equipa validou a documentação que submeteste em</>}
                            {' '}<strong>{approvedAtFormatted}</strong>. O teu processo está em análise.
                        </p>
                    </div>
                )}

                {/* Submitted but still open — partial submission keeps the link
                    editable, so this is a non-terminal banner above the upload
                    list (not a read-only end state). Turns amber when the client
                    has uploaded documents that haven't been submitted yet. */}
                {!isApproved && !awaitingRgpd && !analysisClosed && isSubmitted && (
                    <div className={`rounded-2xl p-6 text-center my-6 border ${hasPending ? 'bg-amber-50 border-amber-200' : 'bg-blue-50 border-blue-200'}`}>
                        <p className="text-2xl mb-2">{hasPending ? '🕒' : '✅'}</p>
                        <h3 className={`text-lg font-bold mb-1 ${hasPending ? 'text-amber-900' : 'text-blue-800'}`}>
                            {hasPending ? 'Tens documentos por submeter' : 'Recebido — a nossa equipa já pode começar a analisar'}
                        </h3>
                        <p className={`text-sm leading-relaxed ${hasPending ? 'text-amber-900' : 'text-blue-700'}`}>
                            {hasPending ? (
                                <>Carregaste documentos que ainda <strong>não foram enviados</strong> à nossa equipa. Clica em <strong>«Submeter novos documentos»</strong> em baixo para os enviares.</>
                            ) : (
                                <>Enviámos os teus documentos à equipa em <strong>{submittedAtFormatted}</strong>.{' '}
                                {missingSlots > 0 ? (
                                    <>Ainda podes <strong>adicionar os restantes</strong> abaixo e submetê-los quando quiseres.</>
                                ) : (
                                    // Don't promise "corrigir": an approved document can no
                                    // longer be removed — adding is what stays possible in
                                    // every state until the documentation is approved.
                                    <>Já entregaste tudo. Se precisares, ainda podes acrescentar documentos até à validação.</>
                                )}</>
                            )}
                        </p>
                    </div>
                )}

                {/* LF-1560 (fatia 2) — obter das Finanças / SS: o cliente entra no
                    portal real e o robô traz os documentos já submetidos.
                    LF-100687: always above the document lists, also in the
                    property phase (it used to sit below the «Imóvel» section). */}
                {portalRobot && !awaitingRgpd && (
                    <PortalAutoFetch token={token} portalRobot={portalRobot} />
                )}

                {/* LF-1460 — secção «Imóvel»: os documentos que o banco precisa
                    para a avaliação. Outro pedido, com as suas guardas: continua
                    aberta depois de a documentação da análise estar validada. */}
                {propertyRequest && !awaitingRgpd && (
                    <PropertyDocumentsSection token={token} propertyRequest={propertyRequest} />
                )}

                {/* Edit mode: shown when nothing is submitted (incl. after a rejection) */}
                {inEditMode && (
                    <>
                        {/* Secondary tips moved behind an info link to keep the page
                            focused on the upload — see the showInfo modal below. */}
                        <div className="text-center mb-6">
                            <button
                                type="button"
                                onClick={() => setShowInfo(true)}
                                className="inline-flex items-center gap-1.5 text-sm font-semibold text-neutral-700 hover:text-accent-ink transition-colors"
                            >
                                <FaInfoCircle size={15} /> Dicas e informações
                            </button>
                        </div>

                        <p className="text-center text-neutral-800 mb-6">
                            Reúne os documentos abaixo para iniciarmos as simulações.
                            {' '}<span className="text-sm text-neutral-600">
                                ({filledSlots} de {totalSlots} carregados)
                            </span>
                        </p>

                        {/* minmax(0,1fr) + min-w-0, as in the property section: a long file
                            name (or «· obtido automaticamente do portal») truncates instead of
                            widening the page past a phone's screen. */}
                        <div className="grid grid-cols-[minmax(0,1fr)] gap-4 sm:gap-6 mb-10">
                            {(requiredDocuments || []).map((req) => (
                                <div key={req.id} className="min-w-0 bg-white border border-neutral-100 rounded-2xl p-4 sm:p-6 shadow-sm">
                                    <div className="flex items-start gap-4">
                                        <div className="text-accent-ink font-black text-4xl leading-none flex-shrink-0">
                                            {req.order}
                                        </div>
                                        <div className="flex-1 min-w-0">
                                            <h4 className="font-bold text-black text-base sm:text-lg">
                                                {req.title}
                                                {req.is_required === false && (
                                                    <span className="ml-2 align-middle text-xs font-semibold text-neutral-600">(opcional)</span>
                                                )}
                                            </h4>
                                            {req.subtitle && (
                                                <p className="text-sm text-neutral-700 mt-1">{req.subtitle}</p>
                                            )}
                                            {/* LF-1792 — o formulário que a gestora anexou: descarregar,
                                                assinar e carregar aqui mesmo. */}
                                            {req.template_url && (
                                                <div className="mt-2 flex flex-wrap items-center gap-2">
                                                    <a
                                                        href={req.template_url}
                                                        className="inline-flex items-center gap-1 rounded-full bg-neutral-900 px-4 py-2 text-xs font-semibold text-white hover:bg-neutral-800"
                                                        title={req.template_name || undefined}
                                                    >
                                                        ⬇ Descarregar formulário
                                                    </a>
                                                    <span className="text-xs text-neutral-700">Assina-o e carrega-o aqui, neste pedido.</span>
                                                </div>
                                            )}
                                            {DOC_INSTRUCTIONS[req.title] && (
                                                <details className="mt-2 group">
                                                    <summary className="cursor-pointer text-sm font-semibold text-accent-ink hover:underline list-none flex items-center gap-1 select-none">
                                                        <span className="transition-transform group-open:rotate-90">▸</span>
                                                        Como obter este documento
                                                    </summary>
                                                    <div className="mt-2 text-sm text-neutral-800">
                                                        <ol className="list-decimal list-inside space-y-1">
                                                            {DOC_INSTRUCTIONS[req.title].steps.map((step, i) => (
                                                                <li key={i}>{step}</li>
                                                            ))}
                                                        </ol>
                                                        <div className="flex flex-wrap gap-2 mt-3">
                                                            {DOC_INSTRUCTIONS[req.title].links.map((link, i) => (
                                                                <a
                                                                    key={i}
                                                                    href={link.url}
                                                                    target="_blank"
                                                                    rel="noopener noreferrer"
                                                                    className="inline-flex items-center gap-1 bg-neutral-50 hover:bg-neutral-100 transition-colors rounded-full px-3 py-1.5 text-xs font-semibold text-neutral-900"
                                                                >
                                                                    🔗 {link.label}
                                                                </a>
                                                            ))}
                                                        </div>
                                                    </div>
                                                </details>
                                            )}
                                            {/* One column per holder; three or more (a company's
                                                managing partners) get a third column on wide screens. */}
                                            <div className={`grid grid-cols-[minmax(0,1fr)] gap-3 mt-4 ${req.slots.length > 2 ? 'sm:grid-cols-2 lg:grid-cols-3' : 'sm:grid-cols-2'}`}>
                                                {req.slots.map((slot, idx) => (
                                                    req.is_cc ? (
                                                        req.slots.length > 1 ? (
                                                            // Dois titulares: uma COLUNA por titular — 1º à
                                                            // esquerda, 2º à direita, como as secções
                                                            // seguintes (Mapa BdP, Recibos) — com a frente e
                                                            // o verso empilhados dentro da coluna do seu
                                                            // titular (LF-1117). Antes, os quatro alvos
                                                            // corriam em linha e os titulares ficavam
                                                            // empilhados. Em ecrãs estreitos as colunas
                                                            // empilham como as das outras secções.
                                                            <div
                                                                key={`${req.id}-${slot.holder_id || 'shared'}-${idx}`}
                                                                className="flex flex-col gap-3"
                                                            >
                                                                {slot.holder_label && (
                                                                    <p className="text-xs text-neutral-600 font-medium">
                                                                        {slot.holder_label}{slot.holder_name ? ` — ${slot.holder_name}` : ''}
                                                                    </p>
                                                                )}
                                                                {/* LF-1104: frente e verso só para o CC; um passaporte é um alvo único. */}
                                                                {identitySlotTargets(slot).map(({ side, label, singleFile }) => (
                                                                    <DocumentUploadSlot
                                                                        key={`${req.id}-${slot.holder_id || 'shared'}-${idx}-${side || 'single'}`}
                                                                        token={token}
                                                                        requiredDocId={req.id}
                                                                        holderId={slot.holder_id}
                                                                        holderLabel={null}
                                                                        holderName={null}
                                                                        ccSide={side}
                                                                        sideLabel={label}
                                                                        singleFile={singleFile}
                                                                        uploaded={uploadsForTarget(slot.uploaded, side)}
                                                                        onFile={null}
                                                                        disabled={!inEditMode}
                                                                        showRejections={inEditMode && rejectionPending}
                                                                    />
                                                                ))}
                                                            </div>
                                                        ) : (
                                                            // Titular único: frente e verso lado a lado,
                                                            // como sempre — não há segunda coluna a ganhar.
                                                            identitySlotTargets(slot).map(({ side, label, singleFile }) => (
                                                                <DocumentUploadSlot
                                                                    key={`${req.id}-${slot.holder_id || 'shared'}-${idx}-${side || 'single'}`}
                                                                    token={token}
                                                                    requiredDocId={req.id}
                                                                    holderId={slot.holder_id}
                                                                    holderLabel={slot.holder_label}
                                                                    holderName={slot.holder_name}
                                                                    ccSide={side}
                                                                    sideLabel={label}
                                                                    singleFile={singleFile}
                                                                    uploaded={uploadsForTarget(slot.uploaded, side)}
                                                                    onFile={null}
                                                                    disabled={!inEditMode}
                                                                    showRejections={inEditMode && rejectionPending}
                                                                />
                                                            ))
                                                        )
                                                    ) : (
                                                        <DocumentUploadSlot
                                                            key={`${req.id}-${slot.holder_id || 'shared'}-${idx}`}
                                                            token={token}
                                                            requiredDocId={req.id}
                                                            holderId={slot.holder_id}
                                                            holderLabel={slot.holder_label}
                                                            holderName={slot.holder_name}
                                                            uploaded={slot.uploaded || []}
                                                            onFile={slot.on_file}
                                                            disabled={!inEditMode}
                                                            showRejections={inEditMode && rejectionPending}
                                                        />
                                                    )
                                                ))}
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            ))}
                        </div>

                        {/* Submit action — the explicit "we're done" click */}
                        <div className="flex flex-col items-center gap-3 mb-10">
                            <button
                                type="button"
                                onClick={submitDocuments}
                                disabled={!canSubmit || isSubmitting}
                                className={`px-10 py-4 rounded-full text-base font-bold transition-colors ${
                                    canSubmit && !isSubmitting
                                        ? 'bg-accent text-black hover:bg-accent-hover'
                                        : 'bg-neutral-100 text-neutral-600 cursor-not-allowed'
                                }`}
                            >
                                {isSubmitting ? 'A submeter…' : (isSubmitted ? 'Submeter novos documentos' : 'Submeter documentos')}
                            </button>
                            {submitError && (
                                <p role="alert" className="text-sm text-red-600 max-w-md text-center font-semibold">{submitError}</p>
                            )}
                            {ccMissing && (
                                <p className="text-sm text-red-600 max-w-md text-center font-semibold">
                                    {identityAllCc(requiredDocuments) ? (
                                        <>Tens de carregar a <strong>Frente</strong> e o <strong>Verso do Cartão de Cidadão</strong>{hasSecondHolder ? ` de cada ${holderNouns.one}` : ''} para poderes submeter.</>
                                    ) : (
                                        // LF-1104: há titulares com passaporte / título de residência.
                                        <>Tens de carregar o <strong>documento de identificação</strong>{hasSecondHolder ? ` de cada ${holderNouns.one}` : ''} (do Cartão de Cidadão, a frente e o verso) para poderes submeter.</>
                                    )}
                                </p>
                            )}
                            {!ccMissing && !canSubmit && filledSlots === 0 && (
                                <p className="text-sm text-neutral-600">
                                    Carrega pelo menos <strong>1 documento</strong> para poderes submeter.
                                </p>
                            )}
                            {!ccMissing && !canSubmit && filledSlots > 0 && (
                                <p className="text-sm text-neutral-600 max-w-md text-center">
                                    Já enviámos estes documentos à nossa equipa. Para enviar mais, carrega novos documentos acima.
                                </p>
                            )}
                            {canSubmit && missingSlots > 0 && (
                                <p className="text-xs text-neutral-600 max-w-md text-center">
                                    Já podes submeter. Ainda {missingSlots === 1 ? 'falta' : 'faltam'} <strong>{missingSlots}</strong> {missingSlots === 1 ? 'documento' : 'documentos'} — podes {missingSlots === 1 ? 'enviá-lo' : 'enviá-los'} agora ou voltar mais tarde pelo mesmo link.
                                </p>
                            )}
                            {canSubmit && missingSlots === 0 && (
                                <p className="text-xs text-neutral-600 max-w-md text-center">
                                    Confirma que tens os documentos certos antes de submeter — depois do envio, a nossa equipa vai validá-los.
                                </p>
                            )}
                        </div>

                        {/* Help / contacts block */}
                        <div className="text-center text-neutral-800 my-8">
                            <p className="text-sm">
                                Caso tenhas alguma dúvida na obtenção dos documentos,
                                a nossa equipa pode ajudar.
                            </p>
                        </div>

                        <div className="flex flex-col sm:flex-row gap-3 justify-center items-center mb-8">
                            <a
                                href="tel:+351912653866"
                                className="bg-neutral-50 hover:bg-neutral-100 transition-colors rounded-full px-4 py-2 text-sm text-neutral-900"
                            >
                                📞 +351 912 653 866
                            </a>
                            <a
                                href="mailto:financiamento@lfimovida.pt"
                                className="bg-neutral-50 hover:bg-neutral-100 transition-colors rounded-full px-4 py-2 text-sm text-neutral-900"
                            >
                                ✉️ financiamento@lfimovida.pt
                            </a>
                        </div>
                        <div className="flex justify-center mb-10">
                            <a
                                href="https://www.google.com/maps/search/?api=1&query=Rua+João+Pinto+Delgado,+8500-326+Portimão"
                                target="_blank"
                                rel="noopener noreferrer"
                                className="bg-neutral-50 hover:bg-neutral-100 transition-colors rounded-full px-4 py-2 text-sm text-neutral-900 text-center max-w-md"
                            >
                                📍 Rua João Pinto Delgado, Lote 17, 6º 9.D, caixa 609 -
                                Urbanização Encosta do Vau da Rocha, 8500-326 Portimão
                            </a>
                        </div>

                        {/* Closing message */}
                        <div className="bg-neutral-50 rounded-2xl p-6 sm:p-8 text-center">
                            <p className="text-neutral-800 mt-2">
                                Com os melhores cumprimentos,<br />
                                <strong>Equipa L&amp;F</strong>
                            </p>
                        </div>
                    </>
                )}
                    </main>
                </div>
            </div>

            {footer}

            {/* Confirmation before submitting an incomplete set — Modal partilhado
                (LF-100369 B4): Esc e clique fora = «Continuar a carregar», nunca a meio do envio. */}
            <Modal
                show={showConfirm}
                onClose={() => setShowConfirm(false)}
                closeable={!isSubmitting}
                maxWidth="md"
                labelledBy="docs-confirm-title"
                panelClassName="mb-0 p-6 sm:p-8"
            >
                        <p className="text-3xl text-center mb-3" aria-hidden="true">📑</p>
                        <h3 id="docs-confirm-title" className="text-lg font-bold text-neutral-900 text-center mb-2">
                            Ainda {missingSlots === 1 ? 'falta' : 'faltam'} {missingSlots} {missingSlots === 1 ? 'documento' : 'documentos'}
                        </h3>
                        <p className="text-sm text-neutral-700 text-center leading-relaxed">
                            Vais submeter <strong>{filledSlots} de {totalSlots}</strong> documentos. A nossa equipa pode começar a analisar já, e podes voltar pelo mesmo link para enviar os restantes mais tarde.
                        </p>
                        <p className="text-sm text-neutral-700 text-center mt-2">
                            Queres submeter assim?
                        </p>
                        <div className="flex flex-col sm:flex-row gap-3 mt-6">
                            <Button variant="secondary" size="lg" className="flex-1"
                                type="button"
                                onClick={() => setShowConfirm(false)}
                            >
                                Continuar a carregar
                            </Button>
                            <Button variant="primary" size="lg" className="flex-1"
                                type="button"
                                onClick={postSubmit}
                                disabled={isSubmitting}
                            >
                                {isSubmitting ? 'A submeter…' : 'Submeter assim mesmo'}
                            </Button>
                        </div>
            </Modal>

            {/* Secondary tips — opened from the "Dicas e informações" link (Modal partilhado, LF-100369 B4) */}
            <Modal
                show={showInfo}
                onClose={() => setShowInfo(false)}
                maxWidth="md"
                labelledBy="docs-info-title"
                panelClassName="mb-0 p-6 sm:p-8"
            >
                        <h3 id="docs-info-title" className="text-lg font-bold text-neutral-900 text-center mb-4">
                            Dicas para o envio de documentos
                        </h3>
                        <div className="flex flex-col gap-3 text-sm text-neutral-700">
                            <div className="flex items-start gap-2">
                                <span className="leading-none" aria-hidden="true">💾</span>
                                <p>
                                    Os documentos ficam <strong>guardados automaticamente</strong>. Podes fechar e voltar pelo mesmo link, sem perder nada. Não precisas de ter tudo de uma vez — podes <strong>submeter os que já tens</strong> e voltar mais tarde para adicionar o resto.
                                </p>
                            </div>
                            <div className="flex items-start gap-2">
                                <span className="leading-none" aria-hidden="true">📎</span>
                                <p>
                                    Aceitamos <strong>PDF, JPG ou PNG</strong>. Os PDFs têm de ter até <strong>16MB</strong>; as <strong>fotos</strong> (JPG/PNG) são <strong>otimizadas automaticamente</strong>, por isso podes carregá-las direto do telemóvel sem te preocupares com o tamanho.
                                </p>
                            </div>
                            {hasSecondHolder && (
                                <div className="flex items-start gap-2">
                                    <span className="leading-none" aria-hidden="true">⚠️</span>
                                    <p>
                                        Esta proposta tem <strong>{holderCount} {holderNouns.many}</strong> — cada documento tem um espaço para cada {holderNouns.one}. Carrega o de cada um.
                                    </p>
                                </div>
                            )}
                        </div>
                        <Button variant="primary" size="lg" className="w-full mt-6"
                            type="button"
                            onClick={() => setShowInfo(false)}
                        >
                            Entendi
                        </Button>
            </Modal>
        </div>
    );
}
