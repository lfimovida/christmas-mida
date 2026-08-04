export default function TopWorker({
    name = "Nome Apelido",
    value = 45789,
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
