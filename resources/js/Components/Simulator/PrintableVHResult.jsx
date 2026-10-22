import React from "react";
import { Button } from "@headlessui/react";
import { ContactRequestButton } from "./ContactPreferenceModal";
import { lifePeriodLabel, lifeFractionedPremium, lifeAdjustFractionation } from "@/lib/lifePremium";
import CapitalAdjustmentNotice from "./CapitalAdjustmentNotice";

// LF-285 — resultado do simulador Vida Habitação num componente próprio, com
// `forwardRef`, para o `useReactToPrint` imprimir SÓ este bloco (o Vida Pleno
// já faz assim com o PrintableVPResult; o VH chamava `window.print()` e saía a
// página inteira: formulário, cabeçalho e rodapé).
//
// No ecrã é exatamente o bloco de resultados de antes (mesmo wrapper, mesmas
// classes — o esqueleto e o painel de erro do results slot dependem delas).
// Na impressão (`print:` = @media print, também dentro do iframe do
// react-to-print) escondem-se os botões e a tabela estática de descontos, e
// acrescenta-se o aviso legal.
const formatDate = (dateString) => {
    if (!dateString) return "";
    try {
        return new Date(dateString).toLocaleDateString("pt-PT", {
            day: "2-digit",
            month: "2-digit",
            year: "numeric",
        });
    } catch (e) {
        return dateString;
    }
};

