import { useForm } from "@inertiajs/react";
import { Card } from "@/Components/ui/v2";
import { cn } from "@/lib/utils";
import InputError from "@/Components/InputError";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import SelectInput from "@/Components/SelectInput";
import { handleToast } from "@/Components/toast";
import { saveDraftFromSession } from "@/Utils/draftStorage";
import WizardFrame, { Progress, formatEuro } from "@/Components/Proposals/Insurance2/WizardFrame";

// LF-1694 — passo 1 da proposta de seguro 2.0 (Figma p2-1): o tipo de seguro,
// já escolhido quando vem de uma simulação; para a coordenação, «Emitir em
// nome de» (o mesmo assertCanIssueAs do assistente clássico).

const TYPE_HINTS = {
    "full-life": "Capital em caso de morte ou invalidez",
    "home-life": "Associado ao crédito à habitação",
    "health-hospitalization": "Planos de saúde da Real Vida",
    "personal-accidents": "Profissional e extraprofissional",
};

const SIMULATION_TYPE_SLUGS = {
    vp: "full-life",
    vh: "home-life",
    health: "health-hospitalization",
    "personal-accidents": "personal-accidents",
};

export default function Type({ auth, insurances, stepData, simulation = null, issuers = null, selectedCreatorId = null }) {
    const isCoordinator = Array.isArray(issuers);
    const { data, setData, post, processing, errors } = useForm({
        insurance: stepData?.insurance ?? "",
        ...(isCoordinator ? { creator_id: selectedCreatorId ?? "" } : {}),
    });

    const simulationSlug = simulation?.type ? SIMULATION_TYPE_SLUGS[simulation.type] : null;
    const premium = formatEuro(simulation?.premium_total);
    const selected = insurances.find((item) => String(item.id) === String(data.insurance));

    const submit = (e) => {
        e.preventDefault();
        post(route("proposal.insurance.type-post"));
    };

    const saveDraft = async () => {
        try {
            await saveDraftFromSession({ insurance: data.insurance }, "proposal.insurance-type");
            handleToast({ message: "Rascunho guardado na tua conta.", type: "success" });
        } catch (error) {
            handleToast({ message: "Erro ao guardar rascunho: " + error.message, type: "error" });
        }
    };

    return (
        <WizardFrame auth={auth} current={1} typeName={selected?.name ?? null} simulation={simulation}>
            <Card
                title="Que seguro vais propor?"
                subtitle={
                    simulationSlug
                        ? "O tipo vem da simulação. Podes trocá-lo; os dados do produto ficam por preencher."
                        : "Escolhe um tipo. Uma proposta leva um seguro."
                }
            >
                <form onSubmit={submit} noValidate>
                    {isCoordinator && (
                        <div className="mb-4">
                            <label htmlFor="creator_id" className="block text-sm font-medium text-fg-primary">
                                Emitir em nome de
                            </label>
                            <SelectInput
                                id="creator_id"
                                className="mt-1 w-full sm:w-80"
                                value={data.creator_id ?? ""}
                                onChange={(e) => setData("creator_id", e.target.value)}
                            >
                                <option value="">Eu próprio</option>
                                {issuers.map((u) => (
                                    <option key={u.id} value={u.id}>
                                        {u.name}
                                    </option>
                                ))}
                            </SelectInput>
                            <InputError className="mt-1" message={errors.creator_id} />
                        </div>
                    )}

                    <fieldset>
                        <legend className="sr-only">Tipo de seguro</legend>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                            {insurances.map((item) => {
                                const checked = String(data.insurance) === String(item.id);
                                const fromSimulation = simulationSlug && item.slug === simulationSlug;
                                return (
                                    <label
                                        key={item.id}
                                        className={cn(
                                            "flex cursor-pointer items-start gap-3 rounded-2xl border p-4 focus-within:ring-2 focus-within:ring-accent",
                                            checked
                                                ? "border-surface-accent bg-surface-accent-subtle"
                                                : "border-line-subtle bg-surface-muted",
                                        )}
                                    >
                                        <input
                                            type="radio"
                                            name="insurance"
                                            value={item.id}
                                            checked={checked}
                                            onChange={() => setData("insurance", item.id)}
                                            className="mt-1"
                                        />
                                        <span className="min-w-0">
                                            <span className="block font-semibold text-fg-primary">{item.name}</span>
                                            {TYPE_HINTS[item.slug] && (
                                                <span className="block text-sm text-fg-secondary">{TYPE_HINTS[item.slug]}</span>
                                            )}
                                            {fromSimulation && (
                                                <span className="mt-1 block text-xs font-semibold text-fg-accent">
                                                    Da simulação{premium ? ` · ${premium}/ano` : ""}
                                                </span>
                                            )}
                                        </span>
                                    </label>
                                );
                            })}
                        </div>
                    </fieldset>
                    <InputError className="mt-2" message={errors.insurance && "Escolhe um tipo de seguro."} />

                    <div className="mt-5 flex flex-wrap items-center justify-between gap-3">
                        <SecondaryButton href={route("homepage")}>Anterior</SecondaryButton>
                        <Progress current={1} />
                        <div className="flex gap-2">
                            <SecondaryButton type="button" onClick={saveDraft} disabled={processing || !data.insurance}>
                                Guardar rascunho
                            </SecondaryButton>
                            <PrimaryButton disabled={processing}>Seguinte</PrimaryButton>
                        </div>
                    </div>
                </form>
            </Card>
        </WizardFrame>
    );
}
