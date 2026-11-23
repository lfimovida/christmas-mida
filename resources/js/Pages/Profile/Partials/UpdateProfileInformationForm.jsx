import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { handleToast } from '@/Components/toast';
import { useState } from 'react';

export default function UpdateProfileInformation({ mustVerifyEmail, status, pendingEmail = null, className = '' }) {
    const user = usePage().props.auth.user;

    const { data, setData, patch, errors, processing } = useForm({
        name: user.name,
        email: user.email,
        agent_code: user.agent_code || '',
    });

    // LF-1819 — cancela o pedido de email novo. Manda os valores ATUAIS da
    // conta (o pedido exige nome e email), não o que estiver por gravar no
    // formulário: cancelar não grava mais nada.
    const [cancelling, setCancelling] = useState(false);
    const cancelPendingEmail = () => {
        router.patch(route('profile.update'), {
            name: user.name,
            email: user.email,
            agent_code: user.agent_code || '',
            cancel_pending_email: true,
        }, {
            preserveScroll: true,
            onSuccess: (page) => {
                if (page.props.status === 'pending-email-cancelled') {
                    setData('email', page.props.auth.user.email);
                }
            },
            onStart: () => setCancelling(true),
            onFinish: () => setCancelling(false),
        });
    };

    const submit = (e) => {
        e.preventDefault();

        patch(route('profile.update'), {
            onSuccess: (page) => {
                // LF-1819 — UMA mensagem por gravação (validação de 13/11, ponto 9):
                // sai o «Guardado.» ao lado do botão; e quando o servidor devolve um
                // estado (link enviado, limite, falha) é esse texto, no ecrã, que diz
                // o que aconteceu — o toast «Perfil atualizado» seria falso aí.
                if (page?.props?.status) return;
                handleToast({
                    type: 'success',
                    message: 'Perfil atualizado com sucesso!',
                    description: 'As suas informações foram guardadas.',
                });
            },
            onError: (errors) => {
                // Extract error message - handle both string and array formats
                let errorMessage = 'Ocorreu um erro ao atualizar o perfil. Por favor, tente novamente.';
                
                // Check for specific field errors
                if (errors.name) {
                    errorMessage = Array.isArray(errors.name) ? errors.name[0] : errors.name;
                } else if (errors.email) {
                    errorMessage = Array.isArray(errors.email) ? errors.email[0] : errors.email;
                } else if (errors.agent_code) {
                    errorMessage = Array.isArray(errors.agent_code) ? errors.agent_code[0] : errors.agent_code;
                } else if (errors.message) {
                    errorMessage = errors.message;
                }

                handleToast({
                    type: 'error',
                    message: 'Erro ao atualizar perfil',
                    description: errorMessage,
                });
            },
        });
    };

    return (
        <section className={className}>
            <header>
                <h2 className="text-lg font-medium text-neutral-900">Informações do Perfil</h2>

                <p className="mt-1 text-sm text-neutral-700">
                    Atualize as informações do seu perfil e endereço de email.
                </p>
            </header>

            <form onSubmit={submit} className="mt-6 space-y-6">
                <div>
                    <InputLabel htmlFor="name" value="Nome" />

                    <TextInput
                        id="name"
                        className="mt-1 block w-full"
                        value={data.name}
                        onChange={(e) => setData('name', e.target.value)}
                        required
                        isFocused
                        autoComplete="name"
                    />

                    <InputError className="mt-2" message={errors.name} />
                </div>

                <div>
                    <InputLabel htmlFor="email" value="Email" />

                    <TextInput
                        id="email"
                        type="email"
                        className="mt-1 block w-full"
                        value={data.email}
                        onChange={(e) => setData('email', e.target.value)}
                        required
                        autoComplete="username"
                    />

                    <InputError className="mt-2" message={errors.email} />
                </div>

                <div>
                    <InputLabel htmlFor="agent_code" value="Código de Agente" />

                    <TextInput
                        id="agent_code"
                        className="mt-1 block w-full"
                        value={data.agent_code}
                        onChange={(e) => setData('agent_code', e.target.value)}
                        autoComplete="off"
                    />

                    <InputError className="mt-2" message={errors.agent_code} />
                </div>

                {/* LF-100154 — o email novo só substitui o atual depois de confirmado pelo link. */}
                {mustVerifyEmail && (pendingEmail || user.email_verified_at === null) && (
                    <div>
                        <p className="text-sm mt-2 text-neutral-900">
                            {pendingEmail
                                ? <>Enviámos um link para <strong>{pendingEmail}</strong>. O email da conta só muda depois de o confirmar; até lá continua a ser o atual.{" "}</>
                                : <>O seu endereço de email ainda não foi verificado.{" "}</>}
                            {pendingEmail && (
                                <>
                                    <button
                                        type="button"
                                        onClick={cancelPendingEmail}
                                        disabled={cancelling}
                                        className="group/cancel-email inline-flex min-h-[44px] items-center text-sm text-neutral-700 hover:text-neutral-900 focus-visible:outline-none"
                                    >
                                        <span className="rounded-lg underline group-focus-visible/cancel-email:ring-2 group-focus-visible/cancel-email:ring-offset-1 group-focus-visible/cancel-email:ring-accent">
                                            Cancelar a mudança de email
                                        </span>
                                        <span aria-hidden="true">·</span>
                                    </button>
                                    {" "}
                                </>
                            )}
                            <Link
                                href={route('verification.send')}
                                method="post"
                                as="button"
                                className="underline text-sm text-neutral-700 hover:text-neutral-900 rounded-lg focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500"
                            >
                                Clique aqui para reenviar o email de verificação.
                            </Link>
                        </p>
                    </div>
                )}

                {status === 'verification-link-sent' && (
                    <div className="mt-2 font-medium text-sm text-green-600">
                        Enviámos um novo link de verificação.
                    </div>
                )}
                {status === 'verification-link-failed' && (
                    <div className="mt-2 font-medium text-sm text-red-600">
                        Não foi possível enviar o email de confirmação, por isso o email da conta não foi alterado. Tente novamente mais tarde.
                    </div>
                )}
                {status === 'verification-link-throttled' && (
                    <div className="mt-2 font-medium text-sm text-red-600">
                        Já enviámos vários emails de confirmação na última hora. Aguarde um pouco antes de tentar de novo; nada foi alterado.
                    </div>
                )}
                {status === 'email-changed' && (
                    <div className="mt-2 font-medium text-sm text-green-600">
                        Email confirmado: a conta passou a usar o endereço novo.
                    </div>
                )}
                {status === 'pending-email-taken' && (
                    <div className="mt-2 font-medium text-sm text-red-600">
                        Esse endereço passou entretanto a pertencer a outra conta; o email da conta não foi alterado.
                    </div>
                )}

                {status === 'pending-email-cancelled' && (
                    <div className="mt-2 font-medium text-sm text-green-600">
                        Pedido cancelado: o email da conta continua a ser {user.email}. O link enviado deixou de funcionar.
                    </div>
                )}

                <div className="flex items-center gap-4">
                    <PrimaryButton disabled={processing}>Guardar</PrimaryButton>
                </div>
            </form>
        </section>
    );
}
