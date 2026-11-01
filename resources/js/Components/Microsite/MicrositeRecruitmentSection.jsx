import { useForm } from "@inertiajs/react";
import { forwardRef, useRef } from "react";

import InputError from "@/Components/InputError";
import MarketingConsentCheckbox from "@/Components/MarketingConsentCheckbox";
import PhoneInput from "@/Components/PhoneInput";
import PrimaryButton from "@/Components/PrimaryButton";
import RGPDConsentCheckbox from "@/Components/RGPDConsentCheckbox";
import TextInput from "@/Components/TextInput";

import { FaCheckCircle } from "react-icons/fa";

// LF-319 — os mesmos tipos que o servidor aceita (RecrutamentoController); a
// verificação aqui só poupa um envio, quem decide é o servidor.
const CV_EXTENSIONS = ["pdf", "doc", "docx"];

export function cvError(file, cvMaxMb) {
    if (!file) {
        return "Anexe o seu currículo.";
    }
    const extension = file.name.includes(".")
        ? file.name.split(".").pop().toLowerCase()
        : "";
    if (!CV_EXTENSIONS.includes(extension)) {
        return "O currículo tem de ser um ficheiro PDF, DOC ou DOCX.";
    }
    if (file.size > cvMaxMb * 1024 * 1024) {
        return `O currículo não pode exceder ${cvMaxMb} MB.`;
    }
    return null;
}

/**
 * LF-1138 — «Junta-te à minha equipa» no microsite de um diretor. Os campos
 * são os do formulário público de recrutamento (/recrutamento: nome, email,
 * contacto, localidade, currículo); a candidatura fica no funil em nome do
 * diretor dono da página. Só é desenhada quando o servidor manda `recruitment`
 * (User::micrositeRecruits) — e a rota recusa os outros microsites.
 */
