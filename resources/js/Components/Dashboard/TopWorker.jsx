import { formatMoneyPt, formatNumberPt } from "@/lib/formatPt";
// No default name or value: the mock ones ("Nome Apelido", 45789) were being
// rendered whenever a ranking came back empty, so an empty podium read as three
// real people with a real number.
//
// hideValue drops the figure and shows the place instead. Insurance production
// of other people at the viewer's own level is not disclosed — the ranking page
// applies the same rule — but the order still has to be readable, otherwise
// three names in a row say nothing about who is ahead.
export default function TopWorker({
    name = "",
    value = 0,
    unit = "API",
    hideValue = false,
    position = null,
    Avatar,
}) {
    const outputValue = formatNumberPt(value)
    return (
        <div>
            <div className="flex flex-col items-center">
                {Avatar}
                <span className="text-primary text-xs font-black">{name}</span>
                <span className="text-accent-ink text-xs text-center">
                    {hideValue
                        ? (position ? `${position}.º lugar` : "")
                        : (unit === "€" ? formatMoneyPt(value) : `${outputValue} ${unit}`)}
                </span>
            </div>
        </div>
    );
}
