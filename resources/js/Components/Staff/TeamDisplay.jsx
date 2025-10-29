import MemberDisplay from "./MemberDisplay";
import Avatar, { genConfig } from "react-nice-avatar";

export default function TeamDisplay({ title, people, currentUser }) {
    return (
        <div className="flex flex-col items-center justify center gap-5">
            <span className="text-lf-blue text-lg font-black ">{title}</span>
            <div className="bg-white rounded-2xl p-10 w-full">
                <div className="grid grid-cols-5 gap-10">
                    {people.map((person, i) => (
                        <MemberDisplay
                            key={i}
                            Avatar={
                                <img
                                    className="w-24 h-24 rounded-full object-cover"
                                    src="img/default-avatar.png"
                                />
                            }
                            user={person}
                            currentUser={currentUser}
                        />
                    ))}
                </div>
            </div>
        </div>
    );
}