const MicrositeRecruitmentSection = forwardRef(function MicrositeRecruitmentSection(
    { agent, recruitment },
    ref,
) {
    const cvInputRef = useRef(null);
    const cvMaxMb = recruitment.cvMaxMb ?? 5;
    const cvRetentionDays = recruitment.cvRetentionDays ?? 180;

    const form = useForm({
        nomeCompleto: "",
        email: "",
        contacto: "",
        localidade: "",
        curriculo: null,
        rgpd: false,
        // Nunca pré-marcado — ver MarketingConsentCheckbox.
        marketing_consent: false,
        // Honeypot (o mesmo do simulador público): fica vazio para pessoas.
        website: "",
    });

    const submit = (e) => {
        e.preventDefault();
        form.clearErrors();
        const fileError = cvError(form.data.curriculo, cvMaxMb);
        if (fileError) {
            form.setError("curriculo", fileError);
            return;
        }
        form.post(route("microsite.recruitment.store", agent.slug), {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => {
                form.reset();
                if (cvInputRef.current) {
                    cvInputRef.current.value = "";
                }
            },
        });
    };

    return (
        <section
            ref={ref}
            id="equipa"
            className="px-4 sm:px-6 md:px-8 lg:px-12 py-12 sm:py-16 bg-neutral-50 scroll-mt-6"
        >
            <div className="max-w-3xl mx-auto">
                <h2 className="font-black uppercase text-neutral-900 text-2xl sm:text-3xl text-center">
                    Junta-te à minha equipa
                </h2>
                <div className="w-24 h-1.5 bg-accent mx-auto mt-3" />
                <p className="text-neutral-600 text-sm sm:text-base text-center mt-4">
                    Queres ser consultor da L&F? Envia-me a tua candidatura e
                    falamos sobre o teu lugar na minha equipa.
                </p>

                {recruitment.success && (
                    <div
                        role="status"
                        className="mt-6 flex items-start gap-3 rounded-lg bg-green-50 border border-green-200 px-4 py-3 text-green-800"
                    >
                        <FaCheckCircle className="w-5 h-5 flex-shrink-0 mt-0.5 text-green-600" />
                        <p className="text-sm sm:text-base">{recruitment.success}</p>
                    </div>
                )}

                <form
                    onSubmit={submit}
                    noValidate
                    className="mt-8 grid grid-cols-1 sm:grid-cols-2 gap-4 sm:gap-5"
                >
                    {/* Honeypot — fora do fluxo visual e do tab order. */}
                    <div aria-hidden="true" className="absolute -left-[9999px] w-px h-px overflow-hidden">
                        <label htmlFor="recruitment_website">Não preencher</label>
                        <input
                            type="text"
                            id="recruitment_website"
                            name="website"
                            tabIndex={-1}
                            autoComplete="off"
                            value={form.data.website}
                            onChange={(e) => form.setData("website", e.target.value)}
                        />
                    </div>

                    <div className="sm:col-span-2">
                        <TextInput
                            title="Nome completo"
                            name="nomeCompleto"
                            value={form.data.nomeCompleto}
                            onChange={(e) => form.setData("nomeCompleto", e.target.value)}
                            errorMessage={form.errors.nomeCompleto}
                            autoComplete="name"
                            required
                        />
                    </div>
                    <TextInput
                        title="Email"
                        name="email"
                        type="email"
                        value={form.data.email}
                        onChange={(e) => form.setData("email", e.target.value)}
                        errorMessage={form.errors.email}
                        autoComplete="email"
                        required
                    />
                    <div>
                        <label className="block text-sm font-medium text-neutral-900 mb-2">
                            Contacto <span className="text-red-600">*</span>
                        </label>
                        <PhoneInput
                            value={form.data.contacto}
                            onChange={(value) => form.setData("contacto", value || "")}
                            error={form.errors.contacto}
                            placeholder="O seu contacto telefónico"
                        />
                    </div>
                    <div className="sm:col-span-2">
                        <TextInput
                            title="Localidade"
                            name="localidade"
                            value={form.data.localidade}
                            onChange={(e) => form.setData("localidade", e.target.value)}
                            errorMessage={form.errors.localidade}
                            autoComplete="address-level2"
                            required
                        />
                    </div>
                    <div className="sm:col-span-2">
                        <label
                            htmlFor="microsite_curriculo"
                            className="block text-sm font-medium text-neutral-900 mb-2"
                        >
                            Currículo <span className="text-red-600">*</span>
                        </label>
                        <input
                            ref={cvInputRef}
                            type="file"
                            id="microsite_curriculo"
                            name="curriculo"
                            accept=".pdf,.doc,.docx,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document"
                            onChange={(e) => form.setData("curriculo", e.target.files?.[0] ?? null)}
                            aria-describedby="microsite-curriculo-ajuda"
                            className="w-full px-4 py-3 rounded-lg bg-white text-neutral-900 border border-neutral-200 focus:outline-none focus:ring-2 focus:ring-accent file:mr-4 file:rounded-lg file:border-0 file:bg-neutral-100 file:px-4 file:py-2 file:text-sm file:font-medium file:text-neutral-900"
                        />
                        <p id="microsite-curriculo-ajuda" className="mt-2 text-xs sm:text-sm text-neutral-600">
                            Ficheiro PDF, DOC ou DOCX, até {cvMaxMb} MB. O seu
                            currículo é guardado de forma confidencial, só é
                            consultado pela equipa de recrutamento e é apagado
                            ao fim de {cvRetentionDays} dias se a candidatura
                            não avançar.
                        </p>
                        <InputError message={form.errors.curriculo} />
                    </div>
                    <div className="sm:col-span-2">
                        <RGPDConsentCheckbox
                            checked={form.data.rgpd}
                            onChange={(checked) => form.setData("rgpd", checked)}
                            error={form.errors.rgpd}
                        />
                    </div>
                    <div className="sm:col-span-2">
                        <MarketingConsentCheckbox
                            checked={form.data.marketing_consent}
                            onChange={(value) => form.setData("marketing_consent", value)}
                        />
                    </div>
                    <div className="sm:col-span-2 flex justify-center mt-2">
                        <PrimaryButton
                            type="submit"
                            disabled={form.processing}
                            className="uppercase px-8"
                        >
                            {form.processing ? "A enviar..." : "Quero candidatar-me"}
                        </PrimaryButton>
                    </div>
                </form>
            </div>
        </section>
    );
});

export default MicrositeRecruitmentSection;
