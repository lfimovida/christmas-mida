import { useState } from "react";
import { useForm } from "@inertiajs/react";
import { Card } from "@/Components/ui/v2";
import { cn } from "@/lib/utils";
import InputError from "@/Components/InputError";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import Person from "@/Components/Proposals/Person";
import WizardFrame, { Progress } from "@/Components/Proposals/Insurance2/WizardFrame";

// LF-1694 — passo 2 da proposta de seguro 2.0 (Figma p2-2): «O tomador é a
// pessoa segura?» e, quando não é, o formulário do tomador na mesma página
// (as regras de hoje: PersonRequest, ramo do tomador; o CC primeiro incluído).
// Grava as mesmas chaves da sessão que as duas páginas clássicas.

const OPTIONS = [
    { value: true, label: "Sim, é a mesma pessoa", hint: "Quem paga o seguro é a 1.ª pessoa segura" },
    { value: false, label: "Não, é outra pessoa ou empresa", hint: "Preenches os dados do tomador aqui" },
];

export default function Holder({
    auth,
    question = null,
    stepData = null,
    ccFirst = null,
    genders = [],
    insuranceTypeId = null,
    insuranceTypeName = null,
    simulation = null,
    // LF-1773 — the WhatsApp question on the policyholder's own form (server flag).
    asksContactConsent = false,
}) {
    const initial = question?.is_first_insured;
    const [answer, setAnswer] = useState(initial === true || initial === false ? initial : null);
    const { post, processing, errors } = useForm({ is_first_insured: true });

    const submitSameAsInsured = (e) => {
        e.preventDefault();
        post(route("proposal.insurance.holder-post"));
    };

    return (
        <WizardFrame auth={auth} current={2} typeName={insuranceTypeName} simulation={simulation}>
            <Card title="Quem é o tomador?" subtitle="O tomador é quem contrata e paga o seguro.">
                <fieldset>
                    <legend className="text-sm font-medium text-fg-primary">O tomador é a 1.ª pessoa segura?</legend>
                    <div className="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        {OPTIONS.map((option) => {
                            const checked = answer === option.value;
                            return (
                                <label
                                    key={String(option.value)}
                                    className={cn(
                                        "flex cursor-pointer items-start gap-3 rounded-2xl border p-4 focus-within:ring-2 focus-within:ring-accent",
                                        checked
                                            ? "border-surface-accent bg-surface-accent-subtle"
                                            : "border-line-subtle bg-surface-muted",
                                    )}
                                >
                                    <input
                                        type="radio"
                                        name="is_first_insured"
                                        checked={checked}
                                        onChange={() => setAnswer(option.value)}
                                        className="mt-1"
                                    />
                                    <span>
                                        <span className="block font-semibold text-fg-primary">{option.label}</span>
                                        <span className="block text-sm text-fg-secondary">{option.hint}</span>
                                    </span>
                                </label>
                            );
                        })}
                    </div>
                    <InputError className="mt-2" message={errors.is_first_insured} />
                    <p className="mt-2 text-xs text-fg-secondary">
                        «Sim» só quando o tomador é uma pessoa singular que se segura a si própria.
                    </p>
                </fieldset>

                {answer !== false && (
                    <form onSubmit={submitSameAsInsured} className="mt-5 flex flex-wrap items-center justify-between gap-3">
                        <SecondaryButton href={route("proposal.insurance.type")}>Anterior</SecondaryButton>
                        <Progress current={2} />
                        <PrimaryButton disabled={processing || answer !== true}>Seguinte</PrimaryButton>
                    </form>
                )}
            </Card>

            {answer === false && (
                <Card title="Dados do tomador" subtitle="Pessoa singular ou empresa.">
                    <Person
                        key="policyHolder"
                        genders={genders}
                        stepData={stepData}
                        previousRoute="proposal.insurance.type"
                        currentInsuredPerson={0}
                        isPolicyHolder
                        insuranceTypeId={insuranceTypeId}
                        ccFirst={ccFirst}
                        postRoute={route("proposal.insurance.holder-post")}
                        extraFields={{ is_first_insured: false }}
                        asksContactConsent={asksContactConsent}
                    />
                </Card>
            )}
        </WizardFrame>
    );
}
