import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import BusinessCardField from '@/Components/BusinessCardField';
import { usePage } from '@inertiajs/react';
import MicrositeLinkCard from './Partials/MicrositeLinkCard';
import UpdatePasswordForm from './Partials/UpdatePasswordForm';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm';
import { Head } from '@inertiajs/react';

export default function Edit({ auth, mustVerifyEmail, status, pendingEmail = null, micrositeUrl = null, businessCard = null }) {
    const { errors = {} } = usePage().props;
    return (
        <AuthenticatedLayout
            user={auth.user}
            header={<h2 className="font-semibold text-xl text-neutral-900 leading-tight">Perfil</h2>}
        >
            <Head title="Perfil" />

            <div className="py-12">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
                    <div className="p-4 sm:p-8 bg-white shadow-sm sm:rounded-lg">
                        <UpdateProfileInformationForm
                            mustVerifyEmail={mustVerifyEmail}
                            status={status}
                            pendingEmail={pendingEmail}
                            className="max-w-xl"
                        />
                    </div>

                    {/* LF-100331 — o link vem do servidor (User::micrositeUrl): null
                        quando o microsite não está vivo, mesmo com slug. */}
                    {micrositeUrl && (
                        <div className="p-4 sm:p-8 bg-white shadow-sm sm:rounded-lg">
                            <MicrositeLinkCard
                                url={micrositeUrl}
                                className="max-w-xl"
                            />
                        </div>
                    )}

                    {businessCard && (
                        <div className="p-4 sm:p-8 bg-white shadow-sm sm:rounded-lg">
                            <BusinessCardField
                                userId={businessCard.userId}
                                has={businessCard.has}
                                canManage
                                errors={errors}
                                className="max-w-xl"
                            />
                        </div>
                    )}

                    <div className="p-4 sm:p-8 bg-white shadow-sm sm:rounded-lg">
                        <UpdatePasswordForm className="max-w-xl" />
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
