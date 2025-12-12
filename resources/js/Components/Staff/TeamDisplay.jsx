import MemberDisplay from "./MemberDisplay";

export default function TeamDisplay({ title, people, currentUser }) {
    return (
        <div className="flex flex-col items-center justify center gap-5">
            <span className="text-primary text-lg font-black ">{title}</span>
            <div className="bg-white rounded-2xl p-10 w-full">
                <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-10 relative z-0">
                    {people.map((person, i) => (
                        <div key={i} className="relative z-auto">
                            <MemberDisplay
                                user={person}
                                currentUser={currentUser}
                            />
                        </div>
                    ))}
                </div>
            </div>
        </div>
    );
}
