import { FaTimes } from "react-icons/fa";
import Modal from "@/Components/Modal";
import { Button } from "@/Components/ui/button";

/**
 * Prova de consentimento RGPD do proprietário (LF-1166 F2) — a mesma peça do
 * crédito (RgpdConsentProofModal), com o âmbito da mediação imobiliária:
 * documento A4 imprimível, identificação do titular, consentimento granular
 * (mediação + marketing) e declaração de vinculação. Art. 7.º, n.º 1: o ónus
 * da prova é nosso.
 *
 * LF-100369 B4: é o Modal partilhado (diálogo com nome, Tab preso, Esc, foco
 * devolvido). A impressão continua a sair só com o documento: o Modal vive num
 * portal fora do #app, e o CSS de impressão abaixo tira-lhe o fundo escuro, a
 * posição fixa e a moldura do painel.
 */
export default function RgpdProofModal({ rgpd, onClose }) {
    if (!rgpd?.proof) return null;
    const { proof } = rgpd;
    const withdrawn = !!rgpd.rejected_at_formatted;
    const processUrl = typeof window !== "undefined" ? window.location.href.split("#")[0] : "";

    const Row = ({ label, value }) => (
        <div className="flex items-center justify-between gap-4 px-5 py-3.5 border-b border-neutral-100 last:border-0">
            <dt className="font-bold text-neutral-900 text-sm">{label}</dt>
            <dd className="text-right text-neutral-600 text-sm break-all">{value || "—"}</dd>
        </div>
    );

    // `my-auto`: o documento é mais alto do que o ecrã, e o Modal centra na
    // vertical — sem margens automáticas o topo ficava fora do alcance do scroll.
    return (
        <Modal show onClose={onClose} maxWidth="3xl" labelledBy="re-rgpd-proof-title" panelClassName="my-auto">
            <style>{`
                @media print {
                    @page { size: A4; margin: 0; }
                    html, body { overflow: visible !important; }
                    #app { display: none !important; }
                    #re-rgpd-proof, #re-rgpd-proof * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
                    #modal:has(#re-rgpd-proof) { position: static !important; background: none !important; padding: 0 !important; display: block !important; overflow: visible !important; }
                    #modal:has(#re-rgpd-proof) [aria-hidden="true"]:not(#re-rgpd-proof *) { display: none !important; }
                    :has(> #re-rgpd-proof) { box-shadow: none !important; border-radius: 0 !important; max-width: none !important; width: 100% !important; margin: 0 !important; overflow: visible !important; transform: none !important; transition: none !important; }
                }
            `}</style>
            <div id="re-rgpd-proof">
                <div className="flex items-center justify-end gap-2 p-4 border-b border-neutral-100 print:hidden">
                    <Button variant="dark" type="button" onClick={() => window.print()}>Imprimir / Guardar PDF</Button>
                    <Button variant="ghost" size="icon" type="button" onClick={onClose} aria-label="Fechar"><FaTimes className="w-4 h-4" /></Button>
                </div>

                <div className="px-8 sm:px-12 pt-10 pb-8 text-neutral-900">
                    <div className="flex items-start justify-between gap-6">
                        <p className="text-lg font-bold leading-snug max-w-[80%]">Grupo L&F <span className="font-normal">— Mediação Imobiliária</span></p>
                        <img src="/img/logo-black.png" alt="Grupo L&F" className="w-20 h-auto flex-shrink-0" />
                    </div>

                    <div id="re-rgpd-proof-title" className="mt-6 inline-block rounded-full bg-accent px-6 py-2.5">
                        <span className="text-accent-foreground text-xl font-extrabold">Prova de consentimento – </span>
                        <span className="text-accent-foreground text-xl font-medium">Processo N° {proof.process_number ?? "—"}</span>
                    </div>

                    <p className="mt-4 text-sm text-neutral-600">
                        Aceite em <span className="font-bold text-accent-ink">{proof.signed_at_formatted}</span>
                        {proof.property_label ? <> · Imóvel: <span className="font-bold text-neutral-700">{proof.property_label}</span></> : null}
                    </p>

                    {withdrawn && (
                        <p className="mt-3 rounded-lg border border-danger/20 bg-danger-light px-4 py-2.5 text-sm font-bold text-danger">
                            Consentimento {rgpd.rejected_explicit ? "retirado" : "expirado"} em {rgpd.rejected_at_formatted}. Este registo documenta a autorização que existiu e deixou de vigorar nessa data.
                        </p>
                    )}

                    <p className="mt-6 text-base"><span className="font-bold">1. Consultor Responsável:</span> <span className="text-neutral-700">{proof.consultant_name || "Não atribuído"}</span></p>

                    <h4 className="mt-5 text-base font-bold">2. Identificação do Titular dos Dados Consentidos:</h4>
                    <div className="mt-3 rounded-2xl border border-neutral-100 shadow-sm overflow-hidden">
                        <div className="inline-block rounded-t-2xl bg-accent px-5 py-2 text-accent-foreground font-bold text-sm">Proprietário do Imóvel</div>
                        <dl>
                            <Row label="Nome" value={proof.client_name} />
                            <Row label="NIF" value={proof.client_nif} />
                            <Row label="Email" value={proof.client_email} />
                            <Row label="Contacto telefónico" value={proof.client_phone} />
                        </dl>
                    </div>

                    <h4 className="mt-6 text-base font-bold">3. Histórico de Consentimento Granular</h4>
                    <div className="mt-3 overflow-hidden rounded-2xl border border-neutral-100">
                        <div className="flex bg-accent text-accent-foreground text-sm font-bold">
                            <div className="w-1/2 px-4 py-3">Finalidade do Tratamento</div>
                            <div className="w-1/4 px-4 py-3">Estado do Consentimento</div>
                            <div className="w-1/4 px-4 py-3">Fundamento</div>
                        </div>
                        <div className="flex text-sm">
                            <div className="w-1/2 px-4 py-4 text-neutral-700">Mediação Imobiliária: recolha e tratamento dos dados do proprietário e do imóvel para a angariação, promoção e venda/arrendamento do imóvel.</div>
                            <div className="w-1/4 px-4 py-4 space-y-2">
                                <p className="font-bold">[ X ] Autorizado</p><p>[&nbsp;&nbsp;] Não Autorizado</p>
                                {withdrawn && <p className="text-xs font-bold text-danger">Retirado em {rgpd.rejected_at_formatted}</p>}
                            </div>
                            <div className="w-1/4 px-4 py-4 text-neutral-700">Consentimento (Art. 6.º, n.º 1, al. a) do RGPD)</div>
                        </div>
                        <div className="flex text-sm border-t border-neutral-100">
                            <div className="w-1/2 px-4 py-4 text-neutral-700">Comunicações de Marketing: autorização, opcional e independente, para utilização dos contactos no envio de novidades, campanhas e ofertas do Grupo L&F.</div>
                            <div className="w-1/4 px-4 py-4 space-y-2">
                                {proof.marketing_consent === true ? (<><p className="font-bold">[ X ] Autorizado</p><p>[&nbsp;&nbsp;] Não Autorizado</p></>)
                                    : proof.marketing_consent === false ? (<><p>[&nbsp;&nbsp;] Autorizado</p><p className="font-bold">[ X ] Não Autorizado</p></>)
                                        : <p className="text-neutral-600">Não recolhido</p>}
                            </div>
                            <div className="w-1/4 px-4 py-4 text-neutral-700">Consentimento (Art. 6.º, n.º 1, al. a) do RGPD)</div>
                        </div>
                    </div>

                    <h4 className="mt-6 text-base font-bold">4. Declaração de Vinculação à Política de Privacidade</h4>
                    <p className="mt-2 text-sm text-neutral-700 leading-relaxed">
                        O titular acima identificado declara que tomou conhecimento, leu e aceitou expressamente as{" "}
                        <a href={route("terms-of-use")} target="_blank" rel="noopener noreferrer" className="font-bold text-accent-ink underline">Condições Gerais de Utilização</a> e a{" "}
                        <a href={route("privacy-policy")} target="_blank" rel="noopener noreferrer" className="font-bold text-accent-ink underline">Política de Privacidade</a>{" "}
                        do Grupo L&F vigentes. O consentimento foi obtido de forma livre, específica e informada no momento da assinatura digital, de acordo com o Artigo 7.º, n.º 1 do RGPD.
                    </p>

                    <h4 className="mt-6 text-base font-bold">5. Exercício de Direitos</h4>
                    <p className="mt-2 text-sm text-neutral-700 leading-relaxed">
                        É garantido ao titular o direito de acesso, retificação, limitação ou apagamento dos seus dados pessoais. Para exercer estes direitos ou retirar este consentimento, o titular deverá contactar o consultor responsável ou enviar um pedido por escrito para o Grupo L&F. Tem ainda o direito de apresentar reclamação junto da CNPD (<a href="https://www.cnpd.pt/" className="font-bold text-accent-ink underline">https://www.cnpd.pt/</a>).
                    </p>
                </div>

                <div className="bg-primary text-white text-center text-xs px-8 py-4">
                    <p>Este registo serve como prova do consentimento dado pelo proprietário ao abrigo do RGPD</p>
                    {processUrl && <p className="mt-1 text-xs text-neutral-300 break-all">{processUrl}</p>}
                </div>
            </div>
        </Modal>
    );
}
