import { Head, useForm, router } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import TextInput from "@/Components/TextInput";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import { handleToast } from "@/Components/toast";
import { maybeCompressImage } from "@/lib/compressImage";

export default function VouchersEdit({ auth, voucher, users }) {
    const { data, setData, processing, errors } = useForm({
        name: voucher.name || "",
        user_id: voucher.user_id || "",
        file: null,
    });

    const submit = (e) => {
        e.preventDefault();

        const formData = new FormData();
        formData.append('_method', 'PATCH');
        formData.append('name', data.name);
        formData.append('user_id', data.user_id);
        if (data.file) {
            formData.append('file', data.file);
        }

        router.post(route("vouchers.update", voucher.id), formData, {
            forceFormData: true,
            onSuccess: () => {
                handleToast({
                    type: 'success',
                    message: 'Voucher atualizado com sucesso!',
                });
                setTimeout(() => {
                    router.visit(route("vouchers.manage"));
                }, 1500);
            },
            onError: (errors) => {
                handleToast({
                    type: 'error',
                    message: 'Erro ao atualizar voucher',
                    description: errors.file || errors.user_id || errors.name || 'Ocorreu um erro. Por favor, tente novamente.',
                });
            },
        });
    };

    const handleFileChange = async (e) => {
        const file = e.target.files[0];
        if (file) {
            // Reject non-image files larger than 16MB
            if (!file.type.startsWith('image/') && file.size > 16 * 1024 * 1024) {
                handleToast({ type: 'error', message: 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.' });
                e.target.value = '';
                return;
            }
            try {
                const compressed = await maybeCompressImage(file);
                setData("file", compressed);
            } catch (err) {
                if (err?.imageTooLarge) {
                    handleToast({
                        message: 'Imagem demasiado grande',
                        type: 'error',
                        description: 'A imagem excede os limites de processamento do browser. Por favor, redimensione-a antes de carregar.',
                    });
                    e.target.value = '';
                }
            }
        }
    };

    const userOptions = users.map((user) => ({
        id: user.id,
        name: user.name,
    }));

    return (
        <>
            <Head title="Editar Voucher" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                        Editar Voucher
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-4xl mx-auto sm:px-6 lg:px-8">
                        <form onSubmit={submit} className="bg-white rounded-lg shadow-sm p-6 space-y-6">
                            <div className="flex flex-col">
                                <label className="text-primary uppercase font-bold mb-2">
                                    Ficheiro (deixe vazio para manter o atual)
                                </label>
                                {voucher.url && (
                                    <div className="mb-2">
                                        <a
                                            href={voucher.url}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="text-blue-600 hover:underline text-sm"
                                        >
                                            Ver ficheiro atual
                                        </a>
                                    </div>
                                )}
                                <input
                                    type="file"
                                    onChange={handleFileChange}
                                    className="rounded-full mt-1 block w-full bg-primary-light text-black border-none focus:border-none focus:ring-0"
                                />
                                {errors.file && (
                                    <span className="text-red-500 text-xs mt-1">{errors.file}</span>
                                )}
                                {data.file && (
                                    <div className="mt-2">
                                        <p className="text-sm text-neutral-700">
                                            Novo ficheiro selecionado: {data.file.name}
                                        </p>
                                    </div>
                                )}
                            </div>

                            <TextInput
                                title="Nome do Voucher"
                                value={data.name}
                                onChange={(e) => setData("name", e.target.value)}
                                errorMessage={errors.name}
                                optional
                            />

                            <SingleSelectionInput
                                title="Atribuir a utilizador *"
                                options={userOptions}
                                value={data.user_id}
                                onChange={(value) => setData("user_id", value)}
                                errorMessage={errors.user_id}
                                eloquent
                            />

                            <div className="flex gap-4 justify-end">
                                <SecondaryButton
                                    type="button"
                                    onClick={() => router.visit(route("vouchers.manage"))}
                                >
                                    Cancelar
                                </SecondaryButton>
                                <PrimaryButton type="submit" disabled={processing}>
                                    {processing ? "A guardar..." : "Atualizar Voucher"}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}








