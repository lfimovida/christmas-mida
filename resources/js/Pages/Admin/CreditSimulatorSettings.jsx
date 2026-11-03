import { Head, Link, useForm, usePage } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import axios from "axios";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import CheckboxInput from "@/Components/CheckboxInput";
import TextAreaInput from "@/Components/TextAreaInput";
import InputError from "@/Components/InputError";
import { handleToast } from "@/Components/toast";
import { Plus, Trash2 } from "lucide-react";
import { simDpaPartsToText } from "@/lib/simulationMap";

// LF-264 (A1/A2/A3) — os valores regulatórios do simulador de crédito,
// editáveis sem deploy: escalões de IMT, taxas de Imposto do Selo, e a
// apresentação da TAEG e do custo total.
//
// A TAEG NÃO se escreve aqui: é calculada no servidor a partir dos fluxos do
// crédito. O que se configura é mostrá-la ou não, o exemplo representativo, e
// que encargos entram no cálculo.

const INPUT = "w-full rounded-lg border-neutral-200 text-sm focus:border-primary focus:ring-primary";

const TAEG_CHARGES = [
    {
        key: "seguro_vida",
        label: "Seguro de vida",
        hint: "Prémio mensal cotado. Entra quando o seguro é exigido para conceder o crédito.",
    },
    {
        key: "custos_contratuais",
        label: "Custos contratuais",
        hint: "Comissões bancárias (avaliação, dossier, formalização).",
    },
    {
        key: "dpa",
        label: "DPA / escritura",
        hint: "Custos notariais. O DL 74-A/2017 exclui-os do custo total do crédito — desligado por defeito.",
    },
    {
        key: "imposto_selo_credito",
        label: "Imposto do Selo do crédito",
        hint: "Verba 17.1, sobre o capital mutuado. É um encargo do crédito.",
    },
    {
        key: "impostos_aquisicao",
        label: "IMT e Selo da aquisição",
        hint: "Custo da compra do imóvel, pago com ou sem crédito — desligado por defeito.",
    },
];

const numberOrNull = (v) => (v === "" || v === null || v === undefined ? null : v);

const eur = (v) =>
    typeof v === "number" && isFinite(v)
        ? `${v.toLocaleString("pt-PT", { minimumFractionDigits: 2, maximumFractionDigits: 2 })} €`
        : "—";

// Os valores FISCAIS (escalões + Selo). São estes — e só estes — que a
// confirmação da L&F atesta, por isso é a mudança destes que a faz cair (H-A).
//
// LF-100281 — TUDO passa por aqui como NÚMERO. A fotografia é comparada com
// outra tirada do outro lado da submissão, e os dois lados falam línguas
// diferentes: o formulário guarda o que se escreveu nos campos (`"0.8"`,
// `"6"`), o servidor devolve floats (`0.8`, `6`). Sem esta normalização, o
// `JSON.stringify` de valores iguais dava strings diferentes, `fiscalChanged`
// ficava eternamente verdadeiro, e o aviso âmbar «a confirmação da L&F será
// removida» continuava a falar da tabela que acabara de ser gravada — com a
// pré-visualização a comparar a tabela consigo própria, pedido atrás de pedido.
// Uma fotografia só serve para comparar se as duas forem tiradas na mesma
// unidade.
const fiscalNumber = (v) => (v === "" || v === null || v === undefined ? null : Number(v));

export const fiscalSnapshot = (brackets, selo) =>
    JSON.stringify([
        (brackets || []).map((b) => [fiscalNumber(b.limit), fiscalNumber(b.rate), fiscalNumber(b.abate)]),
        [
            fiscalNumber(selo?.aquisicao_pct),
            fiscalNumber(selo?.credito_pct_ate_5_anos),
            fiscalNumber(selo?.credito_pct_5_ou_mais_anos),
        ],
    ]);

// LF-100232 — DPA composition rows: {bank, parts[]} on the server, {bank, parts: "a + b"} in the form.
const dpaRowsToForm = (rows) =>
    (rows || []).map((row) => ({ bank: row.bank ?? "", parts: simDpaPartsToText(row.parts) }));

