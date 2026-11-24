import MemberDisplay from "./MemberDisplay";

// LF-1394 — com `selection` (modo de alteração em massa) cada pessoa tem uma
// caixa para a selecionar; sem ele a grelha é a de sempre.
export default function TeamDisplay({ title, people, currentUser, selection = null }) {
    return (
        <section className="flex flex-col gap-3">
            <h2 className="text-primary text-lg font-bold">{title}</h2>
            <div className="bg-white rounded-2xl shadow-sm p-6 w-full">
                <ul className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-6 relative z-0">
                    {people.map((person, i) => (
                        <li key={person?.id ?? i} className="relative z-auto">
                            {selection && person?.id != null && (
                                <label className="absolute left-0 top-0 z-10 flex min-h-11 min-w-11 sm:min-h-0 sm:min-w-0 items-center justify-center gap-1 rounded-full bg-white/90 px-2 py-1 text-xs text-neutral-700 shadow-sm">
                                    <input
                                        type="checkbox"
                                        checked={selection.isSelected(person.id)}
                                        onChange={() => selection.toggle(person)}
                                        aria-label={`Selecionar ${person.name}`}
                                    />
                                </label>
                            )}
                            <MemberDisplay
                                user={person}
                                currentUser={currentUser}
                            />
                        </li>
                    ))}
                </ul>
            </div>
        </section>
    );
}
