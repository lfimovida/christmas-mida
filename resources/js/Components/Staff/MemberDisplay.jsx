import { Link } from "@inertiajs/react";

export default function MemberDisplay({ user, Avatar }) {
    return (
        <div>
            <div className="flex flex-col items-center">
                {user.photo ? (
                    <img
                        className="w-24 h-24 rounded-full object-cover border-2 border-lf-blue"
                        src={`/storage/${user.photo}`}
                        alt={user.name}
                    />
                ) : (
                    Avatar
                )}
                <span className="text-xs text-center text-wrap font-bold">{user.role}</span>
                <span className="text-xs">{user.name}</span>
                {user.agent_code && (
                    <span className="text-xs text-gray-500">Código: {user.agent_code}</span>
                )}
                <Link 
                    href={route('staff.edit', user.id)}
                    className="mt-2 text-xs bg-lf-blue text-white px-2 py-1 rounded hover:bg-blue-600 transition-colors"
                >
                    Editar
                </Link>
            </div>
        </div>
    );
}