const formatCurrency = (value) => {
    const number = parseFloat(value);
    return new Intl.NumberFormat("pt-PT", {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(Number.isNaN(number) ? 0 : number);
};

const formatPercent = (value) => {
    if (value === "" || value === null || value === undefined) return "Não especificado";
    const number = parseFloat(value);
    if (Number.isNaN(number)) return "Não especificado";
    return `${new Intl.NumberFormat("pt-PT", {
        minimumFractionDigits: 2,
        maximumFractionDigits: 3,
    }).format(number)} %`;
};

const PrintableVHResult = React.forwardRef((props, ref) => {
    const {
        formData = {},
        resultData = null,
        paymentSplittings = [],
        numPessoas = 1,
        paymentCode = "",
        onPrint,
        // LF-1154 — aviso de capital ajustado pela seguradora; fica dentro do
        // bloco para sair também na impressão.
        capitalAdjustment = null,
        onNewSimulation,
        // LF-100310 — o pedido de contacto (só o simulador público o passa).
        contact = null,
    } = props;

    const annualPremium = parseFloat((resultData && resultData.premioTotalAnual) || 0);
    // O fracionamento pedido pode ter sido alargado pelo mínimo de 10 € por
    // recibo (lifeAdjustFractionation): mostra-se o que ficou em vigor.
    // LF-100369 D17 — sem fracionamento escolhido, o prémio já era calculado
    // como mensal (factor 12 por omissão) mas o resultado dizia «Não
    // especificado» e o prémio saía sem período. Diz-se o que se calculou.
    const defaulted = paymentCode === "" || paymentCode === null || paymentCode === undefined;
    const requestedCode = defaulted ? "77" : paymentCode;
    const validation = lifeAdjustFractionation(annualPremium, requestedCode, paymentSplittings);
    const displayPaymentCode = validation.adjustedPaymentCode || requestedCode;
    const displayPremium = validation.adjustedPremium || lifeFractionedPremium(annualPremium, requestedCode);
    const periodLabel = lifePeriodLabel(displayPaymentCode);
    const fracionamento = (paymentSplittings || []).find(
        (ps) => String(ps.rv_code) === String(displayPaymentCode)
    );
    const fracionamentoBase = fracionamento ? fracionamento.name : "Mensal";
    const fracionamentoName = defaulted ? `${fracionamentoBase} (por omissão)` : fracionamentoBase;

    const risks = Array.isArray(formData.risks) ? formData.risks : [];
    const prazo = parseInt(formData.prazo, 10);
    const rows = (resultData && Array.isArray(resultData.detalheSimulacaoProjectado)
        ? resultData.detalheSimulacaoProjectado
        : []
    )
        .slice(0, prazo || 10)
        .map((item) => {
            const yearPremium = parseFloat(item.premioTotal || 0);
            const rowValidation = lifeAdjustFractionation(yearPremium, requestedCode, paymentSplittings);
            return {
                ano: item.ano,
                capital: item.capital,
                fractioned: rowValidation.adjustedPremium || lifeFractionedPremium(yearPremium, requestedCode),
            };
        });

    return (
        <div
            ref={ref}
            className="pt-8 md:pt-16 lg:pt-32 mt-4 md:mt-8 pb-8 md:pb-12 px-4 md:px-8 lg:px-40 bg-gradient-to-br print:bg-none print:bg-white print:pt-4 print:px-4 print:mt-0"
        >
            <CapitalAdjustmentNotice adjustment={capitalAdjustment} className="mb-4" />
            <section className="flex mt-4 md:mt-8 pl-2 md:pl-4 justify-center mb-8">
                <div className="w-full flex justify-between items-center">
                    <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                        RESULTADOS DA SIMULAÇÃO
                    </span>
                </div>
            </section>

            <section className="mb-8 md:mb-18 pl-2 md:pl-4">
                <span className="uppercase text-lg md:text-xl lg:text-1xl text-primary">
                    SEGURO DE VIDA HABITAÇÃO
                </span>
            </section>

            <section className="mt-4 md:mt-8 w-full flex flex-col md:flex-row print:flex-row">
                <div className="w-full md:w-1/2 p-2 md:pl-0 print:w-1/2">
                    <div className="p-4 md:p-8 bg-white rounded-2xl text-neutral-900 print:border print:border-neutral-200">
                        <p className="text-neutral-900">
                            <b>Nome da 1.ª Pessoa</b>
                        </p>
                        <p className="text-neutral-800">
                            <small>{formData.nome1 || "Não fornecido"}</small>
                        </p>
                        <p className="text-neutral-800">
                            <small>
                                {formData.dataNascimento1
                                    ? formatDate(formData.dataNascimento1)
                                    : "Data de nascimento não fornecida"}
                            </small>
                        </p>
                        {Number(numPessoas) === 2 && (
                            <>
                                <br />
                                <p className="text-neutral-900">
                                    <b>Nome da 2.ª Pessoa</b>
                                </p>
                                <p className="text-neutral-800">
                                    <small>{formData.nome2 || "Não fornecido"}</small>
                                </p>
                                <p className="text-neutral-800">
                                    <small>
                                        {formData.dataNascimento2
                                            ? formatDate(formData.dataNascimento2)
                                            : "Data de nascimento não fornecida"}
                                    </small>
                                </p>
                            </>
                        )}
                    </div>
                    <div className="p-4 md:p-8 mt-4 md:mt-8 bg-white rounded-2xl text-primary print:border print:border-neutral-200">
                        <p>
                            <b>Coberturas</b>
                        </p>
                        {risks.length > 0 ? (
                            risks.map((item, index) => (
                                <p key={index}>
                                    <small>{item}</small>
                                </p>
                            ))
                        ) : (
                            <p>
                                <small>Nenhuma cobertura selecionada</small>
                            </p>
                        )}
                    </div>
                    {/* Só na impressão: no ecrã o bloco fica exatamente como
                        estava (2 cartões à esquerda; o `md:mt-44` do prémio
                        foi afinado para essa altura). */}
                    <div className="hidden print:block p-4 md:p-8 mt-4 md:mt-8 bg-white rounded-2xl text-primary print:border print:border-neutral-200">
                        <p>
                            <b>Capital em Dívida</b>
                        </p>
                        <p>
                            <small>
                                {formData.capitalEmDivida !== "" && formData.capitalEmDivida !== undefined && formData.capitalEmDivida !== null
                                    ? `${formatCurrency(formData.capitalEmDivida)} €`
                                    : "Não especificado"}
                            </small>
                        </p>
                        <br />
                        <p>
                            <b>Atualização de Capitais</b>
                        </p>
                        <p>
                            <small>{formData.capitalAtualizado ? "Sim" : "Não"}</small>
                        </p>
                        <br />
                        <p>
                            <b>Spread</b>
                        </p>
                        <p>
                            <small>{formatPercent(formData.spread)}</small>
                        </p>
                        <br />
                        <p>
                            <b>Euribor</b>
                        </p>
                        <p>
                            <small>{formatPercent(formData.euribor)}</small>
                        </p>
                    </div>
                </div>
                <div className="w-full md:w-1/2 p-2 md:pr-0 print:w-1/2">
                    <div className="p-4 md:p-8 bg-white rounded-2xl text-primary print:border print:border-neutral-200">
                        <p>
                            <b>Data do Início do Contrato</b>
                        </p>
                        <p>
                            <small>
                                {formData.dataInicio ? formatDate(formData.dataInicio) : "Não especificada"}
                            </small>
                        </p>
                        <br />
                        <p>
                            <b>Prazo do Contrato</b>
                        </p>
                        <p>
                            <small>
                                {formData.prazo || "Não especificado"}{" "}
                                {String(formData.prazo) === "1" ? "ano" : "anos"}
                            </small>
                        </p>
                        {/* Só na impressão (ver o cartão acima). */}
                        <div className="hidden print:block">
                            <br />
                            <p>
                                <b>Projeção</b>
                            </p>
                            <p>
                                <small>
                                    {formData.projeccao || "Não especificada"}{" "}
                                    {String(formData.projeccao) === "1" ? "ano" : "anos"}
                                </small>
                            </p>
                        </div>
                        <br />
                        <p>
                            <b>Fracionamento</b>
                        </p>
                        <p>
                            <small>{fracionamentoName}</small>
                        </p>
                    </div>
                    <div className="mt-8 md:mt-44 text-center md:text-end print:mt-8">
                        <Button
                            type="button"
                            className="bg-accent hover:bg-accent-hover text-accent-foreground p-3 md:p-4 text-base md:text-1xl font-bold px-6 md:pl-12 md:pr-12 rounded-full w-full md:w-auto print:bg-white print:text-primary print:border print:border-primary"
                        >
                            {annualPremium > 0
                                ? `Prémio: ${formatCurrency(displayPremium)} €${periodLabel}`
                                : "N/A"}
                        </Button>
                    </div>
                </div>
            </section>

            <section className="text-white p-4 mt-4 w-full">
                {/* Desktop Table Header - Hidden on mobile, shown in print */}
                <div className="hidden md:grid print:grid mb-4 grid-cols-3 text-center gap-1 font-bold print:text-primary">
                    <div className="bg-accent text-accent-foreground p-3 print:border print:border-neutral-200">Anos</div>
                    <div className="bg-accent text-accent-foreground p-3 print:border print:border-neutral-200">Capital</div>
                    <div className="bg-accent text-accent-foreground p-3 print:border print:border-neutral-200">Prémio Total Fracionado</div>
                </div>
                {rows.length > 0 ? (
                    rows.map((row, index) => (
                        <div key={index}>
                            {/* Mobile Card Layout */}
                            <div className="md:hidden print:hidden bg-white rounded-lg p-4 mb-3 text-primary">
                                <div className="flex justify-between items-center mb-2">
                                    <span className="font-bold text-sm">Ano:</span>
                                    <span className="font-semibold">{row.ano}</span>
                                </div>
                                <div className="flex justify-between items-center mb-2">
                                    <span className="font-bold text-sm">Capital:</span>
                                    <span className="font-semibold">{formatCurrency(row.capital)} €</span>
                                </div>
                                <div className="flex justify-between items-center">
                                    <span className="font-bold text-sm">Prémio Total Fracionado:</span>
                                    <span className="font-semibold">{formatCurrency(row.fractioned)} €</span>
                                </div>
                            </div>

                            {/* Desktop Table Row */}
                            <div className="hidden md:grid print:grid mb-1 grid-cols-3 text-center gap-1 font-bold text-primary text-base">
                                <div className="bg-white p-3 print:border print:border-neutral-200">{row.ano}</div>
                                <div className="bg-white p-3 print:border print:border-neutral-200">{formatCurrency(row.capital)} €</div>
                                <div className="bg-white p-3 print:border print:border-neutral-200">{formatCurrency(row.fractioned)} €</div>
                            </div>
                        </div>
                    ))
                ) : (
                    <div className="bg-white p-2 md:p-3 text-center font-bold text-primary text-xs md:text-base rounded-lg">
                        Sem dados disponíveis
                    </div>
                )}
            </section>

            {/* Tabela estática de descontos (valores de exemplo, iguais aos de
                antes): fica no ecrã, mas não vai para o papel — não depende
                desta cotação. */}
            <div className="print:hidden">
                <section className="flex mt-4 md:mt-8 pl-2 md:pl-4 justify-center">
                    <div className="w-full flex justify-between items-center">
                        <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                            DESCONTOS
                        </span>
                    </div>
                </section>

                <section className="mb-8 md:mb-18 pl-2 md:pl-4">
                    <span className="uppercase text-lg md:text-xl lg:text-1xl text-primary">
                        REAL VIDA
                    </span>
                </section>

                <section className="text-white p-2 md:p-4 mt-4 w-full">
                    <div className="hidden md:grid mb-4 grid-cols-3 text-center gap-1 font-bold text-base">
                        <div className="bg-accent text-accent-foreground p-3">Opções Disponíveis</div>
                        <div className="bg-accent text-accent-foreground p-3">Prémio Total Fracionado</div>
                        <div className="bg-accent text-accent-foreground p-3">Desconto</div>
                    </div>

                    {[
                        { label: "Caso subscreva 3 tipos de produtos", premium: "15,37 €", discount: "7,50 €" },
                        { label: "Caso subscreva 4 tipos de produtos", premium: "14,95 €", discount: "11,50 €" },
                    ].map((row) => (
                        <div key={row.label}>
                            <div className="md:hidden bg-white rounded-lg p-4 mb-3 text-primary">
                                <div className="mb-3">
                                    <span className="font-bold text-sm">Opção:</span>
                                    <p className="font-semibold mt-1">
                                        {row.label}
                                        <span className="text-red-400">*</span>
                                    </p>
                                </div>
                                <div className="flex justify-between items-center mb-2">
                                    <span className="font-bold text-sm">Prémio Total Fracionado:</span>
                                    <span className="font-semibold">{row.premium}</span>
                                </div>
                                <div className="flex justify-between items-center">
                                    <span className="font-bold text-sm">Desconto:</span>
                                    <span className="font-semibold">{row.discount}</span>
                                </div>
                            </div>

                            <div className="hidden md:grid mb-1 grid-cols-3 text-center gap-1 font-bold text-primary text-base">
                                <div className="bg-white p-3">
                                    {row.label}
                                    <span className="text-red-400">*</span>
                                </div>
                                <div className="bg-white p-3">{row.premium}</div>
                                <div className="bg-white p-3">{row.discount}</div>
                            </div>
                        </div>
                    ))}
                </section>
            </div>

            {/* Aviso legal — mesmo texto do rodapé do site (GuestFooter). Só
                na impressão: é o rodapé do documento, no ecrã já lá está o
                rodapé do site. */}
            <section className="hidden print:block mt-6 px-2 md:px-4 text-xs text-neutral-800 leading-relaxed">
                <p>
                    Simulação emitida em {formatDate(new Date().toISOString())}. Os valores apresentados são
                    estimativas baseadas nos dados introduzidos e não constituem uma proposta de seguro vinculativa.
                </p>
                <p className="mt-1">
                    O Grupo L&amp;F é uma marca titulada pelo Grupo Liberdade Financeira, Unipessoal LDA, registada na
                    ASF como Agente de Seguros sob o n.º 419555048, e atua como intermediário de seguros da Real Vida
                    Seguros.
                </p>
                <p className="mt-1 italic">
                    A presente informação não dispensa a leitura da documentação pré-contratual e contratual
                    legalmente exigida.
                </p>
            </section>

            <div className="mt-4 pb-8 md:pb-12 text-center px-4 print:hidden">
                <ContactRequestButton contact={contact} />
                <Button
                    type="button"
                    // Sem o evento do clique: o react-to-print trata o 1.º
                    // argumento como conteúdo alternativo e avisa na consola.
                    onClick={() => {
                        if (onPrint) {
                            onPrint();
                        }
                    }}
                    className="m-2 md:m-8 bg-primary hover:bg-primary-hover text-white p-3 md:p-4 text-base md:text-1xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                >
                    Imprimir Simulação
                </Button>
                <Button
                    type="button"
                    onClick={() => {
                        if (onNewSimulation) {
                            onNewSimulation();
                        }
                        window.scrollTo({ top: 0, behavior: "smooth" });
                    }}
                    className="m-2 md:m-8 bg-accent hover:bg-accent-hover text-accent-foreground p-3 md:p-4 text-base md:text-1xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                >
                    Nova Simulação
                </Button>
            </div>
        </div>
    );
});

PrintableVHResult.displayName = "PrintableVHResult";

export default PrintableVHResult;
