import React from "react";
import { FaCheck, FaPlus, FaSortDown } from "react-icons/fa";
import Checkbox from "@/Components/Checkbox";
import { Button } from "@headlessui/react";
import ContactPreferenceModal, { useContactPreference, ContactRequestButton } from "./ContactPreferenceModal";
import { toggleHealthOption, splitHealthOptionals } from "@/lib/healthOptionSelection";
import { healthCoverageLines, formatHealthPremium } from "@/lib/healthCoverageCatalog";
import { healthPlanBasePremium } from "@/lib/healthPlanPremium";

// Uma linha de cobertura opcional. A linha INTEIRA é o comando: o conteúdo vive
// dentro de um <label> ligado à caixa de seleção, por isso clicar no nome da
// cobertura, no capital ou no espaço em branco da linha alterna a seleção — e
// não apenas nos 26x26 px da caixa, que era o que fazia parecer que "não dá
// para selecionar a cobertura" (LF-100172).
//
// Uma cobertura da API pode valer VÁRIAS linhas comerciais (o código 23 são
// quatro, o código 4 são duas) — continua a ser UMA cobertura e UM prémio, que
// é como a Real Vida a vende. Os nomes vêm do catálogo
// (`@/lib/healthCoverageCatalog`, LF-100302), nunca do campo `descricao` da
// API, que é a etiqueta interna da seguradora («Cmp Saude 2»).
//
// CADA LINHA COMERCIAL TEM A SUA CAIXA (LF-100303). Uma caixa só na primeira
// linha e nenhuma nas outras lia-se como «quatro coberturas, três
// indisponíveis»: o cliente marcou «Morte por Acidente», viu «Ambulatório em
// Caso de Acidente» por baixo sem caixa e reportou que «a cobertura de baixo
// também está a ser selecionada» — não tinha como saber que era a mesma. O
// simulador da própria Real Vida, que ele tinha aberto ao lado, desenha uma
// caixa por linha e marcar uma marca o grupo. É isso que se faz aqui: N caixas,
// TODAS ligadas à MESMA chave de opção, todas a espelhar o mesmo estado, e
// qualquer uma delas alterna o grupo inteiro. A ligação passa a ser VISÍVEL
// (as caixas marcam-se juntas) em vez de implícita (a ausência de caixa).
//
// O que NÃO muda: a seleção continua a ser uma chave só (`toggleHealthOption`,
// a matriz de exclusões) e o prémio soma-se UMA vez por cobertura — as N caixas
// são N vistas do mesmo bit, não N opções. `healthCoverageLinesGrouped.test.mjs`
// prova as duas coisas contra uma implementação com estado por linha.
//
// Acessibilidade: cada caixa tem como nome a SUA linha (o <label for> de cada
// uma); o facto de serem uma cobertura só anuncia-se pelo <fieldset> com uma
// <legend> só para leitores de ecrã, que diz que marcar uma marca todas. Uma
// caixa única com o nome das quatro linhas concatenadas era o que havia antes.
//
// O `id` deriva da chave da opção devolvida pela API (`tipo-código-capital`),
// única entre os três planos mostrados ao mesmo tempo; nas coberturas de várias
// linhas leva ainda o número da linha (`-linha-N`), para que cada <label for>
// aponte para a SUA caixa. Um `id` pelo índice da linha colidiria entre cartões
// e partiria o `htmlFor` em silêncio, que é exatamente a classe de erro que
// isto corrige.
//
// Geometria: o contentor da linha (label ou fieldset) tem as MESMAS classes
// (`p-2 pl-8 pr-2 relative`) e os <p> do texto as mesmas de sempre; as caixas
// são `absolute`, fora do fluxo, por isso o ritmo vertical do texto não mexe.
const CHECKBOX_CLASSES = "absolute bg-gray-100 p-3 checked:bg-lf-orange text-accent-ink focus:ring-lf-orange";

const CoverageLineText = ({ linha, i }) => (
    <>
        <p
            className={`font-light break-words ${
                i > 0 ? "pt-2" : linha.detalhe ? "pt-1" : "pt-3"
            }`}
        >
            {linha.nome}
        </p>
        {linha.detalhe && (
            <p
                className="break-words"
                style={{
                    fontSize: 10,
                }}
            >
                {linha.detalhe}
            </p>
        )}
    </>
);

