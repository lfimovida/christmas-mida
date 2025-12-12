import { Link, router } from "@inertiajs/react";
import { hasStaffManagementAccess } from "@/Utils/permissions";

export default function MemberDisplay({ user, Avatar, currentUser }) {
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
            router.visit(route('dashboard.wallets', { user_id: user.id }));
        }
    };

    const walletValue = user?.wallet_value ?? 0;
    const isFinancialDirector = currentUser?.roles?.some(role => role.name === 'FinancialDirector');

    return (
        <div className="relative">
            <div className="flex flex-col items-center">
                {user.photo ? (
                    <img
                        className="w-24 h-24 rounded-full object-cover border-2 border-primary"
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
                {isFinancialDirector && walletValue > 0 && (
                    <Link
                        href={route('dashboard.wallets', { user_id: user.id })}
                        onClick={handleWalletClick}
                        className="mt-2 text-xs text-primary hover:text-accent font-semibold cursor-pointer hover:underline"
                    >
                        Valor em Carteira: {walletValue.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}€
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
