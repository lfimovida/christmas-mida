import { Chart as ChartJS, LinearScale, Tooltip } from "chart.js";
import { formatNumberPt } from "@/lib/formatPt";

// LF-1485 — os gráficos seguiam o idioma do browser («25,000» num Chrome en-US
// ao lado de «25.000 €» nos cartões). Valores por defeito do Chart.js, postos
// uma vez: eixos lineares e etiquetas dos tooltips saem em pt-PT. Quem define o
// seu próprio callback continua a ganhar.
export const ptTickLabel = (value) => formatNumberPt(value);

export const ptTooltipLabel = (context) => {
    const raw = context.parsed && typeof context.parsed === "object" ? context.parsed.y ?? context.parsed.r : context.parsed;
    const value = formatNumberPt(raw ?? context.raw);
    const label = context.dataset?.label;
    return label ? `${label}: ${value}` : value;
};

export function applyPtChartDefaults() {
    // Os defaults destes dois só existem depois de registados.
    ChartJS.register(LinearScale, Tooltip);
    ChartJS.defaults.scales.linear.ticks.callback = ptTickLabel;
    ChartJS.defaults.plugins.tooltip.callbacks.label = ptTooltipLabel;
}

applyPtChartDefaults();
