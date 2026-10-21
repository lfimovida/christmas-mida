import { Head, useForm, router } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import TextInput from "@/Components/TextInput";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import { handleToast } from "@/Components/toast";
import { maybeCompressImage } from "@/lib/compressImage";

export default function VouchersCreate({ auth, users }) {
    const { data, setData, post, processing, errors } = useForm({
        file: null,
        name: "",
        user_id: "",
    });

    const submit = (e) => {
        e.preventDefault();
        
        const file = data.file;

        if (!file) {
            alert("Por favor, selecione um ficheiro.");
            return;
        }
        
        if (!data.user_id) {
            alert("Por favor, selecione um utilizador.");
            return;
        }
        
        // Don't call setData during submission - it causes infinite loops
        // Instead, submit with the file directly from the input
        // Create a new form data object with the file
        const formData = new FormData();
        formData.append('file', file);
        formData.append('name', data.name || file.name);
        formData.append('user_id', data.user_id);
        
        // Use Inertia's router to post with FormData
        router.post(route("vouchers.store"), formData, {
            forceFormData: true,
            onSuccess: () => {
                handleToast({
                    type: 'success',
                    message: 'Voucher criado com sucesso!',
                    description: 'O voucher foi guardado e está disponível.',
                });
                // Small delay to show toast before redirect
                setTimeout(() => {
                    router.visit(route("vouchers.manage"));
                }, 1500);
            },
            onError: (errors) => {
                console.error("Form errors:", Object.keys(errors ?? {}).join(', '));
                handleToast({
                    type: 'error',
                    message: 'Erro ao criar voucher',
                    description: errors.file?.[0] || errors.message || 'Ocorreu um erro. Por favor, tente novamente.',
                });
            },
        });
    };

    const handleFileChange = async (e) => {
        const file = e.target.files?.[0];
        if (file) {
            // Reject non-image files larger than 16MB
            if (!file.type.startsWith('image/') && file.size > 16 * 1024 * 1024) {
                handleToast({ type: 'error', message: 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.' });
                e.target.value = '';
                return;
            }
            try {
                const compressed = await maybeCompressImage(file);
                // Use single setData call to avoid race condition where sequential
                // setData calls cause the file to be reset to null
                const updates = { file: compressed };
                if (!data.name) {
                    updates.name = file.name.replace(/\.[^/.]+$/, "");
                }
                setData(currentData => ({ ...currentData, ...updates }));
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
        } else {
            // Clear file if removed
            setData("file", null);
        }
    };

    const userOptions = users.map((user) => ({
        id: user.id,
        name: user.name,
    }));

    return (
        <>
            <Head title="Criar Voucher" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                        Criar Novo Voucher
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-4xl mx-auto sm:px-6 lg:px-8">
                        <form onSubmit={submit} className="bg-white rounded-lg shadow-sm p-6 space-y-6">
                            <div className="flex flex-col">
                                <label className="text-primary uppercase font-bold mb-2">
                                    Ficheiro *
                                </label>
                                <input
                                    type="file"
                                    name="file"
                                    onChange={handleFileChange}
                                    className="rounded-full mt-1 block w-full bg-primary-light text-black border-none focus:border-none focus:ring-0"
                                    required
                                />
                                {errors.file && (
                                    <span className="text-red-500 text-xs mt-1">{errors.file}</span>
                                )}
                                {data.file && (
                                    <div className="mt-2">
                                        <p className="text-sm text-neutral-700">
                                            Ficheiro selecionado: {data.file.name}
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
                                    {processing ? "A guardar..." : "Guardar Voucher"}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}

