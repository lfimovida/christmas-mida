import { Head, useForm, router } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import TextInput from "@/Components/TextInput";
import CheckboxInput from "@/Components/CheckboxInput";
import SearchableMultiSelect from "@/Components/SearchableMultiSelect";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import SelectInput from "@/Components/SelectInput";
import InputError from "@/Components/InputError";
import { handleToast } from "@/Components/toast";
import { useState } from "react";
import { maybeCompressImage } from "@/lib/compressImage";

export default function DocumentsCreate({ auth, users, roles = [] }) {
    const [filePreview, setFilePreview] = useState(null);
    const [isPdf, setIsPdf] = useState(false);
    const [fileError, setFileError] = useState(null);

    const { data, setData, post, processing, errors } = useForm({
        file: null,
        name: "",
        is_public: false,
        assigned_role: "",
        assigned_user_ids: [],
    });

    const submit = (e) => {
        e.preventDefault();
        setFileError(null);

        const file = data.file;

        if (!file) {
            setFileError("Por favor, selecione um ficheiro.");
            handleToast({
                type: 'error',
                message: 'Ficheiro obrigatório',
                description: 'Por favor, selecione um ficheiro para fazer upload.',
            });
            return;
        }

        // Validate file size (16MB max) for non-image files only.
        // Images are compressed before upload so any size is acceptable here.
        const maxSizeInBytes = 16 * 1024 * 1024; // 16MB
        if (!file.type.startsWith('image/') && file.size > maxSizeInBytes) {
            const fileSizeMB = (file.size / (1024 * 1024)).toFixed(2);
            const errorMsg = `O ficheiro é demasiado grande (${fileSizeMB}MB). O tamanho máximo permitido é 16MB.`;
            setFileError(errorMsg);
            handleToast({
                type: 'error',
                message: 'Ficheiro demasiado grande',
                description: errorMsg,
            });
            return;
        }

        // Don't call setData during submission - it causes infinite loops
        // Instead, submit with the file directly from the input
        // Create a new form data object with the file
        const formData = new FormData();
        formData.append('file', file);
        formData.append('name', data.name || file.name);
        formData.append('is_public', data.is_public ? '1' : '0');

        if (data.assigned_role) {
            formData.append('assigned_role', data.assigned_role);
        }

        if (Array.isArray(data.assigned_user_ids) && data.assigned_user_ids.length > 0) {
            data.assigned_user_ids.forEach((id, index) => {
                formData.append(`assigned_user_ids[${index}]`, id);
            });
        }

        // Use Inertia's router to post with FormData
        router.post(route("documents.store"), formData, {
            forceFormData: true,
            onSuccess: () => {
                handleToast({
                    type: 'success',
                    message: 'Documento criado com sucesso!',
                    description: 'O documento foi guardado e está disponível.',
                });
                // Small delay to show toast before redirect
                setTimeout(() => {
                    router.visit(route("documents.manage"));
                }, 1500);
            },
            onError: (errors) => {
                console.error("Form errors:", errors);

                // Extract error message - handle both string and array formats
                let errorMessage = 'Ocorreu um erro ao carregar o ficheiro. Por favor, tente novamente.';
                if (errors.file) {
                    if (Array.isArray(errors.file)) {
                        errorMessage = errors.file[0];
                    } else if (typeof errors.file === 'string') {
                        errorMessage = errors.file;
                    }
                } else if (errors.message) {
                    errorMessage = errors.message;
                }

                setFileError(errorMessage);

                handleToast({
                    type: 'error',
                    message: 'Erro ao criar documento',
                    description: errorMessage,
                });
            },
        });
    };

    const handleFileChange = async (e) => {
        const file = e.target.files?.[0];
        setFileError(null); // Clear any previous errors

        if (file) {
            // Validate file size (16MB max) for non-image files only.
            // Images are compressed before upload so any size is acceptable here.
            const maxSizeInBytes = 16 * 1024 * 1024; // 16MB
            if (!file.type.startsWith('image/') && file.size > maxSizeInBytes) {
                const fileSizeMB = (file.size / (1024 * 1024)).toFixed(2);
                const errorMsg = `O ficheiro é demasiado grande (${fileSizeMB}MB). O tamanho máximo permitido é 16MB.`;
                setFileError(errorMsg);
                e.target.value = ''; // Reset input
                setData("file", null);
                setFilePreview(null);
                setIsPdf(false);
                handleToast({
                    type: 'error',
                    message: 'Ficheiro demasiado grande',
                    description: errorMsg,
                });
                return;
            }

            let compressed;
            try {
                compressed = await maybeCompressImage(file);
            } catch (err) {
                if (err?.imageTooLarge) {
                    handleToast({
                        type: 'error',
                        message: 'Imagem demasiado grande',
                        description: 'A imagem excede os limites de processamento do browser. Por favor, redimensione-a antes de carregar.',
                    });
                    e.target.value = '';
                    setData("file", null);
                    setFilePreview(null);
                    setIsPdf(false);
                }
                return;
            }

            setData("file", compressed);
            // Auto-fill name if empty (without extension)
            if (!data.name) {
                const fileNameWithoutExtension = file.name.replace(/\.[^/.]+$/, "");
                setData("name", fileNameWithoutExtension);
            }

            // Create preview for images
            if (compressed.type.startsWith('image/')) {
                setFilePreview(URL.createObjectURL(compressed));
                setIsPdf(false);
            } else if (compressed.type === 'application/pdf') {
                setFilePreview(null);
                setIsPdf(true);
            } else {
                setFilePreview(null);
                setIsPdf(false);
            }
        } else {
            // Clear file if removed
            setData("file", null);
            setFilePreview(null);
            setIsPdf(false);
        }
    };

    const userOptions = users.map((user) => ({
        id: user.id,
        name: user.name,
    }));

    return (
        <>
            <Head title="Criar Documento" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                        Criar Novo Documento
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
                                    className={`rounded-3xl mt-1 block w-full bg-primary-light text-black border-none focus:border-none focus:ring-0 ${(fileError || errors.file) ? 'border-red-500' : ''}`}
                                    required
                                />
                                <InputError
                                    message={fileError || (errors.file ? (Array.isArray(errors.file) ? errors.file[0] : errors.file) : null)}
                                    className="mt-2"
                                />
                                {!fileError && !errors.file && (
                                    <p className="text-xs text-gray-500 mt-1">
                                        Tamanho máximo: 16MB
                                    </p>
                                )}
                                {data.file && (
                                    <div className="mt-2">
                                        <p className="text-sm text-gray-600">
                                            Ficheiro selecionado: {data.file.name}
                                        </p>
                                        {/* File Preview */}
                                        {filePreview && (
                                            <img
                                                src={filePreview}
                                                alt="Preview"
                                                className="mt-2 max-w-xs h-32 object-contain rounded border border-gray-200"
                                            />
                                        )}
                                        {isPdf && (
                                            <div className="mt-2 w-32 h-32 flex items-center justify-center bg-gray-100 rounded border border-gray-200">
                                                <div className="text-center">
                                                    <svg className="mx-auto h-10 w-10 text-red-500" fill="currentColor" viewBox="0 0 24 24">
                                                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm-1 2l5 5h-5V4zm-1 7v6h-2v-6h2zm4 0v6h-2v-6h2z"/>
                                                    </svg>
                                                    <p className="text-xs text-gray-600 mt-1">PDF</p>
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                )}
                            </div>

                            <TextInput
                                title="Nome do Documento"
                                value={data.name}
                                onChange={(e) => setData("name", e.target.value)}
                                errorMessage={errors.name}
                                optional
                            />

                            <CheckboxInput
                                labelName="Documento público (visível para todos os utilizadores autenticados)"
                                checked={data.is_public}
                                onChange={(e) => setData("is_public", e.target.checked)}
                            />

                            {!data.is_public && (
                                <>
                                    <SelectInput
                                        title="Atribuir a função (opcional)"
                                        value={data.assigned_role}
                                        onChange={(e) => {
                                            setData("assigned_role", e.target.value);
                                        }}
                                        optional
                                    >
                                        <option value="">Sem função específica</option>
                                        {roles.map((role) => (
                                            <option key={role.id} value={role.name}>
                                                {role.display_name || role.name}
                                            </option>
                                        ))}
                                    </SelectInput>

                                    {!data.assigned_role && (
                                        <SearchableMultiSelect
                                            title="Atribuir a utilizadores (deixe vazio para documento privado sem atribuições)"
                                            options={userOptions}
                                            value={data.assigned_user_ids}
                                            onChange={(value) => {
                                                // Convert to integers
                                                const intValues = Array.isArray(value)
                                                    ? value.map(id => parseInt(id)).filter(id => !isNaN(id))
                                                    : [];
                                                setData("assigned_user_ids", intValues);
                                            }}
                                            errorMessage={errors.assigned_user_ids}
                                            optional
                                            placeholder="Pesquisar e selecionar utilizadores..."
                                        />
                                    )}
                                </>
                            )}

                            <div className="flex gap-4 justify-end">
                                <SecondaryButton
                                    type="button"
                                    onClick={() => router.visit(route("documents.manage"))}
                                >
                                    Cancelar
                                </SecondaryButton>
                                <PrimaryButton type="submit" disabled={processing}>
                                    {processing ? "A guardar..." : "Guardar Documento"}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}

