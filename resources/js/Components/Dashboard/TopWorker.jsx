// No default name or value: the mock ones ("Nome Apelido", 45789) were being
// rendered whenever a ranking came back empty, so an empty podium read as three
// real people with a real number.
export default function TopWorker({
    name = "",
    value = 0,
    unit = "API",
    Avatar,
}) {
    const outputValue = value.toLocaleString('fr-FR')
    return (
        <div>
            <div className="flex flex-col items-center">
                {Avatar}
                <span className="text-primary text-xs font-black">{name}</span>
                <span className="text-accent text-xs text-center">{outputValue} {unit}</span>
            </div>
        </div>
    );
}
