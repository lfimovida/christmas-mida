import UserAvatar from "@/Components/UserAvatar";

const formatValue = (value, unit) => {
    const n = Number(value || 0).toLocaleString("de-DE", {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
    return unit === "€" ? `${n} €` : `${n} ${unit}`;
};

// Medal accent for the top three positions; plain for the rest.
const RANK_STYLE = {
    1: { ring: "ring-2 ring-amber-400", badge: "bg-amber-400 text-white", glow: "bg-amber-50" },
    2: { ring: "ring-2 ring-gray-300", badge: "bg-gray-300 text-gray-800", glow: "bg-gray-50" },
    3: { ring: "ring-2 ring-orange-300", badge: "bg-orange-300 text-white", glow: "bg-orange-50" },
};
const DEFAULT_RANK_STYLE = { ring: "", badge: "bg-primary text-white", glow: "bg-white" };

export default function RankingList({ items = [], unit = "€" }) {
    if (!items.length) {
        return (
            <div className="flex flex-col items-center justify-center py-16 text-center text-gray-400">
                <div className="text-4xl mb-2">🏆</div>
                <p className="text-sm">Sem produção registada neste período.</p>
            </div>
        );
    }

    return (
        <div className="flex flex-col gap-2 sm:gap-3">
            {items.map((item) => {
                const style = RANK_STYLE[item.rank] || DEFAULT_RANK_STYLE;
                return (
                    <div
                        key={item.id ?? item.rank}
                        className={`flex items-center gap-3 sm:gap-4 rounded-xl border border-gray-200 p-3 sm:p-4 ${style.glow} ${style.ring}`}
                    >
                        <div
                            className={`flex-shrink-0 flex items-center justify-center w-8 h-8 sm:w-9 sm:h-9 rounded-full text-sm font-bold ${style.badge}`}
                        >
                            {item.rank}
                        </div>
                        <div className="flex-shrink-0">
                            <UserAvatar
                                photo={item.avatar}
                                name={item.name}
                                size="w-10 h-10 sm:w-12 sm:h-12"
                            />
                        </div>
                        <div className="flex-1 min-w-0 flex flex-col">
                            <div className="text-primary text-xs sm:text-sm font-bold truncate">
                                {item.name}
                            </div>
                            {item.email && (
                                <div className="text-lf-light-blue text-[11px] sm:text-xs truncate">
                                    {item.email}
                                </div>
                            )}
                        </div>
                        <div className="flex-shrink-0 text-primary text-xs sm:text-base font-bold whitespace-nowrap">
                            {formatValue(item.value, unit)}
                        </div>
                    </div>
                );
            })}
        </div>
    );
}
