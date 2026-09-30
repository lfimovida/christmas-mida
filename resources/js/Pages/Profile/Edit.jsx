import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import DeleteUserForm from './Partials/DeleteUserForm';
import MicrositeLinkCard from './Partials/MicrositeLinkCard';
import UpdatePasswordForm from './Partials/UpdatePasswordForm';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm';
import { Head } from '@inertiajs/react';

export default function Edit({ auth, mustVerifyEmail, status, micrositeUrl = null, accountDeletionBlocked = null }) {
    return (
        <AuthenticatedLayout
            user={auth.user}
            header={<h2 className="font-semibold text-xl text-gray-800 leading-tight">Perfil</h2>}
        >
            <Head title="Perfil" />

            <div className="py-12">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
                    <div className="p-4 sm:p-8 bg-white shadow sm:rounded-lg">
                        <UpdateProfileInformationForm
                            mustVerifyEmail={mustVerifyEmail}
                            status={status}
                            className="max-w-xl"
                        />
                    </div>

                    {/* LF-100331 — o link vem do servidor (User::micrositeUrl): null
                        quando o microsite não está vivo, mesmo com slug. */}
                    {micrositeUrl && (
                        <div className="p-4 sm:p-8 bg-white shadow sm:rounded-lg">
                            <MicrositeLinkCard
                                url={micrositeUrl}
                                className="max-w-xl"
                            />
                        </div>
                    )}

                    <div className="p-4 sm:p-8 bg-white shadow sm:rounded-lg">
                        <UpdatePasswordForm className="max-w-xl" />
                    </div>

                    <div className="p-4 sm:p-8 bg-white shadow sm:rounded-lg">
                        {/* LF-100432 — com comissões/recibos/pagamentos/processos a
                            conta não se apaga: o servidor manda o texto a mostrar. */}
                        <DeleteUserForm className="max-w-xl" blockedReason={accountDeletionBlocked} />
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
