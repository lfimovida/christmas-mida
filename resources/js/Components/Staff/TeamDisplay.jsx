import MemberDisplay from "./MemberDisplay";

export default function TeamDisplay({ title, people, currentUser }) {
    return (
        <section className="flex flex-col gap-3">
            <h2 className="text-primary text-lg font-bold">{title}</h2>
            <div className="bg-white rounded-2xl shadow-sm p-6 w-full">
                <ul className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-6 relative z-0">
                    {people.map((person, i) => (
                        <li key={person?.id ?? i} className="relative z-auto">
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
