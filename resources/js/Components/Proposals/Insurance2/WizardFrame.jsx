import { Head } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Card, WithAside } from "@/Components/ui/v2";
import { cn } from "@/lib/utils";

// LF-1694 (Plataforma 2.0, D2) — a moldura dos 5 passos da proposta de seguro
// 2.0 (Figma Ecrãs 2 231-7775): o passo à esquerda, o resumo e a lista dos
// passos na coluna lateral (por baixo, abaixo de 1024 px).

export const STEPS = [
    { n: 1, title: "Tipo de seguro", hint: "Escolhe o tipo" },
    { n: 2, title: "Tomador", hint: "Quem paga o seguro" },
    { n: 3, title: "Pessoa segura", hint: "A Mida lê o Cartão de Cidadão" },
    { n: 4, title: "Produto", hint: "Capital, início e coberturas" },
    { n: 5, title: "Rever e enviar", hint: "Envio à Real Vida" },
];

// Agrupa sempre os milhares com espaço: o Intl pt-PT não agrupa 4 dígitos.
export function formatEuro(value) {
    const number = Number(value);
    if (value === null || value === undefined || value === "" || !Number.isFinite(number)) return null;
    const rounded = Math.round(number);
    const grouped = String(Math.abs(rounded)).replace(/\B(?=(\d{3})+(?!\d))/g, " ");
    return `${rounded < 0 ? "-" : ""}${grouped} €`;
}

function StepList({ current }) {
    return (
        <ol className="mt-3 flex flex-col">
            {STEPS.map((step) => {
                const done = step.n < current;
                const active = step.n === current;
                return (
                    <li
                        key={step.n}
                        aria-current={active ? "step" : undefined}
                        className="flex items-start gap-3 border-t border-line-subtle py-3"
                    >
                        <span
                            className={cn(
                                "flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold",
                                active && "bg-surface-accent text-fg-on-accent",
                                done && "bg-surface-positive-subtle text-fg-positive",
                                !active && !done && "bg-surface-muted text-fg-secondary",
                            )}
                        >
                            {done ? "✓" : step.n}
                        </span>
                        <span className="min-w-0">
                            <span className={cn("block text-sm", active ? "font-semibold text-fg-primary" : "text-fg-primary")}>
                                {step.title}
                            </span>
                            <span className="block text-xs text-fg-secondary">{step.hint}</span>
                        </span>
                    </li>
                );
            })}
        </ol>
    );
}

export function Progress({ current }) {
    return (
        <div className="flex items-center gap-1" aria-label={`Passo ${current} de ${STEPS.length}`} role="img">
            {STEPS.map((step) => (
                <span
                    key={step.n}
                    className={cn(
                        "h-1.5 rounded-full",
                        step.n === current ? "w-6 bg-surface-accent" : "w-1.5",
                        step.n < current && "bg-surface-accent",
                        step.n > current && "bg-surface-muted",
                    )}
                />
            ))}
        </div>
    );
}

export default function WizardFrame({ auth, current, typeName = null, simulation = null, children }) {
    const premium = formatEuro(simulation?.premium_total);
    const capital = formatEuro(simulation?.capital);

    const aside = (
        <Card as="aside" className="lg:sticky lg:top-4">
            <p className="text-xs text-fg-secondary">Resumo da proposta{typeName ? ` · ${typeName}` : ""}</p>
            {premium && (
                <p className="mt-1 text-sm text-fg-secondary">
                    <span className="text-lg font-semibold text-fg-primary">{premium}/ano</span> · da simulação
                    {capital && <span className="block text-xs">Capital {capital}</span>}
                </p>
            )}
            <StepList current={current} />
            <p className="mt-2 text-xs text-fg-secondary">Rascunho: só fica guardado quando o guardares.</p>
        </Card>
    );

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={<h2 className="text-xl font-semibold leading-tight text-fg-primary">Emitir proposta de seguro</h2>}
        >
            <Head title="Emitir proposta de seguro" />
            <div className="mx-auto w-full max-w-6xl px-4 pb-10 pt-6 sm:px-6 lg:px-8">
                <h1 className="mb-4 text-2xl font-semibold text-fg-primary">Emitir proposta de seguro</h1>
                <WithAside aside={aside} asideLabel="Resumo e passos da proposta">
                    {children}
                </WithAside>
            </div>
        </AuthenticatedLayout>
    );
}
