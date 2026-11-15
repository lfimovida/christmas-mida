import { Link, usePage } from "@inertiajs/react";
import { openCookiePreferences } from "@/lib/cookieConsent";
import { FaPhone } from "react-icons/fa6";
import { IoIosMail } from "react-icons/io";
import { FaLocationDot } from "react-icons/fa6";
import { FaFacebook } from "react-icons/fa";
import { FaWhatsapp } from "react-icons/fa";
import { FaInstagram } from "react-icons/fa";
import { FaLinkedinIn } from "react-icons/fa";
import { PRR_LOGOS } from "@/lib/prrPublicity";

// The "credit" variant is used on financing-specific public pages (e.g., the
// docs upload page). It surfaces the credit-intermediation entity / contacts
// and drops the insurance-only blurb at the bottom. Everything else (layout,
// social icons, legal links) stays identical so the footer looks uniform
// across the site.
//
// The "real-estate" variant is used on the public property pages: the group's
// identity with the real-estate team's contacts, and the mediation disclosure
// instead of the insurance and credit texts (config/real_estate_mediator.php).
export default function GuestFooter({ variant = "default" }) {
    const isCredit = variant === "credit";
    const isRealEstate = variant === "real-estate";
    const rem = usePage().props.realEstateMediator;

    // The credit-intermediation disclosure (LF-100167). Shared by
    // HandleInertiaRequests from config/credit_intermediary.php, which is also
    // what the email footer renders. No default value on purpose: a fallback
    // list here would be the fourth hand-typed copy of a legal statement that
    // has already drifted twice. If it is ever missing the disclosure must be
    // visibly gone, not quietly out of date. "Gone" means the identification and
    // the disclosure paragraph are not rendered; it must never mean the page
    // throws (LF-1432: a restored/stale page state without the prop crashed the
    // whole public page with "reading 'entity'").
    const ci = usePage().props.creditIntermediary;

    // The credit side of the footer names the intermediary; the default side
    // names a different company (the insurance agent), which is not part of the
    // BdP registration and stays local to this file.
    const entityName = isCredit
        ? ci?.entity
        : "GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL LDA";
    const nif = isCredit ? ci?.nif : "515326720";
    const address = isCredit
        ? ci?.address
        : "Regia Douro Park, Edif. Incubadora, Sala Cowork, 5000-033 Andrães";
    const mapsUrl = isCredit
        ? "https://www.google.com/maps/search/?api=1&query=Rua+João+Pinto+Delgado,+8500-326+Portimão"
        : "https://www.google.com/maps/search/?api=1&query=Regia-Douro+Park,+Vila+Real,+Portugal,+5000-033";
    const email = isCredit ? "financiamento@lfimovida.pt" : isRealEstate ? rem.email : "geral@lfimovida.pt";
    const phone = isRealEstate ? rem.phone : "+351 912 653 866";
    const phoneHref = isRealEstate ? rem.phoneE164 : "+351912653866";
    const whatsapp = isRealEstate ? rem.whatsapp : "351912653866";

    return (
        <footer className="bg-neutral-900 text-white">
            <div className="px-4 sm:px-6 md:px-8 lg:px-12 py-6 sm:py-8 flex flex-col gap-6">
                {/* Bloco único: empresa + contacto — sem espaços vazios */}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5 sm:gap-6 lg:gap-8">
                    <div className="lg:col-span-2">
                        <p className="text-accent font-semibold text-xs uppercase tracking-wider mb-2">
                            Identificação Legal
                        </p>
                        <p className="font-bold text-white text-sm sm:text-base leading-tight">
                            {entityName}
                        </p>
                        {nif && <p className="text-white/80 text-xs sm:text-sm mt-1">NIF: {nif}</p>}
                    </div>
                    <div>
                        <a
                            href={mapsUrl}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="group flex gap-2 items-start text-white/80 text-xs sm:text-sm hover:text-white transition-colors"
                        >
                            <FaLocationDot className="w-4 h-4 flex-shrink-0 mt-0.5 text-accent group-hover:opacity-90" />
                            <span className="leading-snug">{address}</span>
                        </a>
                    </div>
                    <div className="flex flex-col gap-2">
                        <a
                            href={`mailto:${email}`}
                            className="flex gap-2 items-center text-white/80 text-xs sm:text-sm hover:text-white transition-colors w-fit"
                        >
                            <IoIosMail className="w-4 h-4 flex-shrink-0 text-accent" />
                            <span>{email}</span>
                        </a>
                        <a
                            href={`tel:${phoneHref}`}
                            className="flex gap-2 items-center text-white/80 text-xs sm:text-sm hover:text-white transition-colors w-fit"
                        >
                            <FaPhone className="w-4 h-4 flex-shrink-0 text-accent" />
                            <span>{phone}</span>
                        </a>
                    </div>
                </div>

                {/* LF-1572 — publicitação do PRR em todas as páginas públicas: a
                    barra oficial na variante branca (o rodapé é escuro), sem
                    distorcer (só a altura é fixada) e com altura mínima legível. */}
                <div className="pt-4 border-t border-white/10">
                    <Link
                        href={route("cofinanced-projects")}
                        data-testid="prr-footer-link"
                        className="block w-fit max-w-full hover:opacity-90 transition-opacity"
                        aria-label="Projetos cofinanciados — PRR, República Portuguesa, União Europeia NextGenerationEU"
                    >
                        <img
                            src={PRR_LOGOS.white}
                            alt={PRR_LOGOS.alt}
                            width={2000}
                            height={289}
                            loading="lazy"
                            className="h-16 sm:h-20 w-auto max-w-full object-contain"
                        />
                    </Link>
                </div>

                {/* Social + links — linha única, bem junta */}
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 pt-4 border-t border-white/10">
                    <div className="flex gap-2 sm:gap-3 items-center">
                        <a href="https://www.facebook.com/seguroslf" target="_blank" rel="noopener noreferrer" className="p-2 rounded-full bg-white/10 text-accent hover:bg-white/20 transition-colors" aria-label="Facebook">
                            <FaFacebook size={14} />
                        </a>
                        <a href={`https://wa.me/${whatsapp}`} target="_blank" rel="noopener noreferrer" className="p-2 rounded-full bg-white/10 text-accent hover:bg-white/20 transition-colors" aria-label="WhatsApp">
                            <FaWhatsapp size={14} />
                        </a>
                        <a href="https://www.instagram.com/lf_seguros_financiamentos/" target="_blank" rel="noopener noreferrer" className="p-2 rounded-full bg-white/10 text-accent hover:bg-white/20 transition-colors" aria-label="Instagram">
                            <FaInstagram size={14} />
                        </a>
                        <a href="https://pt.linkedin.com/company/grupolf" target="_blank" rel="noopener noreferrer" className="p-2 rounded-full bg-white/10 text-accent hover:bg-white/20 transition-colors" aria-label="LinkedIn">
                            <FaLinkedinIn size={14} />
                        </a>
                    </div>
                    <nav className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-white/70">
                        <Link href={route("terms-of-use")} className="hover:text-white hover:underline transition-colors">Condições gerais de utilização</Link>
                        <span className="text-white/40">·</span>
                        <Link href={route("privacy-policy")} className="hover:text-white hover:underline transition-colors">Política de Privacidade</Link>
                        <span className="text-white/40">·</span>
                        <Link href={route("cookies")} className="hover:text-white hover:underline transition-colors">Cookies</Link>
                        <span className="text-white/40">·</span>
                        {/* The cookie policy promises the visitor can change
                            their mind "a qualquer momento" — this is that door. */}
                        <button type="button" onClick={openCookiePreferences} className="hover:text-white hover:underline transition-colors">Definições de cookies</button>
                        <span className="text-white/40">·</span>
                        <a href="https://www.livroreclamacoes.pt" target="_blank" rel="noopener noreferrer" className="hover:text-white hover:underline transition-colors">Livro de reclamações</a>
                    </nav>
                </div>

                {/* Aviso legal */}
                <div className="pt-4 border-t border-white/10 text-xs text-white/50 leading-relaxed">
                    {isRealEstate && <p>{rem.disclosure}</p>}
                    {!isCredit && !isRealEstate && (
                        <>
                            <p>
                                O &quot;Grupo L&F&quot; é uma marca titulada pelo Grupo Liberdade Financeira, Unipessoal LDA, registada na Autoridade de Supervisão de Seguros e Fundos de Pensões, com a categoria de Agente de Seguros, sob o n.º 419555048, com autorização para os Ramos Vida e Não Vida, verificável em{" "}
                                <a href="https://www.asf.com.pt" target="_blank" rel="noopener noreferrer" className="text-accent hover:underline">www.asf.com.pt</a>.
                                O Grupo L&F atua como intermediária de seguros da Real Vida Seguros.
                            </p>
                            <p className="mt-2 italic">A presente informação não dispensa a leitura da documentação pré-contratual e contratual legalmente exigida.</p>
                        </>
                    )}
                    {!isRealEstate && ci?.entity && (
                        <p className={isCredit ? '' : 'mt-3'}>
                            <span className="font-semibold text-white/70">Intermediação de Crédito:</span>{" "}
                            {`Serviços prestados por ${ci.entity} (NIF ${ci.nif}), pertencente ao ${ci.group}. Registo BdP n.º ${ci.bdpRegistrationNumber}. Sede: ${ci.address}. Mutuantes: ${ci.lendersSentence} É proibida a receção ou entrega de valores aos consumidores no âmbito desta atividade. Supervisão: Banco de Portugal.`}
                        </p>
                    )}
                </div>
            </div>
        </footer>
    );
}
