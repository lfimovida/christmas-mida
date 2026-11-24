import { Head, useForm, router } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import TextInput from "@/Components/TextInput";
import TextAreaInput from "@/Components/TextAreaInput";
import RichTextEditor from "@/Components/RichTextEditor";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import { handleToast } from "@/Components/toast";
import { maybeCompressImage } from "@/lib/compressImage";

export default function NewsCreate({ auth, categories }) {
    const { data, setData, post, processing, errors } = useForm({
        title: "",
        content: "",
        excerpt: "",
        category_id: "",
        image: null,
        published: false,
        is_public: false,
    });

    const submit = (e) => {
        e.preventDefault();
        // Only use FormData if there's an image file
        if (data.image) {
            post(route("news.store"), {
                forceFormData: true,
            });
        } else {
            post(route("news.store"));
        }
    };

    const handleImageChange = async (e) => {
        const file = e.target.files[0];
        if (file) {
            try {
                const compressed = await maybeCompressImage(file);
                setData("image", compressed);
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

    const categoryOptions = categories.map((cat) => ({
        id: cat.id,
        name: cat.name,
    }));

    return (
        <>
            <Head title="Criar Notícia" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
            >
                <div className="py-6 sm:py-12">
                    <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                        {/* LF-100843: the layout does not draw the `header` prop, so the title lives in the page; px-4 = phone gutter. */}
                        <h1 className="font-semibold text-2xl text-neutral-900 leading-tight mb-6">Criar Nova Notícia</h1>
                        <form onSubmit={submit} className="bg-white rounded-lg shadow-sm p-6 space-y-6">
                            <TextInput
                                title="Título"
                                value={data.title}
                                onChange={(e) => setData("title", e.target.value)}
                                errorMessage={errors.title}
                                isFocused
                            />

                            <TextAreaInput
                                title="Resumo (Excerpt)"
                                value={data.excerpt}
                                onChange={(e) => setData("excerpt", e.target.value)}
                                errorMessage={errors.excerpt}
                                optional
                                rows={3}
                            />

                            <RichTextEditor
                                title="Conteúdo"
                                value={data.content}
                                onChange={(value) => setData("content", value)}
                                errorMessage={errors.content}
                            />

                            <SingleSelectionInput
                                title="Categoria"
                                options={categoryOptions}
                                value={data.category_id}
                                onChange={(value) => setData("category_id", value)}
                                errorMessage={errors.category_id}
                                optional
                                eloquent
                            />

                            <div className="flex flex-col">
                                <label className="text-primary uppercase font-bold mb-2">
                                    Imagem de Destaque
                                </label>
                                <input
                                    type="file"
                                    accept="image/*"
                                    onChange={handleImageChange}
                                    className="rounded-full mt-1 block w-full bg-primary-light text-black border-none focus:border-none focus:ring-0"
                                />
                                {errors.image && (
                                    <span className="text-red-500 text-xs mt-1">{errors.image}</span>
                                )}
                                {data.image && (
                                    <div className="mt-2">
                                        <p className="text-sm text-neutral-700">
                                            Ficheiro selecionado: {data.image.name}
                                        </p>
                                    </div>
                                )}
                            </div>

                            <div className="flex gap-4 justify-end">
                                <SecondaryButton
                                    type="button"
                                    onClick={() => router.visit(route("news.index"))}
                                >
                                    Cancelar
                                </SecondaryButton>
                                <PrimaryButton type="submit" disabled={processing}>
                                    {processing ? "A guardar..." : "Guardar Notícia"}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}

