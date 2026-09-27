import { Link, router } from "@inertiajs/react";
import { hasStaffManagementAccess } from "@/Utils/permissions";
import UserAvatar from "../UserAvatar";

export default function MemberDisplay({ user, currentUser }) {
    const handleEditClick = (e) => {
        e.preventDefault();
        e.stopPropagation();
        if (user?.id) {
            router.visit(route('staff.edit', user.id));
        }
    };

    const handleWalletClick = (e) => {
        e.preventDefault();
        e.stopPropagation();
        if (user?.id) {
            router.visit(route('dashboard.wallets', { user_id: user.id, mode: 'god' }));
        }
    };

    const walletValue = user?.wallet_value ?? 0;
    const isFinancialDirector = currentUser?.roles?.some(role => role.name === 'FinancialDirector');

    return (
        <div className="relative">
            <div className="flex flex-col items-center">
                <UserAvatar
                    photo={user.photo}
                    name={user.name}
                    size="lg"
                    className="border-2 border-primary"
                />
                <span className="text-xs text-center text-wrap font-bold">{user.role}</span>
                <span className="text-xs">{user.name}</span>
                {user.agent_code && (
                    <span className="text-xs text-gray-500">Código: {user.agent_code}</span>
                )}
                {isFinancialDirector && walletValue > 0 && (
                    <Link
                        href={route('dashboard.wallets', { user_id: user.id, mode: 'god' })}
                        onClick={handleWalletClick}
                        className="mt-2 text-xs text-primary hover:text-accent-ink font-semibold cursor-pointer hover:underline"
                    >
                        Valor em Carteira: {walletValue.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}€
                    </Link>
                )}
                {user?.candidate_id && (
                    <Link
                        href={route('academy.candidates.show', user.candidate_id)}
                        className="mt-2 text-xs text-accent-ink hover:text-primary font-semibold cursor-pointer hover:underline"
                    >
                        Ver Candidatura
                    </Link>
                )}
                {hasStaffManagementAccess(currentUser) && user?.id && (
                    <button
                        onClick={handleEditClick}
                        className="mt-2 text-xs bg-primary text-white px-3 py-2 rounded hover:bg-blue-600 transition-colors cursor-pointer"
                        type="button"
                    >
                        Editar
                    </button>
                )}
            </div>
        </div>
    );
}
