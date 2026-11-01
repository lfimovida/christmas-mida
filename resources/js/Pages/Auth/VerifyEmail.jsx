import GuestLayout from '@/Layouts/LoginLayout';
import PrimaryButton from '@/Components/PrimaryButton';
import { Head, Link, useForm } from '@inertiajs/react';
import { logOut } from '@/lib/logout';

export default function VerifyEmail({ status }) {
    const { post, processing } = useForm({});

    const submit = (e) => {
        e.preventDefault();

        post(route('verification.send'));
    };

    return (
        <GuestLayout>
            <Head title="Verificação de Email" />

            {/* LF-100154 — só chega aqui uma conta criada por verificar (nenhum fluxo de hoje o faz). Pedir ajuda: /tickets não exige verificação. */}
            <div className="mb-4 text-sm text-neutral-700">
                Antes de continuar, confirme o seu endereço de email clicando no link que lhe enviámos.
                Se não recebeu o email, podemos enviar outro. Se o endereço estiver errado, pode corrigi-lo
                no <Link href={route('profile.edit')} className="underline hover:text-neutral-900">perfil</Link>, ou
                pedir ajuda num <Link href={route('tickets.index')} className="underline hover:text-neutral-900">ticket</Link>.
            </div>

            {status === 'verification-link-sent' && (
                <div className="mb-4 font-medium text-sm text-green-600">
                    Enviámos um link de verificação para o seu endereço de email.
                </div>
            )}

            {status === 'verification-link-failed' && (
                <div className="mb-4 font-medium text-sm text-red-600">
                    Não foi possível enviar o email de verificação. Tente novamente mais tarde ou contacte a administração.
                </div>
            )}

            <form onSubmit={submit}>
                <div className="mt-4 flex items-center justify-between">
                    <PrimaryButton disabled={processing}>Reenviar Email de Verificação</PrimaryButton>

                    <Link
                        href={route('logout')}
                        method="post"
                        as="button"
                        onClick={logOut}
                        className="underline text-sm text-neutral-700 hover:text-neutral-900 rounded-lg focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500"
                    >
                        Sair
                    </Link>
                </div>
            </form>
        </GuestLayout>
    );
}