const OptionalCoverageRow = ({ item, planKey, onOptionalToggle }) => {
    const inputId = `cobertura-${item.key}`;
    const toggle = () => onOptionalToggle && onOptionalToggle(item.key, planKey);

    if (item.linhas.length === 1) {
        return (
            <label
                htmlFor={inputId}
                className="block p-2 pl-8 pr-2 relative cursor-pointer"
            >
                <Checkbox
                    id={inputId}
                    checked={item.isSelected}
                    onChange={toggle}
                    className={`left-0 top-4 ${CHECKBOX_CLASSES}`}
                ></Checkbox>
                <CoverageLineText linha={item.linhas[0]} i={0} />
            </label>
        );
    }

    // Várias linhas comerciais, uma cobertura: uma caixa por linha, todas a
    // mesma opção. `min-w-0` porque um <fieldset> nasce com
    // `min-inline-size: min-content` e sairia da coluna do cartão com um nome
    // comprido; o resto das classes é o que a linha simples tem.
    const nomes = item.linhas.map((linha) => linha.nome);
    return (
        <fieldset className="block min-w-0 p-2 pl-8 pr-2 relative">
            <legend className="sr-only">
                {`Cobertura única com ${item.linhas.length} linhas — marcar uma marca todas: ${nomes.join(", ")}`}
            </legend>
            {item.linhas.map((linha, i) => {
                const lineId = `${inputId}-linha-${i + 1}`;
                return (
                    <label
                        key={i}
                        htmlFor={lineId}
                        className="block relative cursor-pointer"
                    >
                        <Checkbox
                            id={lineId}
                            checked={item.isSelected}
                            onChange={toggle}
                            className={`-left-8 top-2 ${CHECKBOX_CLASSES}`}
                        ></Checkbox>
                        <CoverageLineText linha={linha} i={i} />
                    </label>
                );
            })}
        </fieldset>
    );
};

