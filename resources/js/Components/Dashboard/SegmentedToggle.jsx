import { FaInfoCircle } from "react-icons/fa";
import { IoCalendar, IoInfinite } from "react-icons/io5";
import { Tooltip, TooltipTrigger, TooltipContent, TooltipProvider } from "@/Components/ui/tooltip";

/**
 * The period switch, identical on the Pessoal and Equipa tabs. Shared as a
 * constant so the two cannot say the same thing in different words.
 */
export const PERIOD_OPTIONS = [
    {
        value: "month",
        label: "Mês atual",
        Icon: IoCalendar,
        title: "Considera apenas o mês corrente",
    },
    {
        value: "all",
        label: "Desde sempre",
        Icon: IoInfinite,
        title: "Considera todo o histórico, sem limite de datas",
    },
];

/**
 * The two-way switches on the dashboards: the period ("Mês atual / Desde sempre")
 * and, on the Equipa tab, what each card stands for ("Individual / Com equipa").
 *
 * One component so they cannot drift apart — they sit within a few hundred
 * pixels of each other and any difference in shape reads as a difference in
 * meaning. Labels collapse to icons on small screens, where the rail is tight.
 *
 * @param {Array<{value: string, label: string, Icon: Function, title?: string}>} options
 * @param {string} hint - optional ⓘ next to the switch, same as the counters use.
 * @param {boolean} keepLabels - keep the words on small screens too. Collapsing to
 *   an icon works for "Mês atual / Desde sempre", where a calendar and an infinity
 *   sign carry the meaning on their own. It does not work for pairs whose icon is
 *   a guess — "Estrutura / Individual" on the ranking page — so those opt out.
 */
export default function SegmentedToggle({ label, options, value, onChange, hint, hintLabel, keepLabels = false }) {
    return (
        <div className="flex items-center gap-1.5 self-start">
            {label && <span className="text-xs text-gray-500 mr-0.5">{label}</span>}

            <div
                role="group"
                aria-label={label || hintLabel}
                className="inline-flex shrink-0 rounded-full bg-neutral-100 p-1"
            >
                {options.map((option) => {
                    const active = option.value === value;
                    const Icon = option.Icon;

                    return (
                        <button
                            key={option.value}
                            type="button"
                            onClick={() => onChange?.(option.value)}
                            aria-pressed={active}
                            title={option.title}
                            className={`inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-semibold transition-colors ${
                                active
                                    ? "bg-white text-primary shadow-sm"
                                    : "text-neutral-500 hover:text-primary"
                            }`}
                        >
                            {Icon && <Icon size={14} className={active ? "text-accent" : ""} />}
                            <span className={keepLabels ? "" : "hidden sm:inline"}>{option.label}</span>
                        </button>
                    );
                })}
            </div>

            {hint && (
                <TooltipProvider>
                    <Tooltip>
                        <TooltipTrigger asChild>
                            <button
                                type="button"
                                aria-label={hintLabel || "O que isto muda"}
                                className="text-gray-400 hover:text-accent transition-colors flex-shrink-0"
                                onClick={(e) => e.preventDefault()}
                            >
                                <FaInfoCircle size={12} />
                            </button>
                        </TooltipTrigger>
                        <TooltipContent className="max-w-xs text-xs leading-relaxed">
                            {hint}
                        </TooltipContent>
                    </Tooltip>
                </TooltipProvider>
            )}
        </div>
    );
}
