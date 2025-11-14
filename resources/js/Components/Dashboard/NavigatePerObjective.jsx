import CardObjective from "./CardObjective";

export default function NavigatePerObjective({ cards }) {
    // Default cards if none provided
    const defaultCards = [
        { title: "Propostas", route: `${route("coming-soon")}?feature=${encodeURIComponent("Propostas")}` },
        { title: "Simular", route: `${route("coming-soon")}?feature=${encodeURIComponent("Simular")}` },
        { title: "Submeter", route: `${route("coming-soon")}?feature=${encodeURIComponent("Submeter")}` },
    ];
    
    const cardsToRender = cards || defaultCards;

    return (
        <div className="flex flex-col gap-y-3 sm:gap-y-5">
            <span className="text-lf-blue font-black text-lg sm:text-xl">
                Navegar por objectivo
            </span>

            <div className="bg-lf-light-blue rounded-3xl w-full p-3 sm:p-5">
                {/* Mobile: Grid layout (columns) */}
                <div className="grid grid-cols-2 sm:hidden gap-2">
                    {cardsToRender.map((card, index) => (
                        <CardObjective
                            key={index}
                            title={card.title}
                            route={card.route}
                        />
                    ))}
                </div>

                {/* Desktop: Horizontal scroll layout */}
                <div className="hidden sm:flex items-center h-28">
                    {/* Mais Button */}
                    <span className="text-xs sm:text-sm text-lf-blue whitespace-nowrap flex-shrink-0 mr-4">{`<< Mais`}</span>

                    {/* Cards Container */}
                    <div className="flex space-x-2 overflow-x-auto flex-1">
                        {cardsToRender.map((card, index) => (
                            <CardObjective
                                key={index}
                                title={card.title}
                                route={card.route}
                            />
                        ))}
                    </div>
                </div>
            </div>
        </div>
    );
}
