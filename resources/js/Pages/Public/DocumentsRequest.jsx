import { router, useForm } from "@inertiajs/react";
import { useRef, useState } from "react";
import SeoHead from "@/Components/SeoHead";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";

function DocumentUploadSlot({ token, requiredDocId, holderId, holderLabel, holderName, uploaded, disabled }) {
    const fileInputRef = useRef(null);
    const [isUploading, setIsUploading] = useState(false);
    const [errorMessage, setErrorMessage] = useState(null);

    const handleFile = (file) => {
        if (!file || disabled) return;
        setIsUploading(true);
        setErrorMessage(null);

        const formData = new FormData();
        formData.append("required_document_id", requiredDocId);
        if (holderId) formData.append("account_holder_id", holderId);
        formData.append("file", file);

        router.post(route("public.docs.upload", { token }), formData, {
            forceFormData: true,
            preserveScroll: true,
            onError: (errors) => {
                setErrorMessage(errors?.file || "Falha ao enviar.");
            },
            onFinish: () => {
                setIsUploading(false);
                if (fileInputRef.current) fileInputRef.current.value = "";
            },
        });
    };

    return (
        <div className="flex flex-col gap-1">
            {holderLabel && (
                <p className="text-xs text-gray-500 font-medium">
                    {holderLabel}{holderName ? ` — ${holderName}` : ""}
                </p>
            )}
            {uploaded ? (
                <div className="flex items-center justify-between gap-2 bg-green-50 border border-green-200 rounded-md px-3 py-2">
                    <div className="flex items-center gap-2 min-w-0">
                        <span>✅</span>
                        <span className="text-sm text-green-800 truncate" title={uploaded.name}>
                            {uploaded.name}
                        </span>
                    </div>
                    {!disabled && (
                        <button
                            type="button"
                            onClick={() => fileInputRef.current?.click()}
                            className="text-xs text-primary underline whitespace-nowrap"
                            disabled={isUploading}
                        >
                            {isUploading ? "A enviar…" : "Substituir"}
                        </button>
                    )}
                </div>
            ) : (
                <div className="flex items-center justify-between gap-2 bg-white border-2 border-dashed border-gray-300 rounded-md px-3 py-2">
                    <span className="text-sm text-gray-500">Sem ficheiro</span>
                    {!disabled && (
                        <button
                            type="button"
                            onClick={() => fileInputRef.current?.click()}
                            className="px-3 py-1 rounded-md bg-[#C5933A] text-white text-xs font-semibold hover:opacity-90 disabled:opacity-50"
                            disabled={isUploading}
                        >
                            {isUploading ? "A enviar…" : "Carregar"}
                        </button>
                    )}
                </div>
            )}
            <input
                ref={fileInputRef}
                type="file"
                accept=".pdf,.jpg,.jpeg,.png"
                onChange={(e) => handleFile(e.target.files?.[0])}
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
        (acc, req) => acc + (req.slots?.filter(s => s.uploaded).length || 0),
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
        <div className="min-h-screen bg-white flex flex-col">
            <SeoHead title="Documentos necessários — Grupo L&F" />

            {/* Header — gold band with logo + financing type tag + page title */}
            <header className="bg-[#C5933A] px-4 sm:px-8 py-6 sm:py-10">
                <div className="max-w-5xl mx-auto flex flex-col items-center text-center">
                    <div className="self-start mb-4">
                        <ApplicationLogo className="h-12" />
                    </div>
                    {financingType && (
                        <p className="text-black text-sm font-bold tracking-wide">
                            #{financingType}
                        </p>
                    )}
                    <h1 className="text-black font-black text-2xl sm:text-3xl md:text-4xl mt-2">
                        Documentos necessários para
                    </h1>
                    <div className="bg-[#B5832E] rounded-full px-8 py-3 mt-3">
                        <h2 className="text-black font-black text-xl sm:text-2xl md:text-3xl">
                            Análise de Crédito
                        </h2>
                    </div>
                </div>
            </header>

            <main className="flex-1 px-4 sm:px-8 py-8 sm:py-12 max-w-5xl mx-auto w-full">
                {/* Sensitive-link warning — token in the URL is the only access
                    control on this page, so the client needs to know up-front
                    that sharing the link == sharing access to their personal
                    documents. Visible regardless of state (edit / submitted /
                    approved) because the link stays valid in all of them. */}
                <div className="bg-red-50 border-l-4 border-red-500 rounded-lg p-4 mb-6 flex items-start gap-3">
                    <div className="text-2xl leading-none">🔒</div>
                    <div>
                        <p className="text-sm sm:text-base font-bold text-red-900 mb-1">
                            Este link é pessoal e intransmissível
                        </p>
                        <p className="text-sm text-red-800 leading-relaxed">
                            Contém acesso aos teus documentos e dados pessoais.
                            <strong> Não o partilhes com ninguém</strong> — nem por mensagem,
                            email ou redes sociais. Se achas que o link foi exposto,
                            contacta de imediato o consultor responsável pelo teu processo.
                        </p>
                    </div>
                </div>

                {/* Greeting — short version when not in edit mode (submitted/approved),
                    full intro asking for documents only while the client can still upload. */}
                {inEditMode ? (
                    <>
                        <div className="bg-gray-100 rounded-2xl p-6 sm:p-10 text-center mb-8">
                            {firstHolder?.name ? (
                                <h3 className="text-xl sm:text-2xl font-bold text-black mb-4">
                                    Olá, {firstHolder.name}!
                                </h3>
                            ) : (
                                <h3 className="text-xl sm:text-2xl font-bold text-black mb-4">Olá!</h3>
                            )}
                            <p className="text-gray-700">
                                Para avançarmos com a análise e simulações do teu financiamento,
                                solicitamos o envio dos seguintes documentos.
                            </p>
                        </div>

                        {hasSecondHolder && (
                            <div className="bg-amber-50 border-l-4 border-[#C5933A] rounded-lg p-4 mb-8">
                                <p className="text-sm text-gray-800">
                                    ⚠️ Esta proposta tem <strong>2 titulares</strong>.
                                    Vais precisar de carregar os documentos do 1º <strong>e</strong> do 2º titular.
                                    Cada documento abaixo tem o slot correspondente para cada titular.
                                </p>
                            </div>
                        )}
                    </>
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
                        {/* Rejection note from the previous submission */}
                        {wasRejected && rejectionNote && (
                            <div className="bg-orange-50 border-l-4 border-orange-500 rounded-lg p-5 mb-8">
                                <h4 className="text-base font-bold text-orange-900 mb-2">
                                    ⚠️ Documentação devolvida pela nossa equipa
                                </h4>
                                {rejectedAtFormatted && (
                                    <p className="text-xs text-orange-800 mb-2">
                                        Devolvida em {rejectedAtFormatted}
                                    </p>
                                )}
                                <p className="text-sm text-orange-900 whitespace-pre-line leading-relaxed">
                                    {rejectionNote}
                                </p>
                                <p className="text-sm text-orange-900 mt-3">
                                    Substitui os documentos necessários e clica novamente em
                                    {' '}<strong>Submeter documentos</strong>.
                                </p>
                            </div>
                        )}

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
                                        <div className="text-[#C5933A] font-black text-4xl leading-none flex-shrink-0">
                                            {req.order}
                                        </div>
                                        <div className="flex-1 min-w-0">
                                            <h4 className="font-bold text-black text-base sm:text-lg">
                                                {req.title}
                                            </h4>
                                            {req.subtitle && (
                                                <p className="text-sm text-gray-600 mt-1">{req.subtitle}</p>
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
                                                        uploaded={slot.uploaded}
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
                                        ? 'bg-[#C5933A] text-black hover:bg-[#B5832E]'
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

            <GuestFooter variant="credit" />
        </div>
    );
}