/**
 * LF-100281 — TUDO o que esta página guarda sobre o ESTADO DO SERVIDOR, lido da
 * resposta a uma gravação.
 *
 * São três testemunhos, e os três ficam velhos no instante em que a gravação
 * desta mesma página passa:
 *
 *  - `version`: o bloqueio otimista (H-B). O `useForm` fixa-a no primeiro
 *    render e nunca mais a relê — por isso a SEGUNDA gravação seguida vinha com
 *    a versão de antes da primeira e era recusada. Nada ficava mal gravado:
 *    simplesmente não era gravado, e a resposta trazia os valores anteriores,
 *    de modo que quem confirmasse pela resposta concluía o contrário do que
 *    acontecera;
 *  - `fiscal`: a tabela de IMT/Selo que estava EM VIGOR quando a página abriu.
 *    É contra ela que se calcula «esta alteração vai remover a confirmação»
 *    (H-A) — sem a re-armar, o aviso continuava a falar de uma tabela que
 *    entretanto já tinha sido gravada;
 *  - `confirmed`: a confirmação da L&F nessa mesma altura, pela mesma razão.
 *
 * Exportado para os testes: é aqui que o defeito vivia.
 */
export const serverStateFromResponse = (page) => {
    const settings = page?.props?.settings ?? {};
    const version = page?.props?.version;

    return {
        // `null` e não `""` quando a resposta não traz versão nenhuma. O
        // servidor não bloqueia uma submissão com a versão vazia (trata-a como
        // «formulário antigo em cache», e não finge que houve verificação): pôr
        // `""` no formulário DESLIGAVA o bloqueio otimista em silêncio, e quem
        // gravasse a seguir escrevia por cima do trabalho de outra pessoa com a
        // guarda a parecer que estava lá. Uma guarda que falha ABERTA é pior do
        // que não ter guarda nenhuma, porque toda a gente a jusante acredita
        // nela. Quem consome isto tem de manter a versão que já tinha.
        version: version ?? null,
        fiscal: fiscalSnapshot(settings.imt_hpp_continente, settings.selo),
        confirmed: !!settings.imt_confirmed,
    };
};

