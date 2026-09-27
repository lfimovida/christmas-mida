import React from "react";
import { Button } from "@headlessui/react";
import { ContactRequestButton } from "./ContactPreferenceModal";
import CustomTable from "./CustomTable";

const PrintableVPResult = React.forwardRef((props, ref) => {
    // LF-100310 — `contact`: o pedido de contacto, só no simulador público.
    const { formData, resultData, paymentOptions, contact = null } = props;

    // Format date from ISO to DD/MM/YYYY
    const formatDate = (dateString) => {
        if (!dateString) return "";
        try {
            const date = new Date(dateString);
            return date.toLocaleDateString("pt-PT", {
                day: "2-digit",
                month: "2-digit",
                year: "numeric",
            });
        } catch (e) {
            return dateString;
        }
    };

    // Format currency
    const formatCurrency = (value) => {
        if (!value) return "0,00";
        return new Intl.NumberFormat("pt-PT", {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        }).format(value);
    };

    // Get payment option name
    const getPaymentOptionName = () => {
        if (!paymentOptions || !formData.paymentType) {
            return "Não especificado";
        }
        const option = paymentOptions.find(
            (opt) => opt.rv_code === formData.paymentType
        );
        return option ? option.name : "Não especificado";
    };

    // Helper function to get payment period label
    const getPaymentPeriodLabel = (paymentCode) => {
        if (!paymentCode) return "";
        const codeStr = String(paymentCode);
        const periodMap = {
            "65": "/anual",
            "77": "/mensal",
            "83": "/semestral",
            "84": "/trimestral"
        };
        return periodMap[codeStr] || "";
    };

    // Build table rows from API data
    const buildPremiumTableRows = () => {
        if (!resultData) return [];

        const rows = [];
        const numAno = resultData.numAno || 1;
        const capital = resultData.capital || 0;
        const premioTotalFrac = resultData.premioTotalFrac || 0;

        // Generate rows for each year up to numAno
        for (let i = 1; i <= numAno; i++) {
            rows.push([
                i.toString(),
                formatCurrency(capital),
                formatCurrency(premioTotalFrac),
            ]);
        }

        return rows;
    };

    // Get coverages from API response
    const getCoverages = () => {
        if (!resultData || !resultData.listoCoberturasRVP) {
            return [];
        }
        return resultData.listoCoberturasRVP.map((coverage) => coverage.nome);
    };

    return (
        <div
            ref={ref}
            className="pt-8 md:pt-16 lg:pt-32 px-4 md:px-8 lg:px-40 bg-gradient-to-br from-lf-blue to-lf-light-blue"
        >
            <section className="flex justify-center mb-8">
                <div className="w-full flex justify-between items-center">
                    <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                        RESULTADOS DA SIMULAÇÃO
                    </span>
                </div>
            </section>

            <section className="mb-8 md:mb-18">
                <span className="uppercase text-lg md:text-xl lg:text-1xl text-primary">
                    SEGURO DE VIDA PLENO
                </span>
            </section>

            <section className="mt-4 md:mt-8 w-full flex flex-col md:flex-row">
                <div className="w-full md:w-1/2 p-2 md:pl-0">
                    <div className="p-4 md:p-8 bg-white rounded-3xl text-primary">
                        <p>
                            <b>1º Pessoa</b>
                        </p>
                        <p>
                            <small>
                                {formData.name1 || "Nome não fornecido"}
                            </small>
                        </p>
                        <p>
                            <small>
                                {formData.birthDay1Insurance
                                    ? formatDate(formData.birthDay1Insurance)
                                    : "Data de nascimento não fornecida"}
                            </small>
                        </p>
                        {formData.numberOfInsurances === 2 && (
                            <>
                                <br />
                                <p>
                                    <b>2º Pessoa</b>
                                </p>
                                <p>
                                    <small>
                                        {formData.name2 || "Nome não fornecido"}
                                    </small>
                                </p>
                                <p>
                                    <small>
                                        {formData.birthDay2Insurance
                                            ? formatDate(formData.birthDay2Insurance)
                                            : "Data de nascimento não fornecida"}
                                    </small>
                                </p>
                            </>
                        )}
                    </div>
                    <div className="p-4 md:p-8 mt-4 md:mt-8 bg-white rounded-3xl text-primary">
                        <p>
                            <b>Coberturas</b>
                        </p>
                        {getCoverages().length > 0 ? (
                            getCoverages().map((coverage, index) => (
                                <p key={index}>
                                    <small>{coverage}</small>
                                </p>
                            ))
                        ) : (
                            <p>
                                <small>Nenhuma cobertura selecionada</small>
                            </p>
                        )}
                    </div>
                </div>
                <div className="w-full md:w-1/2 p-2 md:pr-0">
                    <div className="p-4 md:p-8 bg-white rounded-3xl text-primary">
                        <p>
                            <b>Data do Início do Contrato</b>
                        </p>
                        <p>
                            <small>
                                {formData.date
                                    ? formatDate(formData.date)
                                    : "Não especificada"}
                            </small>
                        </p>
                        <br />
                        <p>
                            <b>Forma de Pagamento</b>
                        </p>
                        <p>
                            <small>{getPaymentOptionName()}</small>
                        </p>
                        {resultData && (
                            <>
                                <br />
                                <p>
                                    <b>Capital Seguro</b>
                                </p>
                                <p>
                                    <small>
                                        {formatCurrency(resultData.capital)} €
                                    </small>
                                </p>
                                <br />
                                <p>
                                    <b>Prazo</b>
                                </p>
                                <p>
                                    <small>
                                        1 ano
                                    </small>
                                </p>
                            </>
                        )}
                    </div>
                    <div className="mt-8 md:mt-44 text-center md:text-end">
                        <Button className="bg-accent hover:bg-accent-hover text-accent-foreground p-3 md:p-4 text-base md:text-1xl font-bold px-6 md:pl-12 md:pr-12 rounded-full w-full md:w-auto">
                            {(() => {
                                if (!resultData || !resultData.premioTotalFrac) return "N/A";
                                const paymentCode = formData.parcel || "";
                                const periodLabel = getPaymentPeriodLabel(paymentCode);
                                return `Prémio: ${formatCurrency(resultData.premioTotalFrac)} €${periodLabel}`;
                            })()}
                        </Button>
                    </div>
                </div>
            </section>
            <CustomTable
                columns={(() => {
                    const paymentCode = formData.parcel || "";
                    const periodLabel = getPaymentPeriodLabel(paymentCode);
                    const columnLabel = periodLabel ? `Prémio total${periodLabel}` : "Prémio total mensal";
                    return ["Anos", "Capital", columnLabel];
                })()}
                rows={buildPremiumTableRows()}
            />

            {resultData && resultData.premioComercialAnual && (
                <>
                    <section className="flex mt-4 md:mt-8 pl-2 md:pl-4 justify-center">
                        <div className="w-full flex justify-between items-center">
                            <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                                DETALHES DO PRÉMIO
                            </span>
                        </div>
                    </section>

                    <section className="mt-4 w-full">
                        {/* Desktop Table Header - Hidden on mobile */}
                        <div className="hidden md:grid mb-4 grid-cols-2 text-center gap-1 font-bold">
                            <div className="bg-accent p-3">Conceito</div>
                            <div className="bg-accent p-3">Valor</div>
                        </div>
                        
                        {/* Prémio Comercial Anual */}
                        <div>
                            {/* Mobile Card Layout */}
                            <div className="md:hidden bg-white rounded-lg p-4 mb-3 text-primary">
                                <div className="flex justify-between items-center">
                                    <span className="font-bold text-sm">Conceito:</span>
                                    <span className="font-semibold">Prémio Comercial Anual</span>
                                </div>
                                <div className="flex justify-between items-center mt-2">
                                    <span className="font-bold text-sm">Valor:</span>
                                    <span className="font-semibold">
                                        {formatCurrency(resultData.premioComercialAnual)} €
                                    </span>
                                </div>
                            </div>
                            
                            {/* Desktop Table Row */}
                            <div className="hidden md:grid mb-1 grid-cols-2 text-center gap-1 font-bold text-primary">
                                <div className="bg-white p-3">Prémio Comercial Anual</div>
                                <div className="bg-white p-3">
                                    {formatCurrency(resultData.premioComercialAnual)} €
                                </div>
                            </div>
                        </div>
                        
                        {resultData.premioTotal && (
                            <div>
                                {/* Mobile Card Layout */}
                                <div className="md:hidden bg-white rounded-lg p-4 mb-3 text-primary">
                                    <div className="flex justify-between items-center">
                                        <span className="font-bold text-sm">Conceito:</span>
                                        <span className="font-semibold">Prémio Total</span>
                                    </div>
                                    <div className="flex justify-between items-center mt-2">
                                        <span className="font-bold text-sm">Valor:</span>
                                        <span className="font-semibold">
                                            {formatCurrency(resultData.premioTotal)} €
                                        </span>
                                    </div>
                                </div>
                                
                                {/* Desktop Table Row */}
                                <div className="hidden md:grid mb-1 grid-cols-2 text-center gap-1 font-bold text-primary">
                                    <div className="bg-white p-3">Prémio Total</div>
                                    <div className="bg-white p-3">
                                        {formatCurrency(resultData.premioTotal)} €
                                    </div>
                                </div>
                            </div>
                        )}
                        {resultData.custpApolice && (
                            <div>
                                {/* Mobile Card Layout */}
                                <div className="md:hidden bg-white rounded-lg p-4 mb-3 text-primary">
                                    <div className="flex justify-between items-center">
                                        <span className="font-bold text-sm">Conceito:</span>
                                        <span className="font-semibold">Custo Apólice</span>
                                    </div>
                                    <div className="flex justify-between items-center mt-2">
                                        <span className="font-bold text-sm">Valor:</span>
                                        <span className="font-semibold">
                                            {formatCurrency(resultData.custpApolice)} €
                                        </span>
                                    </div>
                                </div>
                                
                                {/* Desktop Table Row */}
                                <div className="hidden md:grid mb-1 grid-cols-2 text-center gap-1 font-bold text-primary">
                                    <div className="bg-white p-3">Custo Apólice</div>
                                    <div className="bg-white p-3">
                                        {formatCurrency(resultData.custpApolice)} €
                                    </div>
                                </div>
                            </div>
                        )}
                        {resultData.inem && (
                            <div>
                                {/* Mobile Card Layout */}
                                <div className="md:hidden bg-white rounded-lg p-4 mb-3 text-primary">
                                    <div className="flex justify-between items-center">
                                        <span className="font-bold text-sm">Conceito:</span>
                                        <span className="font-semibold">INEM</span>
                                    </div>
                                    <div className="flex justify-between items-center mt-2">
                                        <span className="font-bold text-sm">Valor:</span>
                                        <span className="font-semibold">
                                            {formatCurrency(resultData.inem)} €
                                        </span>
                                    </div>
                                </div>
                                
                                {/* Desktop Table Row */}
                                <div className="hidden md:grid mb-1 grid-cols-2 text-center gap-1 font-bold text-primary">
                                    <div className="bg-white p-3">INEM</div>
                                    <div className="bg-white p-3">
                                        {formatCurrency(resultData.inem)} €
                                    </div>
                                </div>
                            </div>
                        )}
                    </section>
                </>
            )}
            <div className="mt-4 pb-8 md:pb-12 text-center px-4">
                <ContactRequestButton contact={contact} />
                <Button
                    type="button"
                    onClick={props.onPrint}
                    className="m-2 md:m-8 bg-primary hover:bg-primary-hover text-white p-3 md:p-4 text-base md:text-1xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                >
                    Imprimir Simulação
                </Button>
                <Button
                    type="button"
                    onClick={() => {
                        if (props.onNewSimulation) {
                            props.onNewSimulation();
                        }
                        window.scrollTo({ top: 0, behavior: 'smooth' });
                    }}
                    className="m-2 md:m-8 bg-accent hover:bg-accent-hover text-accent-foreground p-3 md:p-4 text-base md:text-1xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                >
                    Nova Simulação
                </Button>
            </div>
        </div>
    );
});

export default PrintableVPResult;