const CardResult = ({ name, mandatory, optional, optional2, monthlyPremium, planType, onOptionalToggle, frequency, onFrequencyChange, melhorOpcao }) => {
    const planKey = planType === 40 ? 'simples' : planType === 41 ? 'completo' : 'total';
    const displayPremium = frequency === 'annual' ? monthlyPremium * 12 : monthlyPremium;

    return (
        <div className="p-2">
            <div className={`bg-accent rounded-3xl ${melhorOpcao ? 'ring-4 ring-lf-orange ring-offset-2' : ''}`}>
                {/* LF-100328 — a 320 px o cabeçalho tem ~250 px: o nome do plano,
                    o «Recomendado» e um prémio de 7 dígitos («1.028.806,58 €») não
                    cabem lado a lado. Com `flex-wrap` o prémio desce para a linha
                    de baixo (encostado à direita por `ml-auto`) em vez de sair do
                    cartão. Medido em tests/js/healthTotalCabeEmTelemovel. */}
                <div className="p-4 pl-6 relative">
                    <div className="flex flex-wrap justify-between gap-2">
                        <div className="flex flex-col space-y-2">
                            <div className="flex flex-wrap items-center gap-2">
                                <p className="text-2xl">
                                    <b>{name}</b>
                                </p>
                                {melhorOpcao && (
                                    <span className="bg-lf-orange text-white text-xs px-2 py-1 rounded-full font-bold">
                                        Recomendado
                                    </span>
                                )}
                            </div>
                            <p>
                                <small className="cursor-pointer text-xs  bg-white p-2 rounded-full text-primary">
                                    Saiba mais
                                </small>
                            </p>
                        </div>

                        <div className="flex flex-col space-y-2 ml-auto">
                            <span className="font-bold text-primary bg-white p-1 px-2 text-lg rounded-lg">
                                <b>{formatHealthPremium(displayPremium)}</b>
                            </span>
                            <div
                                className="cursor-pointer text-white flex justify-end text-xs rounded-full"
                                onClick={() => onFrequencyChange && onFrequencyChange(frequency === 'monthly' ? 'annual' : 'monthly')}
                            >
                                {frequency === 'monthly' ? 'Mensal' : 'Anual'} <FaSortDown />
                            </div>
                        </div>
                    </div>
                </div>
                {/* LF-100328 — padding menor abaixo de `sm`: a 320 px, com `p-6` aqui
                    e `p-2` na linha, cada linha ficava com 224 px úteis e não cabiam
                    «Hospitalização» + «100.000 €» nem o «Sem limite» ao lado do nome
                    (as quantias partiam-se e os valores entravam no padding). */}
                <div className="bg-white p-3 sm:p-6 text-primary rounded-3xl">
                    {mandatory.map((item, i) => {
                        return (
                            <div
                                key={i}
                                className="flex justify-between items-center gap-2 border-b-2 px-1 py-2 sm:p-2 border-primary"
                            >
                                <span className="font-light flex-1 break-words">
                                    {item.l}
                                </span>
                                {/* LF-100318. O valor pode quebrar linha (alinhado à
                                    direita); o nome (sem `min-w-0`) nunca fica mais estreito
                                    do que a sua palavra mais comprida. Com o
                                    valor `whitespace-nowrap flex-shrink-0`, «8 consultas,
                                    2 exames e 2 análises por ano» media mais do que a linha
                                    inteira e o nome ficava com 0 px (letras empilhadas,
                                    scroll horizontal) — a 375 px e também em ecrã largo,
                                    onde o cartão é uma de três colunas. Os valores curtos
                                    («50.000 €») continuam numa linha só. */}
                                <span className="font-bold text-right">{item.r}</span>
                            </div>
                        );
                    })}
                    {/* Um título de grupo sem nada por baixo é uma promessa por
                        cumprir: no Total o grupo «Ambulatório» ficou vazio, porque
                        essas coberturas passaram para as incluídas lá em cima
                        (LF-100173). Cada grupo — e a secção inteira — só aparece se
                        tiver linhas. */}
                    {(optional.length > 0 || optional2.length > 0) && (
                        <>
                            <div className="w-full pb-4 mt-4">
                                <div className="bg-lf-blue text-white p-3 md:p-4 text-xs md:text-sm font-bold rounded-full w-full md:w-1/4 text-center">
                                    Opcionais
                                </div>
                            </div>
                            <div className="bg-primary p-4 text-primary rounded-3xl">
                                {optional.length > 0 && (
                                    <>
                                        <div className="text-accent-ink">
                                            <span>Ambulatório</span>
                                        </div>
                                        <div className="w-full text-white ">
                                            {optional.map((item, i) => (
                                                <OptionalCoverageRow
                                                    key={i}
                                                    item={item}
                                                    planKey={planKey}
                                                    onOptionalToggle={onOptionalToggle}
                                                />
                                            ))}
                                        </div>
                                    </>
                                )}

                                {optional2.length > 0 && (
                                    <>
                                        <div className="text-accent-ink">
                                            <span>Estomatologia / Rede Dentária</span>
                                        </div>
                                        <div className="w-full text-white ">
                                            {optional2.map((item, i) => (
                                                <OptionalCoverageRow
                                                    key={i}
                                                    item={item}
                                                    planKey={planKey}
                                                    onOptionalToggle={onOptionalToggle}
                                                />
                                            ))}
                                        </div>
                                    </>
                                )}
                            </div>
                        </>
                    )}
                </div>
            </div>
        </div>
    );
};

