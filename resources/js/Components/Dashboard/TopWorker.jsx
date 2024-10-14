export default function TopWorker({
    name = "Nome Apelido",
    value = 45789,
    Avatar,
}) {
    const outputValue = value.toLocaleString('fr-FR')
    return (
        <div>
            <div className="flex flex-col items-center">
                {Avatar}
                <span className="text-xs font-black">{name}</span>
                <span className="text-lf-blue text-xs text-center">{outputValue} API</span>
            </div>
        </div>
    );
}
