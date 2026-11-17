import { useState } from "react";
import { maybeCompressImage } from "@/lib/compressImage";
import { handleToast } from "@/Components/toast";
import { Head, useForm, router } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import TextInput from "@/Components/TextInput";
import CheckboxInput from "@/Components/CheckboxInput";
import SearchableMultiSelect from "@/Components/SearchableMultiSelect";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import InputError from "@/Components/InputError";
import SelectInput from "@/Components/SelectInput";
import Modal from "@/Components/Modal";

export default function DocumentsEdit({ auth, document, users, roles = [] }) {
    const [showPreview, setShowPreview] = useState(false);
    // LF-100575: an <img> cannot show the server's sentence for a missing or
    // unreadable file, so a failed image preview says it here instead.
    const [previewFailed, setPreviewFailed] = useState(false);

    const { data, setData, processing, errors } = useForm({
        name: document.name || "",
        is_public: document.is_public || false,
        assigned_role: document.assigned_role || "",
        assigned_user_ids: document.assigned_user_ids || [],
        file: null,
    });

    const isPreviewable = (doc) => {
        const ext = doc.path?.split('.').pop()?.toLowerCase() || '';
        return ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf'].includes(ext);
    };

    const isPdfFile = (doc) => {
        const ext = doc.path?.split('.').pop()?.toLowerCase() || '';
        return ext === 'pdf';
    };

    const submit = (e) => {
        e.preventDefault();

        // Create FormData manually to ensure boolean values are sent correctly
        const formData = new FormData();

        if (data.file) {
            formData.append('file', data.file);
        }

        formData.append('name', data.name || '');
        formData.append('is_public', data.is_public ? '1' : '0');

        if (data.assigned_role) {
            formData.append('assigned_role', data.assigned_role);
        }

        if (Array.isArray(data.assigned_user_ids) && data.assigned_user_ids.length > 0) {
            data.assigned_user_ids.forEach((id, index) => {
                formData.append(`assigned_user_ids[${index}]`, id);
            });
        }

        formData.append('_method', 'PATCH');

        // Use Inertia's router to post with FormData
        router.post(route("documents.update", document.id), formData, {
            forceFormData: true,
            onSuccess: () => {
                router.visit(route("documents.manage"));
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
                        type: 'error',
                        message: 'Imagem demasiado grande',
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
            <Head title="Editar Documento" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                        Editar Documento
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
                                {document.path && isPreviewable(document) && (
                                    <div className="mb-2">
                                        <button
                                            type="button"
                                            onClick={() => { setPreviewFailed(false); setShowPreview(true); }}
                                            className="bg-neutral-500 hover:bg-neutral-700 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                                        >
                                            Pré-visualizar ficheiro atual
                                        </button>
                                    </div>
                                )}
                                {document.path && !isPreviewable(document) && (
                                    <div className="mb-2">
                                        <a
                                            href={route('documents.download', document.id)}
                                            className="bg-green-500 hover:bg-green-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm inline-block"
                                        >
                                            Descarregar ficheiro atual
                                        </a>
                                    </div>
                                )}
                                <input
                                    type="file"
                                    onChange={handleFileChange}
                                    className={`rounded-full mt-1 block w-full bg-primary-light text-black border-none focus:border-none focus:ring-0 ${errors.file ? 'border-red-500' : ''}`}
                                />
                                <InputError
                                    message={errors.file ? (Array.isArray(errors.file) ? errors.file[0] : errors.file) : null}
                                    className="mt-2"
                                />
                                {data.file && (
                                    <div className="mt-2">
                                        <p className="text-sm text-neutral-700">
                                            Novo ficheiro selecionado: {data.file.name}
                                        </p>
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
                                    {processing ? "A guardar..." : "Atualizar Documento"}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>

                {/* Preview Modal */}
                <Modal show={showPreview} onClose={() => setShowPreview(false)} maxWidth="2xl">
                    <div className="p-6">
                        <div className="flex justify-between items-center mb-4">
                            <h3 className="text-lg font-semibold text-neutral-900">{document.name}</h3>
                            <button
                                onClick={() => setShowPreview(false)}
                                className="text-neutral-600 hover:text-neutral-700"
                            >
                                <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        </div>
                        <div className="flex justify-center">
                            {isPdfFile(document) ? (
                                <iframe
                                    src={route('documents.view', document.id)}
                                    className="w-full h-[70vh] border rounded-lg"
                                    title={document.name}
                                />
                            ) : previewFailed ? (
                                <p className="py-12 text-center text-sm text-neutral-600">
                                    Não foi possível mostrar este ficheiro. Contacte o suporte.
                                </p>
                            ) : (
                                <img
                                    src={route('documents.view', document.id)}
                                    alt={document.name}
                                    onError={() => setPreviewFailed(true)}
                                    className="max-w-full max-h-[70vh] object-contain rounded-lg"
                                />
                            )}
                        </div>
                        <div className="mt-4 flex justify-end gap-2">
                            <a
                                href={route('documents.download', document.id)}
                                className="bg-green-500 hover:bg-green-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                            >
                                Download
                            </a>
                            <button
                                onClick={() => setShowPreview(false)}
                                className="bg-neutral-500 hover:bg-neutral-700 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                            >
                                Fechar
                            </button>
                        </div>
                    </div>
                </Modal>
            </AuthenticatedLayout>
        </>
    );
}

