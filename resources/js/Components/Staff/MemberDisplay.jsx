import { Link, router } from "@inertiajs/react";
import { hasStaffManagementAccess } from "@/Utils/permissions";
import UserAvatar from "../UserAvatar";
import { Button } from "@/Components/ui/button";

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
                <span className="mt-1 text-sm text-center text-neutral-900 font-semibold">{user.name}</span>
                <span className="text-xs text-center text-wrap text-neutral-700">{user.role}</span>
                {user.agent_code && (
                    <span className="text-xs text-neutral-600">Código: {user.agent_code}</span>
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
                    <Button
                        onClick={handleEditClick}
                        variant="dark"
                        size="sm"
                        className="mt-2"
                        type="button"
                    >
                        Editar
                    </Button>
                )}
            </div>
        </div>
    );
}
