import { router, useForm } from "@inertiajs/react";
import { useRef, useState } from "react";
import SeoHead from "@/Components/SeoHead";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import { maybeCompressImage } from "@/lib/compressImage";

const MAX_UPLOAD_BYTES = 16 * 1024 * 1024; // 16MB — matches server max:16384 and PHP upload_max_filesize
const SIZE_ERROR_MESSAGE = "O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.";

// "Como obter" guidance for documents the client has to fetch from official
// portals, keyed by the exact required-document title (see the seeder). Add
// entries here to give step-by-step help + links for other documents too.
const DOC_INSTRUCTIONS = {
    "Certidão Predial Negativa – AT": {
        links: [{ url: "https://www.portaldasfinancas.gov.pt", label: "Portal das Finanças" }],
        steps: [
            "Entra no Portal das Finanças e autentica-te (NIF + senha de acesso ou Chave Móvel Digital).",
            "Procura por «Obter Certidões» e pede a certidão de inexistência de prédios (certidão negativa).",
            "Descarrega o PDF e carrega-o aqui no campo do titular.",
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
            "Descarrega o PDF e carrega-o aqui no campo do titular.",
        ],
    },
};

function DocumentUploadSlot({ token, requiredDocId, holderId, holderLabel, holderName, uploaded = [], onFile, disabled }) {
    const fileInputRef = useRef(null);
    const [isUploading, setIsUploading] = useState(false);
    const [removingId, setRemovingId] = useState(null);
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
        <div className="flex flex-col gap-1">
            {holderLabel && (
                <p className="text-xs text-gray-500 font-medium">
                    {holderLabel}{holderName ? ` — ${holderName}` : ""}
                </p>
            )}
            {onFile ? (
                <div className="flex items-start gap-2 bg-green-50 border border-green-200 rounded-md px-3 py-2">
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
                    {uploaded.map((f) => (
                        <div key={f.id} className="flex items-center justify-between gap-2 bg-green-50 border border-green-200 rounded-md px-3 py-2">
                            <div className="flex items-center gap-2 min-w-0">
                                <span>✅</span>
                                <span className="text-sm text-green-800 truncate" title={f.name}>
                                    {f.name}
                                </span>
                            </div>
                            {!disabled && (
                                <button
                                    type="button"
                                    onClick={() => removeFile(f.id)}
                                    className="text-xs text-red-600 hover:text-red-700 whitespace-nowrap disabled:opacity-50"
                                    disabled={removingId === f.id}
                                    title="Remover documento"
                                >
                                    {removingId === f.id ? "A remover…" : "✕ Remover"}
                                </button>
                            )}
                        </div>
                    ))}

                    {!disabled ? (
                        <button
                            type="button"
                            onClick={() => fileInputRef.current?.click()}
                            disabled={isUploading}
                            className={`flex items-center justify-center gap-2 rounded-md px-3 py-2 text-xs font-semibold disabled:opacity-50 ${
                                uploaded.length
                                    ? "border-2 border-dashed border-gray-300 text-gray-600 hover:border-[#E2A90C] hover:text-[#E2A90C]"
                                    : "bg-[#E2A90C] text-white hover:opacity-90"
                            }`}
                        >
                            {isUploading ? "A enviar…" : uploaded.length ? "+ Adicionar mais" : "Carregar"}
                        </button>
                    ) : (
                        uploaded.length === 0 && (
                            <div className="bg-white border-2 border-dashed border-gray-300 rounded-md px-3 py-2">
                                <span className="text-sm text-gray-500">Sem ficheiro</span>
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

export default function DocumentsRequest({
    token,
    financingType,
    isSubmitted,
    isApproved,
    wasRejected,
    canSubmit,
    submittedAtFormatted,
    approvedAtFormatted,
    rejectionNote,
    rejectedAtFormatted,
    firstHolder,
    hasSecondHolder,
    requiredDocuments,
}) {
    const totalSlots = (requiredDocuments || []).reduce((acc, req) => acc + (req.slots?.length || 0), 0);
    const filledSlots = (requiredDocuments || []).reduce(
        (acc, req) => acc + (req.slots?.filter(s => (s.uploaded?.length || 0) > 0 || s.on_file).length || 0),
        0
    );
    const [isSubmitting, setIsSubmitting] = useState(false);
    const submitDocuments = () => {
        if (!canSubmit || isSubmitting) return;
        setIsSubmitting(true);
        router.post(route('public.docs.submit', { token }), {}, {
            preserveScroll: true,
            onFinish: () => setIsSubmitting(false),
        });
    };

    // Lifecycle: edit (default) → submitted → either approved or rejected.
    // Once approved the page is final. After a rejection the page reopens for
    // edits and shows the staff's note so the client knows what to fix.
    const inEditMode = !isSubmitted && !isApproved;

    return (
        <div className="min-h-screen bg-[#E6E6E6] flex flex-col font-sans">
            <SeoHead title="Documentos necessários — Grupo L&F" />

            <div className="flex-1 w-full px-4 py-8 sm:py-12">
                <div className="mx-auto w-full max-w-4xl rounded-[20px] bg-white shadow-[0_12px_40px_rgba(0,0,0,0.08)] px-6 sm:px-12 py-10 sm:py-12">
                    {/* Header web — logo + tipo + título + pill */}
                    <div className="text-center">
                        <div className="flex justify-center mb-6">
                            <ApplicationLogo className="h-12" />
                        </div>
                        {financingType && (
                            <p className="text-sm font-black">
                                <span className="text-[#E2A90C]">#</span><span className="text-black">{financingType}</span>
                            </p>
                        )}
                        <h1 className="text-black font-black text-2xl sm:text-3xl mt-2">
                            Documentos necessários para
                        </h1>
                        <div className="inline-block bg-[#E2A90C] rounded-full px-8 py-3 mt-3">
                            <h2 className="text-black font-black text-xl sm:text-2xl">
                                Análise de Crédito
                            </h2>
                        </div>
                    </div>

                    <main className="w-full mt-8 sm:mt-10">
                {/* Returned documentation — first thing a returning client sees, so
                    they know right away what to fix. */}
                {inEditMode && wasRejected && rejectionNote && (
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
                        <p className="text-gray-700 mt-1">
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

                {/* Approved — terminal positive state */}
                {isApproved && (
                    <div className="bg-green-50 border border-green-200 rounded-2xl p-8 text-center my-8">
                        <p className="text-3xl mb-4">✅</p>
                        <h3 className="text-xl font-bold text-green-800 mb-2">
                            Documentação validada
                        </h3>
                        <p className="text-green-700">
                            A nossa equipa validou a documentação que submeteste em
                            {' '}<strong>{approvedAtFormatted}</strong>. O teu processo está em análise.
                        </p>
                    </div>
                )}

                {/* Submitted (awaiting staff review) */}
                {!isApproved && isSubmitted && (
                    <div className="bg-blue-50 border border-blue-200 rounded-2xl p-8 text-center my-8">
                        <p className="text-3xl mb-4">⏳</p>
                        <h3 className="text-xl font-bold text-blue-800 mb-2">
                            Documentação submetida
                        </h3>
                        <p className="text-blue-700">
                            Submeteste a documentação em <strong>{submittedAtFormatted}</strong>.
                            A nossa equipa está agora a validar — em breve receberás novidades por email.
                        </p>
                    </div>
                )}

                {/* Edit mode: shown when nothing is submitted (incl. after a rejection) */}
                {inEditMode && (
                    <>
                        {/* Compact tips strip — replaces the separate auto-save and
                            "2 titulares" boxes, without losing the information. */}
                        <div className="bg-gray-50 border border-gray-200 rounded-lg p-4 mb-6 flex flex-col gap-2 text-sm text-gray-700">
                            <div className="flex items-start gap-2">
                                <span className="leading-none">💾</span>
                                <p>
                                    Os documentos ficam <strong>guardados automaticamente</strong>. Podes fechar e voltar pelo mesmo link, sem perder nada — só clicas em <strong>«Submeter documentos»</strong> quando tiveres tudo.
                                </p>
                            </div>
                            <div className="flex items-start gap-2">
                                <span className="leading-none">📎</span>
                                <p>
                                    Aceitamos <strong>PDF, JPG ou PNG</strong>. Os PDFs têm de ter até <strong>16MB</strong>; as <strong>fotos</strong> (JPG/PNG) são <strong>otimizadas automaticamente</strong>, por isso podes carregá-las direto do telemóvel sem te preocupares com o tamanho.
                                </p>
                            </div>
                            {hasSecondHolder && (
                                <div className="flex items-start gap-2">
                                    <span className="leading-none">⚠️</span>
                                    <p>
                                        Esta proposta tem <strong>2 titulares</strong> — cada documento tem um espaço para o 1º e outro para o 2º titular. Carrega o de cada um.
                                    </p>
                                </div>
                            )}
                        </div>

                        <p className="text-center text-gray-700 mb-6">
                            Reúne os documentos abaixo para iniciarmos as simulações.
                            {' '}<span className="text-sm text-gray-500">
                                ({filledSlots} de {totalSlots} carregados)
                            </span>
                        </p>

                        <div className="grid gap-4 sm:gap-6 mb-10">
                            {(requiredDocuments || []).map((req) => (
                                <div key={req.id} className="bg-white border border-gray-200 rounded-xl p-4 sm:p-6 shadow-sm">
                                    <div className="flex items-start gap-4">
                                        <div className="text-[#E2A90C] font-black text-4xl leading-none flex-shrink-0">
                                            {req.order}
                                        </div>
                                        <div className="flex-1 min-w-0">
                                            <h4 className="font-bold text-black text-base sm:text-lg">
                                                {req.title}
                                            </h4>
                                            {req.subtitle && (
                                                <p className="text-sm text-gray-600 mt-1">{req.subtitle}</p>
                                            )}
                                            {DOC_INSTRUCTIONS[req.title] && (
                                                <details className="mt-2 group">
                                                    <summary className="cursor-pointer text-sm font-semibold text-[#E2A90C] hover:underline list-none flex items-center gap-1 select-none">
                                                        <span className="transition-transform group-open:rotate-90">▸</span>
                                                        Como obter este documento
                                                    </summary>
                                                    <div className="mt-2 text-sm text-gray-700">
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
                                                                    className="inline-flex items-center gap-1 bg-gray-100 hover:bg-gray-200 transition-colors rounded-full px-3 py-1.5 text-xs font-semibold text-gray-800"
                                                                >
                                                                    🔗 {link.label}
                                                                </a>
                                                            ))}
                                                        </div>
                                                    </div>
                                                </details>
                                            )}
                                            <div className="grid sm:grid-cols-2 gap-3 mt-4">
                                                {req.slots.map((slot, idx) => (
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
                                                    />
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
                                        ? 'bg-[#E2A90C] text-black hover:bg-[#c8950a]'
                                        : 'bg-gray-200 text-gray-500 cursor-not-allowed'
                                }`}
                            >
                                {isSubmitting ? 'A submeter…' : 'Submeter documentos'}
                            </button>
                            {!canSubmit && filledSlots < totalSlots && (
                                <p className="text-sm text-gray-500">
                                    Faltam <strong>{totalSlots - filledSlots}</strong> {totalSlots - filledSlots > 1 ? 'documentos' : 'documento'} para poderes submeter.
                                </p>
                            )}
                            {canSubmit && (
                                <p className="text-xs text-gray-500 max-w-md text-center">
                                    Confirma que tens os documentos certos antes de submeter — depois do envio, a nossa equipa vai validá-los.
                                </p>
                            )}
                        </div>

                        {/* Help / contacts block */}
                        <div className="text-center text-gray-700 my-8">
                            <p className="text-sm">
                                Caso tenhas alguma dúvida na obtenção dos documentos,
                                a nossa equipa pode ajudar.
                            </p>
                        </div>

                        <div className="flex flex-col sm:flex-row gap-3 justify-center items-center mb-8">
                            <a
                                href="tel:+351912653866"
                                className="bg-gray-100 hover:bg-gray-200 transition-colors rounded-full px-4 py-2 text-sm text-gray-800"
                            >
                                📞 +351 912 653 866
                            </a>
                            <a
                                href="mailto:financiamento@lfimovida.pt"
                                className="bg-gray-100 hover:bg-gray-200 transition-colors rounded-full px-4 py-2 text-sm text-gray-800"
                            >
                                ✉️ financiamento@lfimovida.pt
                            </a>
                        </div>
                        <div className="flex justify-center mb-10">
                            <a
                                href="https://www.google.com/maps/search/?api=1&query=Rua+João+Pinto+Delgado,+8500-326+Portimão"
                                target="_blank"
                                rel="noopener noreferrer"
                                className="bg-gray-100 hover:bg-gray-200 transition-colors rounded-full px-4 py-2 text-sm text-gray-800 text-center max-w-md"
                            >
                                📍 Rua João Pinto Delgado, Lote 17, 6º 9.D, caixa 609 -
                                Urbanização Encosta do Vau da Rocha, 8500-326 Portimão
                            </a>
                        </div>

                        {/* Closing message */}
                        <div className="bg-gray-100 rounded-2xl p-6 sm:p-8 text-center">
                            <p className="text-gray-700 mt-2">
                                Com os melhores cumprimentos,<br />
                                <strong>Equipa L&amp;F</strong>
                            </p>
                        </div>
                    </>
                )}
                    </main>
                </div>
            </div>

            <GuestFooter variant="credit" />
        </div>
    );
}
