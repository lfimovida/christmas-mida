import { Head, useForm, router } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import TextInput from "@/Components/TextInput";
import CheckboxInput from "@/Components/CheckboxInput";
import SearchableMultiSelect from "@/Components/SearchableMultiSelect";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";

export default function DocumentsEdit({ auth, document, users }) {
    const { data, setData, patch, processing, errors } = useForm({
        name: document.name || "",
        is_public: document.is_public || false,
        assigned_user_ids: document.assigned_user_ids || [],
        file: null,
    });

    const submit = (e) => {
        e.preventDefault();
        patch(route("documents.update", document.id), {
            forceFormData: true,
        });
    };

    const handleFileChange = (e) => {
        const file = e.target.files[0];
        if (file) {
            setData("file", file);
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
                    <h2 className="font-semibold text-xl text-gray-800 leading-tight">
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
                                {document.url && (
                                    <div className="mb-2">
                                        <a
                                            href={document.url}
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
                                    className="rounded-3xl mt-1 block w-full bg-primary-light text-black border-none focus:border-none focus:ring-0"
                                />
                                {errors.file && (
                                    <span className="text-red-500 text-xs mt-1">{errors.file}</span>
                                )}
                                {data.file && (
                                    <div className="mt-2">
                                        <p className="text-sm text-gray-600">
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
                                title="Documento público (visível para todos os utilizadores autenticados)"
                                checked={data.is_public}
                                onChange={(checked) => setData("is_public", checked)}
                            />

                            {!data.is_public && (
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
            </AuthenticatedLayout>
        </>
    );
}