export default function CreditSimulatorSettings({
    auth,
    settings = {},
    defaults = {},
    meta = {},
    version = "",
    previewValues = [],
    dynamicSettingsEnabled = false,
}) {
    const { flash } = usePage().props;

    const { data, setData, post, transform, processing, errors } = useForm({
        // H-B — a versão que esta página carregou. Se outra pessoa gravar
        // entretanto, o servidor recusa esta submissão em vez de a deixar
        // reverter o trabalho dela em silêncio.
        version,
        imt_hpp_continente: (settings.imt_hpp_continente || []).map((b) => ({
            limit: b.limit ?? "",
            rate: b.rate ?? "",
            abate: b.abate ?? "",
        })),
        imt_confirmed: !!settings.imt_confirmed,
        imt_confirmed_at: settings.imt_confirmed_at ?? "",
        selo: {
            aquisicao_pct: settings.selo?.aquisicao_pct ?? "",
            credito_pct_ate_5_anos: settings.selo?.credito_pct_ate_5_anos ?? "",
            credito_pct_5_ou_mais_anos: settings.selo?.credito_pct_5_ou_mais_anos ?? "",
        },
        euribor_6m: settings["rates.euribor_6m"] ?? "",
        euribor_12m: settings["rates.euribor_12m"] ?? "",
        taeg_enabled: !!settings.taeg_enabled,
        taeg_charges: { ...(settings.taeg_charges || {}) },
        taeg_exemplo_representativo: settings.taeg_exemplo_representativo ?? "",
        show_total_cost_public: !!settings.show_total_cost_public,
        simulador_publico_ativo: settings.simulador_publico_ativo !== false,
        // LF-100232 — edited as "part + part" text per bank; split on submit.
        dpa_composicao: dpaRowsToForm(settings.dpa_composicao),
    });

    useEffect(() => {
        if (flash?.success) handleToast({ message: flash.success, type: "success" });
        if (flash?.error) handleToast({ message: flash.error, type: "error" });
    }, [flash]);

    // ------------------------------------------------------------------- H-A
    // A confirmação da L&F está presa aos valores confirmados. Enquanto o
    // formulário está a ser editado avisamos ANTES de guardar; depois de
    // guardar, o servidor devolve `flash.warning` a dizer que a removeu.
    const loadedFiscal = useRef(fiscalSnapshot(settings.imt_hpp_continente, settings.selo));
    const wasConfirmed = useRef(!!settings.imt_confirmed);
    const currentFiscal = fiscalSnapshot(data.imt_hpp_continente, data.selo);
    const fiscalChanged = currentFiscal !== loadedFiscal.current;
    const confirmationWillDrop = fiscalChanged && wasConfirmed.current && data.imt_confirmed;

    // ------------------------------------------------------------------- M-B
    // Pré-visualização: o IMT que a tabela PROPOSTA daria, ao lado do que a
    // tabela em vigor dá. É o que torna uma tabela errada visível a quem não
    // sabe ler escalões — o cálculo é o do servidor, o mesmo que serve o
    // cliente, não uma segunda cópia do algoritmo aqui.
    const [preview, setPreview] = useState({ state: "idle", rows: [], message: null });
    const previewRequest = useRef(0);

    useEffect(() => {
        if (!fiscalChanged) {
            setPreview({ state: "idle", rows: [], message: null });
            return undefined;
        }

        const ticket = ++previewRequest.current;
        setPreview((p) => ({ ...p, state: "loading" }));

        const timer = setTimeout(() => {
            axios
                .post(route("admin.credit-simulator-settings.preview"), {
                    imt_hpp_continente: data.imt_hpp_continente.map((b) => ({
                        limit: numberOrNull(b.limit),
                        rate: b.rate,
                        abate: numberOrNull(b.abate),
                    })),
                })
                .then((response) => {
                    if (ticket !== previewRequest.current) return;
                    if (response.data?.ok) {
                        setPreview({ state: "ready", rows: response.data.rows || [], message: null });
                    } else {
                        const first = Object.values(response.data?.errors || {})[0];
                        setPreview({
                            state: "invalid",
                            rows: [],
                            message: Array.isArray(first) ? first[0] : first || "A tabela proposta não é válida.",
                        });
                    }
                })
                .catch((error) => {
                    if (ticket !== previewRequest.current) return;
                    const bag = error.response?.data?.errors || {};
                    const first = Object.values(bag)[0];
                    setPreview({
                        state: "invalid",
                        rows: [],
                        message: Array.isArray(first)
                            ? first[0]
                            : first || "Não foi possível pré-visualizar esta tabela.",
                    });
                });
        }, 500);

        return () => clearTimeout(timer);
    }, [currentFiscal, fiscalChanged]);

    const setBracket = (index, key, value) =>
        setData(
            "imt_hpp_continente",
            data.imt_hpp_continente.map((row, i) => (i === index ? { ...row, [key]: value } : row))
        );

    const addBracket = () =>
        setData("imt_hpp_continente", [...data.imt_hpp_continente, { limit: "", rate: "", abate: "" }]);

    const removeBracket = (index) =>
        setData(
            "imt_hpp_continente",
            data.imt_hpp_continente.filter((_, i) => i !== index)
        );

    const setDpaRow = (index, key, value) =>
        setData(
            "dpa_composicao",
            data.dpa_composicao.map((row, i) => (i === index ? { ...row, [key]: value } : row))
        );

    const addDpaRow = () => setData("dpa_composicao", [...data.dpa_composicao, { bank: "", parts: "" }]);

    const removeDpaRow = (index) =>
        setData(
            "dpa_composicao",
            data.dpa_composicao.filter((_, i) => i !== index)
        );

    // A blank parts cell reaches the server as [] and fails "min:1"; any
    // per-part error is shown on the same cell.
    const dpaError = (i, key) =>
        key === "parts"
            ? errors[`dpa_composicao.${i}.parts`] ||
              Object.entries(errors).find(([k]) => k.startsWith(`dpa_composicao.${i}.parts.`))?.[1]
            : errors[`dpa_composicao.${i}.${key}`];

    const restoreDefaults = () => {
        setData({
            ...data,
            imt_hpp_continente: (defaults.imt_hpp_continente || []).map((b) => ({
                limit: b.limit ?? "",
                rate: b.rate ?? "",
                abate: b.abate ?? "",
            })),
            selo: { ...(defaults.selo || {}) },
        });
    };

    const submit = (e) => {
        e.preventDefault();
        // Campos vazios significam "sem limite" / "taxa única", e o servidor
        // espera null — não "". A transformação é feita aqui, no envio, para
        // que o formulário continue a mostrar campos vazios.
        transform((payload) => ({
            ...payload,
            imt_hpp_continente: payload.imt_hpp_continente.map((b) => ({
                limit: numberOrNull(b.limit),
                rate: b.rate,
                abate: numberOrNull(b.abate),
            })),
            imt_confirmed_at: payload.imt_confirmed ? payload.imt_confirmed_at || null : null,
        }));
        post(route("admin.credit-simulator-settings.update"), {
            preserveScroll: true,
            // LF-100281 — a gravação passou: tudo o que esta página guardava
            // sobre o estado do servidor acabou de ficar velho. Re-armar a
            // partir da RESPOSTA (e não dos props do primeiro carregamento) é o
            // que permite gravar duas vezes seguidas sem recarregar — antes, a
            // segunda gravação ia com a versão de antes da primeira, era
            // recusada pelo bloqueio otimista, e a resposta trazia os valores
            // anteriores a quem estivesse a confirmar pela resposta.
            onSuccess: (page) => {
                const server = serverStateFromResponse(page);
                // `?? current.version`: uma resposta sem versão não pode
                // desligar o bloqueio otimista — mantém-se a que já cá estava,
                // e a submissão seguinte é recusada em vez de passar por cima.
                setData((current) => ({ ...current, version: server.version ?? current.version }));
                loadedFiscal.current = server.fiscal;
                wasConfirmed.current = server.confirmed;
            },
            onError: (formErrors) =>
                handleToast({
                    // A recusa por desactualização não é "verifique os valores":
                    // os valores estão bons, o que está velho é a página. Dizer
                    // a frase errada aqui é o que manda a pessoa procurar um
                    // campo marcado a vermelho que não existe.
                    message: formErrors?.version || "Verifique os valores assinalados.",
                    type: "error",
                }),
        });
    };

    const bracketError = (index, field) => errors[`imt_hpp_continente.${index}.${field}`];

    return (
        <>
            <Head title="Simulador de Crédito — Valores" />
            <AuthenticatedLayout user={auth.user} news={false}>
                <div className="py-6 sm:py-12">
                    <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                        <div className="bg-white rounded-lg shadow-sm p-6">
                            <div className="flex flex-wrap items-start justify-between gap-3 mb-2">
                                <h2 className="text-2xl font-bold text-primary">Simulador de Crédito — Valores</h2>
                                <div className="flex gap-4 shrink-0 text-sm text-primary font-semibold underline underline-offset-2">
                                    {dynamicSettingsEnabled && <Link href={route("admin.dynamic-settings.index")}>Propostas</Link>}
                                    <Link href={route("admin.credit-simulator-settings.history")}>Ver Histórico</Link>
                                </div>
                            </div>
                            <p className="text-sm text-neutral-700 mb-2">
                                Os valores usados pelo simulador público e pelo simulador interno. Alterar aqui muda o
                                que os clientes veem imediatamente, sem deploy.
                            </p>
                            <p className="text-sm text-neutral-600 mb-6">
                                {meta?.updated_at ? (
                                    <>
                                        Última atualização: <span className="font-semibold">{meta.updated_at}</span>
                                        {meta.updated_by ? (
                                            <>
                                                {" "}por <span className="font-semibold">{meta.updated_by}</span>
                                            </>
                                        ) : null}
                                        .
                                    </>
                                ) : (
                                    <>Ainda nunca foram editados — estão em uso os valores de origem.</>
                                )}
                            </p>

                            {/* H-A — "guardado, MAS a confirmação foi removida". */}
                            {flash?.warning && (
                                <div className="mb-6 p-4 rounded-lg bg-amber-50 border border-amber-300 text-sm text-amber-900 leading-relaxed">
                                    {flash.warning}
                                </div>
                            )}

                            {/* H-B — submissão recusada por estar desatualizada. */}
                            {errors.version && (
                                <div className="mb-6 p-4 rounded-lg bg-red-50 border border-red-300 text-sm text-red-800 leading-relaxed">
                                    {errors.version}{" "}
                                    <Link
                                        href={route("admin.credit-simulator-settings.index")}
                                        className="font-semibold underline underline-offset-2"
                                    >
                                        Recarregar agora
                                    </Link>
                                    .
                                </div>
                            )}

                            <form onSubmit={submit} className="space-y-8">
                                {/* ------------------------------------------------ IMT */}
                                <section className="border-b border-neutral-100 pb-8">
                                    <h3 className="text-lg font-semibold text-primary mb-1">
                                        IMT — habitação própria e permanente (Continente)
                                    </h3>
                                    <p className="text-sm text-neutral-700 mb-4">
                                        Um escalão por linha, com limites crescentes. O último escalão fica{" "}
                                        <strong>sem limite</strong> (aplica-se a tudo acima do anterior). Deixe a
                                        parcela a abater vazia nos escalões de taxa única.
                                    </p>

                                    <div className="overflow-x-auto">
                                        <table className="w-full min-w-[560px] text-sm">
                                            <thead>
                                                <tr className="text-left text-primary uppercase text-xs">
                                                    <th className="pb-2 pr-3">Limite superior (€)</th>
                                                    <th className="pb-2 pr-3">Taxa (%)</th>
                                                    <th className="pb-2 pr-3">Parcela a abater (€)</th>
                                                    <th className="pb-2 w-10"></th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {data.imt_hpp_continente.map((row, i) => {
                                                    const isLast = i === data.imt_hpp_continente.length - 1;
                                                    return (
                                                        <tr key={i} className="align-top">
                                                            <td className="py-1 pr-3">
                                                                <input
                                                                    type="number"
                                                                    step="0.01"
                                                                    min="0"
                                                                    className={INPUT}
                                                                    placeholder={isLast ? "sem limite" : ""}
                                                                    value={row.limit}
                                                                    onChange={(e) => setBracket(i, "limit", e.target.value)}
                                                                />
                                                                <InputError message={bracketError(i, "limit")} className="mt-1" />
                                                            </td>
                                                            <td className="py-1 pr-3">
                                                                <input
                                                                    type="number"
                                                                    step="0.01"
                                                                    min="0"
                                                                    className={INPUT}
                                                                    value={row.rate}
                                                                    onChange={(e) => setBracket(i, "rate", e.target.value)}
                                                                />
                                                                <InputError message={bracketError(i, "rate")} className="mt-1" />
                                                            </td>
                                                            <td className="py-1 pr-3">
                                                                <input
                                                                    type="number"
                                                                    step="0.01"
                                                                    min="0"
                                                                    className={INPUT}
                                                                    placeholder="taxa única"
                                                                    value={row.abate}
                                                                    onChange={(e) => setBracket(i, "abate", e.target.value)}
                                                                />
                                                                <InputError message={bracketError(i, "abate")} className="mt-1" />
                                                            </td>
                                                            <td className="py-1">
                                                                <button
                                                                    type="button"
                                                                    onClick={() => removeBracket(i)}
                                                                    title="Remover escalão"
                                                                    className="p-2 text-red-600 hover:bg-red-50 rounded-lg"
                                                                >
                                                                    <Trash2 className="w-4 h-4" />
                                                                </button>
                                                            </td>
                                                        </tr>
                                                    );
                                                })}
                                            </tbody>
                                        </table>
                                    </div>
                                    <InputError message={errors.imt_hpp_continente} className="mt-2" />

                                    <div className="flex flex-wrap gap-3 mt-4">
                                        <SecondaryButton type="button" onClick={addBracket}>
                                            <Plus className="w-4 h-4 mr-1" /> Adicionar escalão
                                        </SecondaryButton>
                                        <SecondaryButton type="button" onClick={restoreDefaults}>
                                            Repor tabela e Selo de origem
                                        </SecondaryButton>
                                    </div>

                                    {/* ------------------------------------ M-B: antes/depois */}
                                    <div className="mt-6 border border-neutral-100 rounded-lg p-4">
                                        <p className="text-xs uppercase font-bold text-primary mb-1">
                                            Impacto da tabela proposta
                                        </p>
                                        <p className="text-sm text-neutral-700 mb-3">
                                            O IMT que estes escalões produziriam, ao lado do que a tabela em vigor
                                            produz hoje. É a forma de ver se a tabela está certa sem ter de a ler
                                            escalão a escalão — confira estes números contra a tabela oficial antes de
                                            guardar. Além dos valores de referência, é acrescentada uma linha dentro de
                                            cada escalão que alterou, para que nenhuma alteração fique invisível.
                                        </p>

                                        {preview.state === "idle" && (
                                            <p className="text-sm text-neutral-600">
                                                Ainda não alterou a tabela nem as taxas de Selo — não há nada a
                                                comparar.
                                            </p>
                                        )}
                                        {preview.state === "loading" && (
                                            <p className="text-sm text-neutral-600">A calcular…</p>
                                        )}
                                        {preview.state === "invalid" && (
                                            <p className="text-sm text-red-700">{preview.message}</p>
                                        )}
                                        {preview.state === "ready" && (
                                            <div className="overflow-x-auto">
                                                <table className="w-full min-w-[520px] text-sm">
                                                    <thead>
                                                        <tr className="text-left text-primary uppercase text-xs">
                                                            <th className="pb-2 pr-3">Valor de aquisição</th>
                                                            <th className="pb-2 pr-3">IMT hoje</th>
                                                            <th className="pb-2 pr-3">IMT com esta tabela</th>
                                                            <th className="pb-2">Diferença</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody className="divide-y divide-neutral-50">
                                                        {preview.rows.map((row) => (
                                                            <tr key={row.acquisition_value}>
                                                                <td className="py-2 pr-3 font-medium text-neutral-900">
                                                                    {eur(row.acquisition_value)}
                                                                    {row.label && (
                                                                        <span className="block font-normal text-xs text-neutral-600">
                                                                            {row.label}
                                                                        </span>
                                                                    )}
                                                                </td>
                                                                <td className="py-2 pr-3 text-neutral-700 font-mono text-xs">
                                                                    {eur(row.before)}
                                                                </td>
                                                                <td className="py-2 pr-3 text-neutral-900 font-mono text-xs font-bold">
                                                                    {eur(row.after)}
                                                                </td>
                                                                <td
                                                                    className={`py-2 font-mono text-xs font-bold ${
                                                                        row.delta > 0
                                                                            ? "text-red-600"
                                                                            : row.delta < 0
                                                                              ? "text-green-700"
                                                                              : "text-neutral-600"
                                                                    }`}
                                                                >
                                                                    {row.delta === 0
                                                                        ? "sem alteração"
                                                                        : `${row.delta > 0 ? "+" : "−"}${eur(Math.abs(row.delta))}`}
                                                                </td>
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                </table>
                                                {/* "sem alteração" em todas as linhas é ambíguo: tanto pode ser
                                                    uma alteração que não mexe no IMT (as taxas de Selo, por
                                                    exemplo) como um engano de quem edita. Diz-se qual é. */}
                                                {preview.rows.every((row) => row.delta === 0) && (
                                                    <p className="text-sm text-neutral-700 mt-3 leading-relaxed">
                                                        Nenhum destes valores de aquisição muda de IMT. Se alterou
                                                        apenas as taxas de Imposto do Selo é o esperado — esta tabela
                                                        compara só o IMT. Se alterou escalões, reveja-os: uma alteração
                                                        aos escalões aparece sempre aqui, na linha do escalão alterado.
                                                    </p>
                                                )}
                                            </div>
                                        )}
                                    </div>

                                    <div className="mt-6 bg-secondary rounded-lg p-4 space-y-3">
                                        {/* H-A — avisar ANTES de guardar. */}
                                        {confirmationWillDrop && (
                                            <div className="p-3 rounded-lg bg-amber-50 border border-amber-300 text-sm text-amber-900 leading-relaxed">
                                                Alterou a tabela de IMT ou as taxas de Selo. Ao guardar, a{" "}
                                                <strong>confirmação da L&F será removida</strong> — a página de
                                                resultados volta a avisar que os valores são estimativas, porque a L&F
                                                não viu estes valores novos. Depois de os validar, volte aqui e confirme
                                                a tabela outra vez.
                                            </div>
                                        )}
                                        <CheckboxInput
                                            name="imt_confirmed"
                                            labelName="Tabela confirmada pela L&F"
                                            checked={data.imt_confirmed}
                                            onChange={(e) => setData("imt_confirmed", e.target.checked)}
                                        />
                                        <p className="text-sm text-neutral-700">
                                            Enquanto não estiver confirmada, os resultados mostram o aviso destacado de
                                            que o IMT e o Selo são estimativas. Confirmada, esse aviso desaparece e fica
                                            só a ressalva dos regimes não contemplados.
                                        </p>
                                        {data.imt_confirmed && (
                                            <div className="max-w-xs">
                                                <label className="block text-xs uppercase font-bold text-primary mb-1">
                                                    Confirmada em
                                                </label>
                                                <input
                                                    type="date"
                                                    className={INPUT}
                                                    value={data.imt_confirmed_at || ""}
                                                    onChange={(e) => setData("imt_confirmed_at", e.target.value)}
                                                />
                                                <InputError message={errors.imt_confirmed_at} className="mt-1" />
                                            </div>
                                        )}
                                    </div>
                                </section>

                                {/* ----------------------------------------------- Selo */}
                                <section className="border-b border-neutral-100 pb-8">
                                    <h3 className="text-lg font-semibold text-primary mb-1">Imposto do Selo</h3>
                                    <p className="text-sm text-neutral-700 mb-4">
                                        Verba 1.1 sobre o valor de aquisição, e verba 17.1 sobre o capital mutuado nos
                                        dois regimes de prazo.
                                    </p>
                                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                                        {[
                                            ["aquisicao_pct", "Aquisição (verba 1.1) %"],
                                            ["credito_pct_ate_5_anos", "Crédito, prazo < 5 anos (17.1.2) %"],
                                            ["credito_pct_5_ou_mais_anos", "Crédito, prazo ≥ 5 anos (17.1.3) %"],
                                        ].map(([key, label]) => (
                                            <div key={key}>
                                                <label className="block text-xs uppercase font-bold text-primary mb-1">
                                                    {label}
                                                </label>
                                                <input
                                                    type="number"
                                                    step="0.01"
                                                    min="0"
                                                    className={INPUT}
                                                    value={data.selo[key]}
                                                    onChange={(e) =>
                                                        setData("selo", { ...data.selo, [key]: e.target.value })
                                                    }
                                                />
                                                <InputError message={errors[`selo.${key}`]} className="mt-1" />
                                            </div>
                                        ))}
                                    </div>
                                </section>

                                {/* -------------------------------------- Referência */}
                                <section className="border-b border-neutral-200 pb-8">
                                    <h3 className="text-lg font-semibold text-primary mb-1">Taxas de referência</h3>
                                    <p className="text-sm text-neutral-600 mb-4">
                                        Valores Euribor usados como referência nas simulações. Introduza a taxa em percentagem.
                                    </p>
                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                        {[["euribor_6m", "Euribor 6 meses"], ["euribor_12m", "Euribor 12 meses"]].map(([key, label]) => (
                                            <div key={key}>
                                                <label htmlFor={key} className="block text-xs uppercase font-bold text-primary mb-1">{label} (%)</label>
                                                <input id={key} type="number" step="0.0001" min="-2" max="15" className={INPUT}
                                                    value={data[key]} onChange={(e) => setData(key, e.target.value)} />
                                                <InputError message={errors[key]} className="mt-1" />
                                            </div>
                                        ))}
                                    </div>
                                </section>

                                {/* ----------------------------------------------- TAEG */}
                                <section className="border-b border-neutral-100 pb-8">
                                    <h3 className="text-lg font-semibold text-primary mb-1">TAEG</h3>
                                    <p className="text-sm text-neutral-700 mb-4">
                                        A TAEG é <strong>calculada</strong> a partir dos fluxos do crédito (taxa interna
                                        de rendibilidade) — não há aqui um campo para a escrever. Configura-se o que
                                        entra no cálculo e como é apresentada.
                                    </p>

                                    <div className="space-y-4">
                                        <CheckboxInput
                                            name="taeg_enabled"
                                            labelName="Mostrar a TAEG nos resultados"
                                            checked={data.taeg_enabled}
                                            onChange={(e) => setData("taeg_enabled", e.target.checked)}
                                        />

                                        <div className="bg-secondary rounded-lg p-4 space-y-3">
                                            <p className="text-xs uppercase font-bold text-primary">
                                                Encargos incluídos no cálculo
                                            </p>
                                            <p className="text-sm text-neutral-700">
                                                O capital e os juros entram sempre — são o próprio crédito.
                                            </p>
                                            {TAEG_CHARGES.map((charge) => (
                                                <div key={charge.key}>
                                                    <CheckboxInput
                                                        name={`taeg_charges.${charge.key}`}
                                                        labelName={charge.label}
                                                        checked={!!data.taeg_charges[charge.key]}
                                                        onChange={(e) =>
                                                            setData("taeg_charges", {
                                                                ...data.taeg_charges,
                                                                [charge.key]: e.target.checked,
                                                            })
                                                        }
                                                    />
                                                    <p className="text-xs text-neutral-600 ml-6">{charge.hint}</p>
                                                    <InputError
                                                        message={errors[`taeg_charges.${charge.key}`]}
                                                        className="mt-1"
                                                    />
                                                </div>
                                            ))}
                                        </div>

                                        <div>
                                            <TextAreaInput
                                                title="Exemplo representativo"
                                                optional
                                                rows={4}
                                                value={data.taeg_exemplo_representativo}
                                                onChange={(e) =>
                                                    setData("taeg_exemplo_representativo", e.target.value)
                                                }
                                                errorMessage={errors.taeg_exemplo_representativo}
                                            />
                                            <p className="text-xs text-neutral-600 mt-1">
                                                Texto livre mostrado junto aos resultados. Em branco, não aparece nada —
                                                um exemplo errado é pior do que exemplo nenhum.
                                            </p>
                                        </div>
                                    </div>
                                </section>

                                {/* ---------------------------------------- custo total */}
                                <section>
                                    <h3 className="text-lg font-semibold text-primary mb-1">
                                        Custo total da operação (página pública)
                                    </h3>
                                    <CheckboxInput
                                        name="show_total_cost_public"
                                        labelName='Mostrar a vista "Até fim do empréstimo" na página pública'
                                        checked={data.show_total_cost_public}
                                        onChange={(e) => setData("show_total_cost_public", e.target.checked)}
                                    />
                                    <p className="text-sm text-neutral-700 mt-2">
                                        É a vista que traz a linha "Custo total da operação". O simulador interno
                                        mostra-a sempre — esta opção só afeta a página pública.
                                    </p>
                                </section>

                                {/* ------------------------------- interruptor público */}
                                <section className="border-t border-neutral-100 pt-8">
                                    <h3 className="text-lg font-semibold text-primary mb-1">
                                        Simulador público (/simular-credito)
                                    </h3>
                                    <CheckboxInput
                                        name="simulador_publico_ativo"
                                        labelName="Simulador público ativo"
                                        checked={data.simulador_publico_ativo}
                                        onChange={(e) => setData("simulador_publico_ativo", e.target.checked)}
                                    />
                                    <p className="text-sm text-neutral-700 mt-2">
                                        Desligue para pôr a página pública em pausa sem precisar de um deploy — por
                                        exemplo se o simulador do seguro de vida estiver a responder mal, ou se houver
                                        dúvidas sobre um valor que está a sair para clientes. Enquanto estiver
                                        desligado, quem abrir <span className="font-mono text-xs">/simular-credito</span>{" "}
                                        vê uma página a explicar que o simulador está temporariamente indisponível, com
                                        o caminho para a equipa, e <strong>não é capturado nenhum lead</strong>. O
                                        simulador interno continua a funcionar normalmente.
                                    </p>
                                    {!data.simulador_publico_ativo && (
                                        <p className="mt-3 p-3 rounded-lg bg-amber-50 border border-amber-300 text-sm text-amber-900">
                                            Com esta opção desligada, a página pública do simulador deixa de aceitar
                                            simulações e de recolher contactos assim que guardar.
                                        </p>
                                    )}
                                </section>

                                {/* -------------------------- LF-100232: composição do DPA */}
                                <section className="border-t border-neutral-100 pt-8">
                                    <h3 className="text-lg font-semibold text-primary mb-1">
                                        Composição do DPA por banco (Mapa de Simulações)
                                    </h3>
                                    <p className="text-sm text-neutral-700 mb-4">
                                        O que cada banco inclui na linha «DPA (Documento particular autenticado)» do
                                        Mapa de Simulações. A lista aparece por baixo da célula DPA desse banco, para a
                                        Gestora de Crédito saber o que somar. Separe as parcelas com «+». Bancos que não
                                        estejam aqui continuam com a linha DPA genérica.
                                    </p>
                                    <div className="overflow-x-auto">
                                        <table className="w-full min-w-[560px] text-sm">
                                            <thead>
                                                <tr className="text-left text-primary uppercase text-xs">
                                                    <th className="pb-2 pr-3 w-48">Banco</th>
                                                    <th className="pb-2 pr-3">Parcelas (separadas por +)</th>
                                                    <th className="pb-2 w-10"></th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {data.dpa_composicao.map((row, i) => (
                                                    <tr key={i} className="align-top">
                                                        <td className="py-1 pr-3">
                                                            <input
                                                                type="text"
                                                                className={INPUT}
                                                                placeholder="ex.: UCI"
                                                                value={row.bank}
                                                                onChange={(e) => setDpaRow(i, "bank", e.target.value)}
                                                            />
                                                            <InputError message={dpaError(i, "bank")} className="mt-1" />
                                                        </td>
                                                        <td className="py-1 pr-3">
                                                            <input
                                                                type="text"
                                                                className={INPUT}
                                                                placeholder="ex.: Serviço de solicitadoria + Casa Pronta"
                                                                value={row.parts}
                                                                onChange={(e) => setDpaRow(i, "parts", e.target.value)}
                                                            />
                                                            <InputError message={dpaError(i, "parts")} className="mt-1" />
                                                        </td>
                                                        <td className="py-1">
                                                            <button
                                                                type="button"
                                                                onClick={() => removeDpaRow(i)}
                                                                title="Remover banco"
                                                                className="p-2 text-red-600 hover:bg-red-50 rounded-lg"
                                                            >
                                                                <Trash2 className="w-4 h-4" />
                                                            </button>
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                    <InputError message={errors.dpa_composicao} className="mt-2" />
                                    <div className="flex flex-wrap gap-3 mt-4">
                                        <SecondaryButton type="button" onClick={addDpaRow}>
                                            <Plus className="w-4 h-4 mr-1" /> Adicionar banco
                                        </SecondaryButton>
                                    </div>
                                </section>

                                <div className="flex justify-end">
                                    <PrimaryButton type="submit" disabled={processing}>
                                        {processing ? "A guardar..." : "Guardar"}
                                    </PrimaryButton>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}
