import { Head, Link, router, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import { handleToast } from "@/Components/toast";
import { useEffect, useRef, useState, useCallback } from "react";
import { IoChevronDown, IoChevronUp } from "react-icons/io5";
import { ROLE_LABELS } from "@/Utils/roleLabels";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";
import { normalizeMoneyString } from "@/lib/moneyString";

// -------------------------------------------------------
// Helpers
// -------------------------------------------------------
const pct = (v) => (parseFloat(v) * 100).toFixed(2);
// Higher precision (up to 3 decimals, trailing zeros trimmed) — used only for
// the credit-team override, whose rate is 0,225% and would round to 0,23% with pct().
const pct3 = (v) => parseFloat((parseFloat(v) * 100).toFixed(3)).toString();
// Round after dividing: 0,225 / 100 lands on 0.0022500000000000003 in binary
// floating point, and that noise would be stored verbatim and shown in the audit log.
const fromPct = (v) => parseFloat((parseFloat(v) / 100).toFixed(8)).toString();

const SLUG_LABELS = {
    "home-life": "Vida Habitação",
    "full-life": "Vida Pleno",
    "health-hospitalization": "Saúde / Hospitalização",
    "personal-accidents": "Acidentes Pessoais",
};

// -------------------------------------------------------
// Collapsible Section
// -------------------------------------------------------
const Section = ({ title, children, defaultOpen = false }) => {
    const [open, setOpen] = useState(defaultOpen);
    return (
        <div className="bg-white rounded-2xl overflow-hidden">
            <button
                type="button"
                onClick={() => setOpen(!open)}
                className="w-full flex items-center justify-between p-6 text-left hover:bg-neutral-50 transition-colors"
            >
                <span className="text-primary text-lg font-black">{title}</span>
                {open ? <IoChevronUp className="text-primary" /> : <IoChevronDown className="text-primary" />}
            </button>
            {open && <div className="px-6 pb-6 pt-0">{children}</div>}
        </div>
    );
};

// -------------------------------------------------------
// Rate Input (percentage or number)
// -------------------------------------------------------
// Same pattern as MonetaryInput: keep an as-typed local draft so the field
// never rewrites mid-typing (the rewrite-on-keystroke was eating digits after
// commas on macOS). Only normalise to canonical "1234.56" on blur.
const normalizeRate = (raw) => {
    const cleaned = (raw ?? "").toString().trim().replace(/[^0-9.,]/g, "");
    if (cleaned === "") return "";
    const lastComma = cleaned.lastIndexOf(",");
    const lastDot = cleaned.lastIndexOf(".");
    const decIdx = Math.max(lastComma, lastDot);
    if (decIdx < 0) return cleaned;
    const intPart = cleaned.slice(0, decIdx).replace(/[.,]/g, "");
    const fracPart = cleaned.slice(decIdx + 1).replace(/[.,]/g, "");
    return fracPart === "" ? intPart : `${intPart}.${fracPart}`;
};

// blankWhenZero: a setting nobody has decided yet is stored as "0" (the column is
// not nullable and the save endpoint requires a value). Showing a literal 0 would
// read as a real target, so the field stays empty with a placeholder, and an empty
// field saves back as "0" — still "por definir".
// money: euro amounts are read as pt-PT ("250.000" = 250000, LF-1614); rates keep
// normalizeRate, where a dot is a decimal point ("3.25" = "3,25").
const RateInput = ({ label, value, onChange, suffix = "%", placeholder = "", blankWhenZero = false, money = false }) => {
    const parse = money ? normalizeMoneyString : normalizeRate;
    const toDraft = (v) => {
        const text = (v ?? "").toString();
        if (blankWhenZero && (text === "" || parseFloat(text.replace(",", ".")) === 0)) return "";
        return text.replace(".", ",");
    };

    const [draft, setDraft] = useState(() => toDraft(value));
    const focusedRef = useRef(false);

    useEffect(() => {
        if (!focusedRef.current) {
            setDraft(toDraft(value));
        }
    }, [value]);

    return (
        <div className="flex flex-col gap-1">
            <label className="text-xs text-neutral-600 font-medium">{label}</label>
            <div className="flex items-center gap-1">
                <input
                    type="text"
                    inputMode="decimal"
                    value={draft}
                    placeholder={placeholder}
                    onChange={(e) => {
                        const v = e.target.value;
                        if (v !== "" && !/^[0-9.,]+$/.test(v)) return;
                        setDraft(v);
                    }}
                    onFocus={() => { focusedRef.current = true; }}
                    onBlur={() => {
                        focusedRef.current = false;
                        let canonical = parse(draft);
                        if (blankWhenZero && canonical === "") {
                            canonical = "0";
                        }
                        setDraft(toDraft(canonical));
                        if (canonical !== (value ?? "").toString()) {
                            onChange(canonical);
                        }
                    }}
                    className={cn(fieldClass(), "w-32")}
                />
                {suffix && <span className="text-xs text-neutral-600">{suffix}</span>}
            </div>
        </div>
    );
};

// -------------------------------------------------------
// Insurance Rate Table
// -------------------------------------------------------
const InsuranceRateTable = ({ category, roles, slugs, settings, changes, onChangeRate, showExtra = false }) => {
    const findSetting = (role, slug, key) =>
        settings.find((s) => s.role === role && s.insurance_type_slug === slug && s.setting_key === key);

    const getValue = (role, slug, key) => {
        const setting = findSetting(role, slug, key);
        if (!setting) return "0";
        const changed = changes[setting.id];
        return changed !== undefined ? changed : setting.setting_value;
    };

    const handleChange = (role, slug, key, displayValue) => {
        const setting = findSetting(role, slug, key);
        if (!setting) return;
        onChangeRate(setting.id, fromPct(displayValue));
    };

    return (
        <div className="space-y-6">
            {roles.map((role) => (
                <div key={role} className="border border-neutral-100 rounded-2xl p-4">
                    <h4 className="font-bold text-primary mb-3">{ROLE_LABELS[role] || role}</h4>
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="text-xs text-neutral-600 uppercase bg-neutral-50">
                                <tr>
                                    <th className="px-3 py-2 text-left">Tipo de Seguro</th>
                                    <th className="px-3 py-2 text-center">Base (%)</th>
                                    <th className="px-3 py-2 text-center">Complementar (%)</th>
                                    {showExtra && <th className="px-3 py-2 text-center">Extra Base (%)</th>}
                                    {showExtra && <th className="px-3 py-2 text-center">Extra Comp. (%)</th>}
                                </tr>
                            </thead>
                            <tbody>
                                {slugs.map((slug) => (
                                    <tr key={slug} className="border-t">
                                        <td className="px-3 py-2 font-medium">{SLUG_LABELS[slug] || slug}</td>
                                        <td className="px-3 py-2 text-center">
                                            <RateInput
                                                label=""
                                                value={pct(getValue(role, slug, "base_commission"))}
                                                onChange={(v) => handleChange(role, slug, "base_commission", v)}
                                            />
                                        </td>
                                        <td className="px-3 py-2 text-center">
                                            <RateInput
                                                label=""
                                                value={pct(getValue(role, slug, "complementary_commission"))}
                                                onChange={(v) => handleChange(role, slug, "complementary_commission", v)}
                                            />
                                        </td>
                                        {showExtra && (
                                            <td className="px-3 py-2 text-center">
                                                <RateInput
                                                    label=""
                                                    value={pct(getValue(role, slug, "extra_base_commission"))}
                                                    onChange={(v) => handleChange(role, slug, "extra_base_commission", v)}
                                                />
                                            </td>
                                        )}
                                        {showExtra && (
                                            <td className="px-3 py-2 text-center">
                                                <RateInput
                                                    label=""
                                                    value={pct(getValue(role, slug, "extra_complementary_commission"))}
                                                    onChange={(v) => handleChange(role, slug, "extra_complementary_commission", v)}
                                                />
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
            ))}
        </div>
    );
};

// -------------------------------------------------------
// Tier Editor (rappel / royal)
// -------------------------------------------------------
const TierEditor = ({ tiers, onChange }) => {
    const parsed = typeof tiers === "string" ? JSON.parse(tiers || "{}") : tiers;
    const entries = Object.entries(parsed).map(([k, v]) => [k, v]);

    const handleTierChange = (index, field, value) => {
        const updated = [...entries];
        updated[index] = field === "threshold" ? [value, updated[index][1]] : [updated[index][0], value];
        const obj = {};
        updated.forEach(([k, v]) => {
            if (k !== "" && v !== "") obj[k] = parseFloat(v);
        });
        onChange(JSON.stringify(obj));
    };

    const addTier = () => {
        const obj = { ...parsed, "": 0 };
        onChange(JSON.stringify(obj));
    };

    const removeTier = (index) => {
        const updated = [...entries];
        updated.splice(index, 1);
        const obj = {};
        updated.forEach(([k, v]) => {
            obj[k] = parseFloat(v);
        });
        onChange(JSON.stringify(obj));
    };

    return (
        <div className="space-y-2">
            <div className="grid grid-cols-[1fr_1fr_auto] gap-2 text-xs text-neutral-600 font-medium">
                <span>Limiar (API)</span>
                <span>Valor (€)</span>
                <span></span>
            </div>
            {entries.map(([threshold, reward], idx) => (
                <div key={idx} className="grid grid-cols-[1fr_1fr_auto] gap-2 items-center">
                    <input
                        type="number"
                        value={threshold}
                        onChange={(e) => handleTierChange(idx, "threshold", e.target.value)}
                        className={fieldClass()}
                        placeholder="Ex: 1000"
                    />
                    <input
                        type="number"
                        value={reward}
                        onChange={(e) => handleTierChange(idx, "reward", e.target.value)}
                        className={fieldClass()}
                        placeholder="Ex: 100"
                    />
                    <button
                        type="button"
                        onClick={() => removeTier(idx)}
                        className="text-red-500 hover:text-red-700 text-sm font-bold px-2"
                    >
                        x
                    </button>
                </div>
            ))}
            <button
                type="button"
                onClick={addTier}
                className="text-primary text-sm font-medium hover:underline"
            >
                + Adicionar patamar
            </button>
        </div>
    );
};

// -------------------------------------------------------
// Main Page
// -------------------------------------------------------
export default function CommissionSettings({ auth, settings, insuranceTypes, commissionRoles, creditManagers = [] }) {
    const { flash } = usePage().props;
    const [changes, setChanges] = useState({});
    const [changeReason, setChangeReason] = useState("");
    const [saving, setSaving] = useState(false);
    const [newGcException, setNewGcException] = useState({ user_id: "", percentage: "" });

    useEffect(() => {
        if (flash?.success) {
            handleToast({ message: flash.success, type: "success" });
            setChanges({});
            setChangeReason("");
        }
        if (flash?.error) {
            handleToast({ message: flash.error, type: "error" });
        }
    }, [flash]);

    const hasChanges = Object.keys(changes).length > 0;

    const allSettings = Object.values(settings || {}).flat();

    const onChangeRate = useCallback((id, value) => {
        setChanges((prev) => {
            const setting = allSettings.find((s) => s.id === id);
            if (setting && setting.setting_value === value) {
                const next = { ...prev };
                delete next[id];
                return next;
            }
            return { ...prev, [id]: value };
        });
    }, [allSettings]);

    const onChangeJson = useCallback((id, value) => {
        setChanges((prev) => ({ ...prev, [id]: value }));
    }, []);

    // Always the general setting for the role — per-user exception rows (user_id
    // set) live in the same category and must never be picked up here.
    const getSettingValue = (category, role, slug, key) => {
        const setting = allSettings.find(
            (s) => s.category === category && s.role === role && s.insurance_type_slug === slug
                && s.setting_key === key && s.user_id == null
        );
        if (!setting) return null;
        return { id: setting.id, value: changes[setting.id] !== undefined ? changes[setting.id] : setting.setting_value };
    };

    // Per-GC exceptions to the credit_gc_process_fee rate. A row whose value was
    // emptied is a removed exception: kept in the DB for the audit trail, hidden here.
    const gcExceptions = allSettings
        .filter((s) => s.category === "credit_gc_process_fee" && s.user_id != null && s.setting_key === "percentage")
        .map((s) => ({ ...s, value: changes[s.id] !== undefined ? changes[s.id] : s.setting_value }))
        .filter((s) => String(s.value).trim() !== "")
        .sort((a, b) => (a.user_name || "").localeCompare(b.user_name || ""));

    const gcExceptionUserIds = new Set(gcExceptions.map((s) => String(s.user_id)));
    const gcCandidates = creditManagers.filter((u) => !gcExceptionUserIds.has(String(u.id)));

    const handleAddGcException = () => {
        const rate = normalizeRate(newGcException.percentage);
        if (!newGcException.user_id || rate === "") return;

        router.post(route("admin.commission-settings.credit-gc-exception"), {
            user_id: newGcException.user_id,
            percentage: fromPct(rate),
            change_reason: changeReason || null,
        }, {
            preserveScroll: true,
            onSuccess: () => setNewGcException({ user_id: "", percentage: "" }),
        });
    };

    const handleSave = () => {
        setSaving(true);
        const changesArray = Object.entries(changes).map(([id, value]) => ({
            id: parseInt(id),
            setting_value: value,
        }));

        router.post(route("admin.commission-settings.update"), {
            changes: changesArray,
            change_reason: changeReason || null,
        }, {
            onFinish: () => setSaving(false),
        });
    };

    const handleCancel = () => {
        setChanges({});
        setChangeReason("");
    };

    const slugs = insuranceTypes?.map((t) => t.slug) || ["home-life", "full-life", "health-hospitalization", "personal-accidents"];

    // Category-specific settings
    const firstYearSettings = allSettings.filter((s) => s.category === "first_year");
    const walletSettings = allSettings.filter((s) => s.category === "wallet");
    const walletExtraSettings = allSettings.filter((s) => s.category === "wallet_extra");
    const globalSettings = allSettings.filter((s) => s.category === "global");

    const firstYearRoles = [...new Set(firstYearSettings.map((s) => s.role))].filter(Boolean);
    const walletRoles = [...new Set(walletSettings.map((s) => s.role))].filter(Boolean);
    const walletExtraRoles = [...new Set(walletExtraSettings.map((s) => s.role))].filter(Boolean);
    const globalRoles = [...new Set(globalSettings.map((s) => s.role))].filter(Boolean);

    return (
        <>
            <Head title="Configurações de Comissões" />
            <AuthenticatedLayout user={auth.user} news={true}>
                <div className="py-8">
                    <div className="max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-4">
                        <div className="bg-white rounded-2xl p-6 flex items-start justify-between gap-4">
                            <div>
                                <h2 className="text-2xl font-black text-primary">Configurações de Comissões</h2>
                                <p className="text-sm text-neutral-600 mt-1">
                                    Configure as taxas de comissão, patamares de rappel e royal para cada cargo.
                                </p>
                            </div>
                            <Link
                                href={route("admin.commission-settings.history")}
                                className="shrink-0 text-sm text-primary font-semibold underline underline-offset-2 hover:opacity-70"
                            >
                                Ver Histórico
                            </Link>
                        </div>

                        {/* 1. First Year Commissions */}
                        <Section title="Comissões 1º Ano" defaultOpen={true}>
                            <InsuranceRateTable
                                category="first_year"
                                roles={firstYearRoles}
                                slugs={slugs}
                                settings={firstYearSettings}
                                changes={changes}
                                onChangeRate={onChangeRate}
                            />
                        </Section>

                        {/* 2. Wallet Commissions */}
                        <Section title="Comissões de Carteira">
                            <InsuranceRateTable
                                category="wallet"
                                roles={walletRoles}
                                slugs={slugs}
                                settings={[...walletSettings, ...walletExtraSettings]}
                                changes={changes}
                                onChangeRate={onChangeRate}
                                showExtra={walletExtraRoles.length > 0}
                            />
                        </Section>

                        {/* 3. Global Commissions */}
                        <Section title="Comissões Globais (Hierarquia)">
                            <InsuranceRateTable
                                category="global"
                                roles={globalRoles}
                                slugs={slugs}
                                settings={globalSettings}
                                changes={changes}
                                onChangeRate={onChangeRate}
                            />
                        </Section>

                        {/* 4. Rappel */}
                        <Section title="Rappel (Bónus por Patamares)">
                            {commissionRoles
                                .filter((role) => allSettings.some((s) => s.category === "rappel" && s.role === role))
                                .map((role) => {
                                    const tiersSetting = getSettingValue("rappel", role, null, "tiers");
                                    const slugsSetting = getSettingValue("rappel", role, null, "insurance_types_slugs");
                                    return (
                                        <div key={role} className="border border-neutral-100 rounded-2xl p-4 mb-4">
                                            <h4 className="font-bold text-primary mb-3">{ROLE_LABELS[role] || role}</h4>
                                            {slugsSetting && (
                                                <p className="text-xs text-neutral-600 mb-3">
                                                    Tipos de seguro elegíveis:{" "}
                                                    {JSON.parse(slugsSetting.value || "[]")
                                                        .map((s) => SLUG_LABELS[s] || s)
                                                        .join(", ")}
                                                </p>
                                            )}
                                            {tiersSetting && (
                                                <TierEditor
                                                    tiers={tiersSetting.value}
                                                    onChange={(v) => onChangeJson(tiersSetting.id, v)}
                                                />
                                            )}
                                        </div>
                                    );
                                })}
                        </Section>

                        {/* 5. Royal (Funding) */}
                        <Section title="Royal (Financiamentos)">
                            {commissionRoles
                                .filter((role) => allSettings.some((s) => s.category === "royal" && s.role === role))
                                .map((role) => {
                                    const threshold = getSettingValue("royal", role, null, "threshold");
                                    const pctBelow = getSettingValue("royal", role, null, "percentage_below");
                                    const pctQualified = getSettingValue("royal", role, null, "percentage_qualified");
                                    const tiersSetting = getSettingValue("royal", role, null, "tiers");
                                    return (
                                        <div key={role} className="border border-neutral-100 rounded-2xl p-4 mb-4">
                                            <h4 className="font-bold text-primary mb-3">{ROLE_LABELS[role] || role}</h4>
                                            <div className="grid grid-cols-1 md:grid-cols-3 gap-4 mb-4">
                                                {threshold && (
                                                    <RateInput
                                                        label="Limiar de qualificação"
                                                        money
                                                        value={threshold.value}
                                                        onChange={(v) => onChangeRate(threshold.id, v)}
                                                        suffix="€"
                                                        step="1"
                                                    />
                                                )}
                                                {pctBelow && (
                                                    <RateInput
                                                        label="% abaixo do limiar"
                                                        value={pct(pctBelow.value)}
                                                        onChange={(v) => onChangeRate(pctBelow.id, fromPct(v))}
                                                    />
                                                )}
                                                {pctQualified && (
                                                    <RateInput
                                                        label="% acima do limiar"
                                                        value={pct(pctQualified.value)}
                                                        onChange={(v) => onChangeRate(pctQualified.id, fromPct(v))}
                                                    />
                                                )}
                                            </div>
                                            <p className="text-xs text-neutral-600 font-medium mb-2">Patamares de Royal</p>
                                            {tiersSetting && (
                                                <TierEditor
                                                    tiers={tiersSetting.value}
                                                    onChange={(v) => onChangeJson(tiersSetting.id, v)}
                                                />
                                            )}
                                        </div>
                                    );
                                })}
                        </Section>

                        {/* 6. Wallet Unlock */}
                        <Section title="Desbloqueio de Carteira">
                            <p className="text-xs text-neutral-600 mb-4">
                                API necessário para o desbloqueio da carteira. Um campo em branco
                                significa que o cargo ainda não tem limiar definido.
                            </p>
                            <div className="space-y-4">
                                {commissionRoles
                                    .filter((role) => allSettings.some((s) => s.category === "wallet_unlock" && s.role === role))
                                    .map((role) => {
                                        const setting = getSettingValue("wallet_unlock", role, null, "api_threshold");
                                        return setting ? (
                                            <div key={role} className="flex items-center gap-4">
                                                <span className="font-medium text-sm w-48">{ROLE_LABELS[role] || role}</span>
                                                <RateInput
                                                    label="API necessário"
                                                    money
                                                    value={setting.value}
                                                    onChange={(v) => onChangeRate(setting.id, v)}
                                                    suffix="€ API"
                                                    step="1000"
                                                    placeholder="Por definir"
                                                    blankWhenZero
                                                />
                                            </div>
                                        ) : null;
                                    })}
                            </div>
                        </Section>

                        {/* 6b. Funding annual target */}
                        <Section title="Meta Anual de Financiamentos">
                            <p className="text-xs text-neutral-600 mb-4">
                                Objetivo mostrado na barra "Meta de financiamentos" da dashboard pessoal. É comparado com as escrituras dos últimos 12 meses (12 meses móveis), não do ano civil.
                            </p>
                            <div className="space-y-4">
                                {commissionRoles
                                    .filter((role) => allSettings.some((s) => s.category === "funding_target" && s.role === role))
                                    .map((role) => {
                                        const setting = getSettingValue("funding_target", role, null, "annual_amount");
                                        return setting ? (
                                            <div key={role} className="flex items-center gap-4">
                                                <span className="font-medium text-sm w-48">{ROLE_LABELS[role] || role}</span>
                                                <RateInput
                                                    label="Meta anual"
                                                    money
                                                    value={setting.value}
                                                    onChange={(v) => onChangeRate(setting.id, v)}
                                                    suffix="€"
                                                    step="5000"
                                                />
                                            </div>
                                        ) : null;
                                    })}
                            </div>
                        </Section>

                        {/* 7. Funding Global */}
                        <Section title="Comissões Globais de Financiamento">
                            <div className="space-y-4">
                                {commissionRoles
                                    .filter((role) => allSettings.some((s) => s.category === "funding_global" && s.role === role))
                                    .map((role) => {
                                        const setting = getSettingValue("funding_global", role, null, "commission_rate");
                                        return setting ? (
                                            <div key={role} className="flex items-center gap-4">
                                                <span className="font-medium text-sm w-48">{ROLE_LABELS[role] || role}</span>
                                                <RateInput
                                                    label="Taxa de comissão"
                                                    value={pct(setting.value)}
                                                    onChange={(v) => onChangeRate(setting.id, fromPct(v))}
                                                />
                                            </div>
                                        ) : null;
                                    })}
                            </div>
                        </Section>

                        {/* 7b. Gestor(a) de Crédito — comissão por processo atribuído (LF-148).
                            Substitui o antigo "Override Gestor(a) de Crédito" (0,225% sobre a
                            estrutura), que fica oculto: a linha credit_team_override continua na
                            BD apenas para regenerações históricas. */}
                        <Section title="Comissão Gestor(a) de Crédito (por processo)">
                            <p className="text-xs text-neutral-600 mb-4">
                                Percentagem que a Gestor(a) de Crédito recebe sobre o montante
                                escriturado de cada processo de crédito que lhe está atribuído,
                                independentemente de quem o produziu. Sem fundo de retenção sobre
                                esta comissão. Ex.: 0,25%.
                            </p>
                            <div className="space-y-4">
                                {[...new Set(allSettings.filter((s) => s.category === "credit_gc_process_fee" && s.user_id == null).map((s) => s.role))]
                                    .filter(Boolean)
                                    .map((role) => {
                                        const setting = getSettingValue("credit_gc_process_fee", role, null, "percentage");
                                        return setting ? (
                                            <div key={role} className="flex items-center gap-4">
                                                <span className="font-medium text-sm w-48">{ROLE_LABELS[role] || role}</span>
                                                <RateInput
                                                    label="Comissão GC por processo atribuído (%)"
                                                    value={pct3(setting.value)}
                                                    onChange={(v) => onChangeRate(setting.id, fromPct(v))}
                                                />
                                            </div>
                                        ) : null;
                                    })}
                                {!allSettings.some((s) => s.category === "credit_gc_process_fee" && s.user_id == null) && (
                                    <p className="text-sm text-neutral-600">Sem configuração encontrada. Execute o seeder primeiro.</p>
                                )}
                            </div>

                            {/* Exceções por gestora: a taxa acima continua a valer para todas
                                as restantes. Remover uma exceção limpa o valor da linha em vez
                                de a apagar, para o histórico de alterações não se perder. */}
                            <div className="mt-8 border-t border-neutral-100 pt-6">
                                <h4 className="font-bold text-primary mb-1">Exceções por gestora</h4>
                                <p className="text-xs text-neutral-600 mb-4">
                                    Percentagem específica para uma gestora de crédito. Todas as
                                    gestoras sem exceção continuam com a taxa geral acima.
                                </p>

                                {gcExceptions.length === 0 ? (
                                    <p className="text-sm text-neutral-600 mb-4">Sem exceções definidas.</p>
                                ) : (
                                    <div className="space-y-3 mb-6">
                                        {gcExceptions.map((exception) => (
                                            <div key={exception.id} className="flex items-end gap-4">
                                                <span className="font-medium text-sm w-48 pb-2">{exception.user_name}</span>
                                                <RateInput
                                                    label="Comissão por processo atribuído (%)"
                                                    value={pct3(exception.value)}
                                                    onChange={(v) => onChangeRate(exception.id, fromPct(v))}
                                                />
                                                <button
                                                    type="button"
                                                    onClick={() => onChangeRate(exception.id, "")}
                                                    className="text-sm text-red-600 hover:underline pb-2"
                                                >
                                                    Remover
                                                </button>
                                            </div>
                                        ))}
                                    </div>
                                )}

                                <div className="flex items-end gap-4">
                                    <div className="flex flex-col gap-1">
                                        <label className="text-xs text-neutral-600 font-medium">Gestora de crédito</label>
                                        <select
                                            value={newGcException.user_id}
                                            onChange={(e) => setNewGcException((p) => ({ ...p, user_id: e.target.value }))}
                                            className={cn(fieldClass(), "pr-10 min-w-56")}
                                        >
                                            <option value="">Selecionar…</option>
                                            {gcCandidates.map((u) => (
                                                <option key={u.id} value={u.id}>{u.name}</option>
                                            ))}
                                        </select>
                                    </div>
                                    <RateInput
                                        label="Comissão por processo atribuído (%)"
                                        value={newGcException.percentage}
                                        onChange={(v) => setNewGcException((p) => ({ ...p, percentage: v }))}
                                    />
                                    <button
                                        type="button"
                                        onClick={handleAddGcException}
                                        disabled={!newGcException.user_id || normalizeRate(newGcException.percentage) === ""}
                                        className="pb-2 text-sm font-medium text-primary hover:underline disabled:text-neutral-400 disabled:no-underline disabled:cursor-not-allowed"
                                    >
                                        + Adicionar exceção
                                    </button>
                                </div>
                                {gcCandidates.length === 0 && creditManagers.length > 0 && (
                                    <p className="text-xs text-neutral-600 mt-2">Todas as gestoras de crédito já têm exceção definida.</p>
                                )}
                                {creditManagers.length === 0 && (
                                    <p className="text-xs text-neutral-600 mt-2">Não existem utilizadores com o cargo de Gestor(a) de Crédito.</p>
                                )}
                            </div>
                        </Section>

                        {/* 8. Retention Fund */}
                        <Section title="Fundo de Retenção">
                            {(() => {
                                const setting = getSettingValue("retention", null, null, "percentage");
                                return setting ? (
                                    <RateInput
                                        label="Percentagem do fundo de retenção"
                                        value={pct(setting.value)}
                                        onChange={(v) => onChangeRate(setting.id, fromPct(v))}
                                    />
                                ) : (
                                    <p className="text-sm text-neutral-600">Sem configuração encontrada. Execute o seeder primeiro.</p>
                                );
                            })()}
                        </Section>
                    </div>
                </div>

                {/* Sticky Save Bar */}
                {hasChanges && (
                    <div
                        className="fixed lf-lift-above-cookies left-0 right-0 bg-white border-t border-neutral-100 shadow-lg z-50 px-6 py-4"
                        // Colada ao fundo (base 0); a regra soma-lhe a altura do aviso de cookies.
                        style={{ "--lf-lift-base": "0px" }}
                    >
                        <div className="max-w-5xl mx-auto flex items-center justify-between gap-4">
                            <div className="flex items-center gap-3 flex-1">
                                <span className="text-sm font-medium text-primary">
                                    {Object.keys(changes).length} alteração(ões) pendente(s)
                                </span>
                                <input
                                    type="text"
                                    value={changeReason}
                                    onChange={(e) => setChangeReason(e.target.value)}
                                    placeholder="Razão da alteração (opcional)"
                                    className={cn(fieldClass(), "flex-1 max-w-md")}
                                />
                            </div>
                            <div className="flex items-center gap-3">
                                <SecondaryButton onClick={handleCancel} disabled={saving}>
                                    Cancelar
                                </SecondaryButton>
                                <PrimaryButton onClick={handleSave} disabled={saving}>
                                    {saving ? "A guardar..." : "Guardar Alterações"}
                                </PrimaryButton>
                            </div>
                        </div>
                    </div>
                )}
            </AuthenticatedLayout>
        </>
    );
}
