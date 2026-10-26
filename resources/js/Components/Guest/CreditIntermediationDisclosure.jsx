import { usePage } from "@inertiajs/react";

const FALLBACK = "a indicar brevemente";

function Field({ value }) {
    const display = value && String(value).trim().length > 0 ? value : FALLBACK;
    const isFallback = display === FALLBACK;
    return (
        <span className={isFallback ? "italic text-neutral-600" : "text-neutral-900"}>
            {display}
        </span>
    );
}

export default function CreditIntermediationDisclosure({
    civilLiabilityPolicyNumber = "",
    civilLiabilityPolicyValidUntil = "",
    insuranceContractsNumber = "",
    insuranceContractsValidityPeriod = "",
} = {}) {
    // LF-100167. The four props above are the mutable half of this box (policy
    // and insurance-contract numbers, renewed periodically) and come from
    // general_settings via FinanciamentoController. Everything shared with the
    // site footer and the email footer comes from here instead — one source,
    // config/credit_intermediary.php. See GuestFooter for why there is no
    // fallback.
    const ci = usePage().props.creditIntermediary;

    // LF-1432: sem a prop o bloco desaparece (visivelmente), não rebenta a página.
    if (!ci) return null;

    return (
        <div className="mt-10 sm:mt-12 space-y-8">
            <section className="bg-white border border-neutral-200 rounded-2xl p-6 sm:p-8 shadow-sm text-neutral-700 text-sm sm:text-[15px] leading-relaxed">
                <h3 className="text-primary font-black uppercase tracking-wide text-lg sm:text-xl mb-6">
                    Informação ao Consumidor
                </h3>

                <p>
                    A <strong>{`${ci.entity} (NIF ${ci.nif})`}</strong>, pertencente ao{" "}
                    <strong>{ci.group}</strong>, com sede na {ci.address}, é um Intermediário de
                    Crédito Vinculado, registado no Banco de Portugal sob o n.º{" "}
                    <strong>{ci.bdpRegistrationNumber}</strong>.
                </p>

                <p className="mt-4">
                    <strong>Serviços Autorizados:</strong> Apresentação ou proposta de contratos de
                    crédito a consumidores; Assistência a consumidores, mediante a realização de atos
                    preparatórios ou de outros trabalhos de gestão pré-contratual relativamente a
                    contratos de crédito que não tenham sido por si apresentados ou propostos.
                </p>

                <p className="mt-4">
                    <strong>Entidade Garante:</strong> Responsabilidade Civil profissional garantida
                    pela Hiscox, S.A. – Sucursal em Portugal, Apólice n.º{" "}
                    <Field value={civilLiabilityPolicyNumber} />, válida até{" "}
                    <Field value={civilLiabilityPolicyValidUntil} />.
                </p>

                <hr className="my-6 border-neutral-200" />

                <dl className="space-y-3">
                    <div>
                        <dt className="inline font-bold">1- Denominação: </dt>
                        <dd className="inline">{ci.entity}</dd>
                    </div>
                    <div>
                        {/* The long postal form of the same sede the footer shows
                            short. Both spellings are declared in
                            config/credit_intermediary.php. */}
                        <dt className="inline font-bold">2- Sede: </dt>
                        <dd className="inline">{ci.addressFull}</dd>
                    </div>
                    <div>
                        <dt className="inline font-bold">
                            3- Número de registo junto do Banco de Portugal:{" "}
                        </dt>
                        <dd className="inline">{ci.bdpRegistrationNumber}</dd>
                    </div>
                    <div>
                        <dt className="inline font-bold">4- Contacto telefónico: </dt>
                        <dd className="inline">
                            <a href="tel:+351913651115" className="text-accent-ink hover:underline">
                                913 651 115
                            </a>
                        </dd>
                    </div>
                    <div>
                        <dt className="inline font-bold">5- Endereço de correio eletrónico: </dt>
                        <dd className="inline">
                            <a
                                href="mailto:financiamento@lfimovida.pt"
                                className="text-accent-ink hover:underline"
                            >
                                financiamento@lfimovida.pt
                            </a>
                        </dd>
                    </div>
                    <div>
                        <dt className="inline font-bold">
                            6- Categoria de intermediário de crédito:{" "}
                        </dt>
                        <dd className="inline">Intermediário de crédito vinculado</dd>
                    </div>
                    <div>
                        <dt className="inline font-bold">
                            7- Mutuantes com quem mantém contrato de vinculação:{" "}
                        </dt>
                        <dd className="inline">{ci.lendersSentence}</dd>
                    </div>
                    <div>
                        <dt className="inline font-bold">8- Regime de exclusividade: </dt>
                        <dd className="inline">Não</dd>
                    </div>
                    <div>
                        <dt className="inline font-bold">9- Serviços de intermediação de crédito: </dt>
                        <dd className="inline">
                            Apresentação ou proposta de contratos de crédito a consumidores;
                            Assistência a consumidores, mediante a realização de atos preparatórios
                            ou de outros trabalhos de gestão pré-contratual relativamente a
                            contratos de crédito que não tenham sido por si apresentados ou
                            propostos.
                        </dd>
                    </div>
                    <div>
                        <dt className="inline font-bold">10- Serviços de consultoria: </dt>
                        <dd className="inline">Sim</dd>
                    </div>
                    <div>
                        <dt className="inline font-bold">
                            11- Entidade que garante a responsabilidade civil:{" "}
                        </dt>
                        <dd className="inline">Hiscox, S.A. – Sucursal em Portugal</dd>
                    </div>
                    <div>
                        <dt className="inline font-bold">12- Número dos contratos de seguro: </dt>
                        <dd className="inline">
                            <Field value={insuranceContractsNumber} />
                        </dd>
                    </div>
                    <div>
                        <dt className="inline font-bold">
                            13- Período de validade dos contratos de seguro:{" "}
                        </dt>
                        <dd className="inline">
                            <Field value={insuranceContractsValidityPeriod} />
                        </dd>
                    </div>
                </dl>
            </section>

            <section className="bg-white border border-neutral-200 rounded-2xl p-6 sm:p-8 shadow-sm text-neutral-700 text-sm sm:text-[15px] leading-relaxed">
                <h3 className="text-primary font-black uppercase tracking-wide text-lg sm:text-xl mb-4">
                    Aviso Legal
                </h3>
                <p>
                    O registo do intermediário de crédito pode ser consultado no Portal do Cliente
                    Bancário em{" "}
                    <a
                        href="https://clientebancario.bportugal.pt/"
                        target="_blank"
                        rel="noopener noreferrer"
                        className="text-accent-ink hover:underline font-medium break-all"
                    >
                        https://clientebancario.bportugal.pt/
                    </a>
                    . É estritamente proibido ao intermediário de crédito receber ou entregar
                    quaisquer valores relacionados com a formação, a execução e o cumprimento
                    antecipado dos contratos de crédito, nos termos do artigo 46.º do regime
                    jurídico dos intermediários de crédito. A atividade de intermediação de crédito
                    da <strong>{ci.entity}</strong> é sujeita à supervisão do Banco de Portugal.
                </p>
            </section>
        </div>
    );
}
