import { Head, Link } from "@inertiajs/react";
import { useState } from "react";
import axios from "axios";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SimulationFields from "@/Components/CreditSimulator/SimulationFields";
import SimulationResults from "@/Components/CreditSimulator/SimulationResults";
import { Calculator } from "lucide-react";
import { FaSpinner } from "react-icons/fa";

// LF-264 — simulador de crédito interno: o mesmo motor da página pública, sem
// captura de lead, para qualquer perfil interno preparar uma estimativa rápida
// (com "Copiar valores" para colar num email/WhatsApp ao cliente).
//
// Pré-preenchível por query string: /simulador-credito?loan_amount=180000&term_years=30
export default function CreditSimulator({ auth, prefill = {}, limits = {}, display = {} }) {
    const [data, setDataState] = useState({
        financing_type: prefill.financing_type || "aquisicao",
        loan_amount: prefill.loan_amount || "",
        acquisition_value: prefill.acquisition_value || "",
        term_years: prefill.term_years || "",
        birth_date_1: prefill.birth_date_1 || "",
        birth_date_2: prefill.birth_date_2 || "",
        // LF-100235 — rendimento por tomador (taxa de esforço), só no interno e
        // só escrito à mão: não é pré-preenchível por query string, ao
        // contrário dos outros campos. Um link com o rendimento do cliente
        // deixava-o no histórico do browser e nos registos do servidor.
        income_1: "",
        income_2: "",
    });
    const setData = (key, value) => setDataState((d) => ({ ...d, [key]: value }));

    const [errors, setErrors] = useState({});
    const [processing, setProcessing] = useState(false);
    const [result, setResult] = useState(null);

    const handleSubmit = async (e) => {
        e.preventDefault();
        setProcessing(true);
        setErrors({});
        try {
            const response = await axios.post(route("credit-simulator.internal.simulate"), {
                ...data,
                acquisition_value: data.acquisition_value === "" ? null : data.acquisition_value,
                birth_date_2: data.birth_date_2 === "" ? null : data.birth_date_2,
                income_1: data.income_1 === "" ? null : data.income_1,
                income_2: data.income_2 === "" ? null : data.income_2,
            });
            setResult(response.data);
        } catch (error) {
            if (error.response?.status === 422) {
                const flat = {};
                Object.entries(error.response.data.errors || {}).forEach(([k, v]) => {
                    flat[k] = Array.isArray(v) ? v[0] : v;
                });
                setErrors(flat);
            } else {
                setErrors({ loan_amount: "Não foi possível calcular a simulação. Tente novamente." });
            }
            setResult(null);
        } finally {
            setProcessing(false);
        }
    };

    return (
        <>
            <Head title="Simulador de Crédito" />
            <AuthenticatedLayout user={auth.user} news={false}>
                <div className="py-12">
                    <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-8">
                        <div className="flex flex-col md:flex-row md:items-center md:justify-between gap-2">
                            <div className="flex items-center gap-3">
                                <Calculator className="w-8 h-8 text-primary" />
                                <h1 className="text-3xl font-bold text-primary">Simulador de Crédito</h1>
                            </div>
                            {/* LF-1404 — cada simulação fica no histórico (só o resumo).
                                LF-100572 — sem `tipo`: quem vê seguros abre com os dois
                                (um perfil só de crédito vê só crédito de qualquer forma). */}
                            <Link
                                href={route("simulations.history")}
                                className="text-sm font-bold text-primary hover:underline"
                            >
                                Histórico de simulações
                            </Link>
                        </div>
                        <p className="text-sm text-neutral-600 max-w-3xl">
                            Estimativa rápida com os pressupostos de taxa da casa — os mesmos cálculos do Mapa de
                            Simulações (vistas Mensal, Anual e Até ao fim do empréstimo). O seguro de vida é cotado
                            automaticamente no nosso simulador. Valores indicativos: não substituem um mapa preparado
                            pela Gestora de Crédito nem constituem proposta.
                        </p>

                        <form onSubmit={handleSubmit} className="bg-secondary rounded-2xl p-6 sm:p-8 space-y-6">
                            <SimulationFields data={data} setData={setData} errors={errors} limits={limits} showIncome />
                            <div className="flex justify-end">
                                <PrimaryButton type="submit" disabled={processing}>
                                    {processing ? (
                                        <>
                                            <FaSpinner className="animate-spin inline mr-2" />
                                            A simular...
                                        </>
                                    ) : (
                                        "Simular"
                                    )}
                                </PrimaryButton>
                            </div>
                        </form>

                        {result && (
                            <div className="bg-white border border-neutral-200 rounded-2xl p-6 sm:p-8 shadow-sm">
                                <SimulationResults
                                    scenarios={result.scenarios}
                                    insuranceUnavailable={result.insurance_unavailable}
                                    display={display}
                                    copyButton
                                />
                            </div>
                        )}
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}