export default function SimulatorHealthResult({ data, simulationToken, isPublic = false, onNewSimulation }) {
    // LF-100310 — modal temporizado + botão «Quero ser contactado», só no público.
    const contact = useContactPreference(isPublic ? simulationToken : null);
    // Map API plan types to display names
    const planTypeMap = {
        40: 'SIMPLES',
        41: 'COMPLETO',
        42: 'TOTAL'
    };

    // Initialize all optionals as unselected by default (no optionals selected)
    const initializeSelectedOptionals = () => {
        return { simples: new Set(), completo: new Set(), total: new Set() };
    };

    // State to track selected optional coverages for each plan
    const [selectedOptionals, setSelectedOptionals] = React.useState(initializeSelectedOptionals);

    // State to track frequency (monthly or annual)
    const [frequency, setFrequency] = React.useState('monthly');

    const handleFrequencyChange = (newFrequency) => {
        setFrequency(newFrequency);
    };

    // Process API data to extract plans
    const processPlans = () => {
        if (!data || !data.opcoesPlano) {
            return {
                simples: null,
                completo: null,
                total: null
            };
        }

        const plans = {
            simples: null,
            completo: null,
            total: null
        };

        data.opcoesPlano.forEach(plan => {
            // A lista `coberturasOpcionais` da API não é toda vendável: no Total
            // oito destas dez coberturas JÁ ESTÃO no prémio do plano, e o ecrã
            // deixava o cliente marcá-las e pagá-las uma segunda vez
            // (LF-100173 §8 pergunta 4). `splitHealthOptionals` separa as duas
            // coisas UMA VEZ, e tanto o preço como o ecrã leem daqui: se só o
            // ecrã as tirasse, uma seleção antiga continuava a somar; se só o
            // preço as ignorasse, o cliente marcava caixas que não faziam nada.
            const { opcionais: coberturasVendaveis, incluidas: coberturasIncluidas } =
                splitHealthOptionals(plan.tipo, plan.coberturasOpcionais);

            // Prémio anual do plano sem opcionais, tal como a API o devolve
            // (`premioTotal`: já com o desconto de agregado e com os encargos
            // legais — INEM 5 % + Imposto do Selo 2,5 %). É o valor que o
            // simulador da própria Real Vida mostra e o que o cliente paga.
            //
            // Somar as obrigatórias — o que estava aqui — dava ao Total o preço
            // do COMPLETO: 33,66 €/mês em vez de 100,45 €. É o mesmo defeito que
            // o resto deste PR corrige do outro lado: a API lista no Total as
            // obrigatórias do Completo e cobra ~3× mais, porque o plano contém
            // mais do que lista. Aqui isso fazia-o parecer barato; do outro lado
            // fazia-nos vender-lhe o que ele já tem.
            const basePremium = healthPlanBasePremium(plan, data);

            // Get plan type key
            const planKey = plan.tipo === 40 ? 'simples' : plan.tipo === 41 ? 'completo' : 'total';

            // Calculate current premium: base + selected optionals
            const selectedOptionalsPremium = coberturasVendaveis.reduce((sum, cov) => {
                const covKey = `${plan.tipo}-${cov.codigo}-${cov.capital || '0'}`;
                if (selectedOptionals[planKey].has(covKey)) {
                    return sum + (cov.premioTotal || 0);
                }
                return sum;
            }, 0);

            const currentPremium = basePremium + selectedOptionalsPremium;
            const monthlyPremium = currentPremium / 12;

            // Coberturas obrigatórias: uma linha de ecrã por LINHA COMERCIAL.
            // O catálogo é que dá o nome e o capital (LF-100302); o `capital: 0`
            // da API não é «sem limite», é o campo não vir — quando o catálogo
            // não souber o valor, a linha fica sem nada à direita, porque uma
            // afirmação errada é pior do que uma ausência.
            //
            // As INCLUÍDAS entram nesta mesma lista, a seguir às que a API
            // declara. Não é um pormenor de arrumação: o Total INCLUI o que o
            // Completo vende à parte, e é isso que o torna o plano caro. Apagar
            // as linhas do ecrã fazia o Total parecer o plano que oferece MENOS
            // — o contrário da verdade, e a leitura que um cliente faria de uma
            // coluna mais curta. Ficam onde já estão as outras incluídas, com a
            // mesma forma: nome à esquerda, capital à direita, sem caixa de
            // seleção e sem preço. Que é o que elas são.
            const mandatory = [...(plan.coberturasObrigatorias || []), ...coberturasIncluidas].flatMap(cov =>
                healthCoverageLines(plan.tipo, cov).linhas.map(linha => ({
                    l: linha.nome,
                    r: linha.detalhe
                }))
            );

            const optional = [];
            const optional2 = [];

            coberturasVendaveis.forEach(cov => {
                const desc = (cov.descricao || '').toUpperCase();
                const code = cov.codigo;
                const capital = cov.capital || 0;
                const covKey = `${plan.tipo}-${code}-${capital}`;
                const isSelected = selectedOptionals[planKey].has(covKey);

                const coverage = {
                    linhas: healthCoverageLines(plan.tipo, cov).linhas,
                    key: covKey,
                    isSelected,
                    premium: cov.premioTotal || 0,
                    monthlyPremium: (cov.premioTotal || 0) / 12
                };

                // Group by category: Ambulatório vs Estomatologia / Rede Dentária
                // Use API description to determine category
                if (desc.includes('ESTOMATOLOGIA') ||
                    desc.includes('DENTINET') ||
                    code === 43 || // ESTOMATOLOGIA
                    code === 45) { // DENTINET
                    optional2.push(coverage);
                } else {
                    // All other optionals go in Ambulatório section
                    optional.push(coverage);
                }
            });

            const planData = {
                monthlyPremium,
                basePremium,
                mandatory,
                optional,
                optional2,
                planType: plan.tipo,
                rawPlan: plan,
                melhorOpcao: plan.melhorOpcao || false,
                premioComercial: plan.premioComercial || 0,
                premioTotal: plan.premioTotal || 0
            };

            if (plan.tipo === 40) {
                plans.simples = planData;
            } else if (plan.tipo === 41) {
                plans.completo = planData;
            } else if (plan.tipo === 42) {
                plans.total = planData;
            }
        });

        return plans;
    };

    // Handle optional coverage toggle. All the product rules live in
    // toggleHealthOption: at most one capital per coverage (LF-213) and the
    // Real Vida exclusion matrix — which coverages exclude each other and the
    // Reforço de Ambulatório's dependency on Ambulatório 2.000 € (LF-100172,
    // matriz em LF-100173 §5). This is the ONLY place those rules are applied:
    // the selection never leaves the browser, so nothing downstream can refuse
    // a combination Real Vida does not sell.
    const handleOptionalToggle = (coverageKey, planKey) => {
        setSelectedOptionals(prev => ({
            ...prev,
            [planKey]: toggleHealthOption(prev[planKey], coverageKey)
        }));
    };

    const processedPlans = processPlans();

    // Check if we have valid API data
    const hasValidData = data && data.opcoesPlano && data.opcoesPlano.length > 0;
    const hasAnyPlan = processedPlans.simples || processedPlans.completo || processedPlans.total;

    // If no valid data from API, show error message instead of dummy data
    if (!hasValidData || !hasAnyPlan) {
        return (
            <section className="pt-8 md:pt-16 lg:pt-32 pb-8 md:pb-12 px-4 md:px-8 lg:px-20 bg-gradient-to-br from-lf-blue to-lf-light-blue">
                <section className="flex justify-center">
                    <div className="w-full text-center mb-8">
                        <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                            RESULTADOS DA SIMULAÇÃO
                        </span>
                    </div>
                </section>
                <div className="bg-white rounded-3xl p-8 md:p-12 text-center max-w-2xl mx-auto">
                    <p className="text-primary text-xl md:text-2xl font-bold mb-4">
                        Dados não disponíveis
                    </p>
                    <p className="text-gray-600 text-base md:text-lg">
                        Não foi possível obter os dados da simulação. Por favor, tente novamente.
                    </p>
                </div>
            </section>
        );
    }

    return (
        <>
            <section className="pt-8 md:pt-16 lg:pt-32 pb-8 md:pb-12 px-4 md:px-8 lg:px-20 bg-gradient-to-br from-lf-blue to-lf-light-blue">
                <section className="flex justify-center mb-8">
                    <div className="w-full text-center">
                        <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                            RESULTADOS DA SIMULAÇÃO
                        </span>
                    </div>
                </section>
                <section className="mb-8 md:mb-18 mt-2 text-center text-accent-ink text-lg md:text-xl lg:text-1xl">
                    Seguro de saúde para <b>{data?.numberOfPeople || 1} {data?.numberOfPeople === 1 ? 'pessoa' : 'pessoas'}</b>
                </section>
                <section className="text-white p-2 md:p-4 mt-4 w-full">
                    {/* Três colunas só a partir de `xl`, 1280 px (LF-100318). Com
                        `md`, a 768 px cada linha de cobertura ficava com ~160 px
                        úteis e a 1024 px com ~200: ao lado de «Hospitalização» ou
                        «Ambulatório» não cabia o valor, e «50.000 €» partia-se em
                        duas linhas (medido em tests/js/healthTotalCabeEmTelemovel).
                        Abaixo de 1280 px os cartões empilham-se, como no telemóvel.
                        Medido na revisão do PR #379: com `lg` (1024 px) quatro
                        quantias partem-se («100.000 €» fica «100.000» / «€»); com
                        o valor em `text-sm` continua uma partida a 1024; com um
                        espaço não separável antes do «€» o valor deixa de partir
                        mas sai da linha. Três colunas limpas só a partir de
                        ~1088 px. */}
                    <div className="grid mb-4 grid-cols-1 xl:grid-cols-3 gap-2 xl:gap-1 font-bold">
                        {processedPlans.simples && (
                            <CardResult
                                name="Simples"
                                mandatory={processedPlans.simples.mandatory}
                                optional={processedPlans.simples.optional}
                                optional2={processedPlans.simples.optional2}
                                monthlyPremium={processedPlans.simples.monthlyPremium}
                                planType={processedPlans.simples.planType}
                                onOptionalToggle={handleOptionalToggle}
                                frequency={frequency}
                                onFrequencyChange={handleFrequencyChange}
                                melhorOpcao={processedPlans.simples.melhorOpcao}
                            />
                        )}

                        {processedPlans.completo && (
                            <CardResult
                                name="Completo"
                                mandatory={processedPlans.completo.mandatory}
                                optional={processedPlans.completo.optional}
                                optional2={processedPlans.completo.optional2}
                                monthlyPremium={processedPlans.completo.monthlyPremium}
                                planType={processedPlans.completo.planType}
                                onOptionalToggle={handleOptionalToggle}
                                frequency={frequency}
                                onFrequencyChange={handleFrequencyChange}
                                melhorOpcao={processedPlans.completo.melhorOpcao}
                            />
                        )}

                        {processedPlans.total && (
                            <CardResult
                                name="TOTAL"
                                mandatory={processedPlans.total.mandatory}
                                optional={processedPlans.total.optional}
                                optional2={processedPlans.total.optional2}
                                monthlyPremium={processedPlans.total.monthlyPremium}
                                planType={processedPlans.total.planType}
                                onOptionalToggle={handleOptionalToggle}
                                frequency={frequency}
                                onFrequencyChange={handleFrequencyChange}
                                melhorOpcao={processedPlans.total.melhorOpcao}
                            />
                        )}
                    </div>
                </section>

                {/* Discounts Section */}
                {data?.descontos && data.descontos.length > 0 && (
                    <section className="mb-8 md:mb-12">
                        <div className="w-full text-center mb-4">
                            <span className="uppercase font-black text-xl md:text-2xl lg:text-3xl text-primary">
                                DESCONTOS DISPONÍVEIS
                            </span>
                        </div>
                        <div className="bg-white rounded-3xl p-4 md:p-8">
                            <div className="grid grid-cols-1 md:grid-cols-3 gap-4 text-center">
                                {data.descontos.map((desconto, index) => (
                                    <div key={index} className="bg-accent rounded-2xl p-4 text-accent-foreground">
                                        <div className="text-2xl md:text-3xl font-bold mb-2">
                                            {(desconto.value * 100).toFixed(1)}%
                                        </div>
                                        <div className="text-sm md:text-base">
                                            {desconto.numberOfProducts === 2
                                                ? '2 Produtos'
                                                : desconto.numberOfProducts === 3
                                                ? '3 Produtos'
                                                : '4 Produtos'}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </section>
                )}

                <div className="w-full pb-8 text-center uppercase px-4">
                    <ContactRequestButton contact={contact} />
                    <Button
                        onClick={() => {
                            window.print();
                        }}
                        className="m-2 md:m-8 bg-primary hover:bg-primary-hover text-white p-3 md:p-4 text-base md:text-1xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                    >
                        Imprimir Simulação
                    </Button>
                    <Button
                        onClick={() => {
                            if (onNewSimulation) {
                                onNewSimulation();
                            }
                            window.scrollTo({ top: 0, behavior: 'smooth' });
                        }}
                        className="m-2 md:m-8 bg-accent hover:bg-accent-hover text-accent-foreground p-3 md:p-4 text-base md:text-1xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                    >
                        Nova Simulação
                    </Button>
                </div>
            </section>
            {contact.enabled && <ContactPreferenceModal {...contact.modalProps} />}
        </>
    );
}
