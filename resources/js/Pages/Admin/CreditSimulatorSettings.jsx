import { Head, useForm, usePage } from "@inertiajs/react";
import { useEffect } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import CheckboxInput from "@/Components/CheckboxInput";
import TextAreaInput from "@/Components/TextAreaInput";
import InputError from "@/Components/InputError";
import { handleToast } from "@/Components/toast";
import { Plus, Trash2 } from "lucide-react";

// LF-264 (A1/A2/A3) — os valores regulatórios do simulador de crédito,
// editáveis sem deploy: escalões de IMT, taxas de Imposto do Selo, e a
// apresentação da TAEG e do custo total.
//
// A TAEG NÃO se escreve aqui: é calculada no servidor a partir dos fluxos do
// crédito. O que se configura é mostrá-la ou não, o exemplo representativo, e
// que encargos entram no cálculo.

const INPUT = "w-full rounded-lg border-gray-300 text-sm focus:border-primary focus:ring-primary";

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

export default function CreditSimulatorSettings({ auth, settings = {}, defaults = {}, meta = {} }) {
    const { flash } = usePage().props;

    const { data, setData, post, transform, processing, errors } = useForm({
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
        taeg_enabled: !!settings.taeg_enabled,
        taeg_charges: { ...(settings.taeg_charges || {}) },
        taeg_exemplo_representativo: settings.taeg_exemplo_representativo ?? "",
        show_total_cost_public: !!settings.show_total_cost_public,
    });

    useEffect(() => {
        if (flash?.success) handleToast({ message: flash.success, type: "success" });
        if (flash?.error) handleToast({ message: flash.error, type: "error" });
    }, [flash]);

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
            onError: () => handleToast({ message: "Verifique os valores assinalados.", type: "error" }),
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
                            <h2 className="text-2xl font-bold text-primary mb-2">Simulador de Crédito — Valores</h2>
                            <p className="text-sm text-gray-600 mb-2">
                                Os valores usados pelo simulador público e pelo simulador interno. Alterar aqui muda o
                                que os clientes veem imediatamente, sem deploy.
                            </p>
                            <p className="text-sm text-gray-500 mb-6">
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

                            <form onSubmit={submit} className="space-y-8">
                                {/* ------------------------------------------------ IMT */}
                                <section className="border-b border-gray-200 pb-8">
                                    <h3 className="text-lg font-semibold text-primary mb-1">
                                        IMT — habitação própria e permanente (Continente)
                                    </h3>
                                    <p className="text-sm text-gray-600 mb-4">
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

                                    <div className="mt-6 bg-secondary rounded-lg p-4 space-y-3">
                                        <CheckboxInput
                                            name="imt_confirmed"
                                            labelName="Tabela confirmada pela L&F"
                                            checked={data.imt_confirmed}
                                            onChange={(e) => setData("imt_confirmed", e.target.checked)}
                                        />
                                        <p className="text-sm text-gray-600">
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
                                <section className="border-b border-gray-200 pb-8">
                                    <h3 className="text-lg font-semibold text-primary mb-1">Imposto do Selo</h3>
                                    <p className="text-sm text-gray-600 mb-4">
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

                                {/* ----------------------------------------------- TAEG */}
                                <section className="border-b border-gray-200 pb-8">
                                    <h3 className="text-lg font-semibold text-primary mb-1">TAEG</h3>
                                    <p className="text-sm text-gray-600 mb-4">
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
                                            <p className="text-sm text-gray-600">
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
                                                    <p className="text-xs text-gray-500 ml-6">{charge.hint}</p>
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
                                            <p className="text-xs text-gray-500 mt-1">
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
                                    <p className="text-sm text-gray-600 mt-2">
                                        É a vista que traz a linha "Custo total da operação". O simulador interno
                                        mostra-a sempre — esta opção só afeta a página pública.
                                    </p>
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
