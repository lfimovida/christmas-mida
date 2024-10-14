import CardObjective from "./CardObjective";

export default function NavigatePerObjective() {
    return (
        <div className="flex flex-col gap-y-5 w-80">
            <span className="text-lf-blue font-black text-xl">
                Navegar por objectivo
            </span>

            <div className="relative flex items-center bg-lf-light-blue rounded-3xl w-full h-36 pl-5 space-x-4">
                {/* Mais Button */}
                <span className="text-sm text-lf-blue">{`<< Mais`}</span>

                {/* Cards Container */}
                <div className="flex space-x-2">
                    <CardObjective
                        title="Propostas"
                        route={route("homepage")}
                    />
                    <CardObjective title="Simular" route={route("homepage")} />
                </div>

                {/* Submeter Card - Absolute Positioning */}
                <div className="absolute right-0 transform translate-x-[70px]">
                    <CardObjective backgroundColor="bg-lf-blue" title="Submeter" route={route("homepage")} />
                </div>
            </div>
        </div>
    );
}
