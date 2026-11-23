import { useRef, useState } from "react";
import { router, useForm, usePage } from "@inertiajs/react";
import ReactMarkdown from "react-markdown";
import remarkGfm from "remark-gfm";
import { ImagePlus } from "lucide-react";
import { handleToast } from "@/Components/toast";
import TextInput from "@/Components/TextInput";
import TextAreaInput from "@/Components/TextAreaInput";
import SelectInput from "@/Components/SelectInput";
import NumberInput from "@/Components/NumberInput";
import CheckboxInput from "@/Components/CheckboxInput";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";

// Mirror of the markdown renderer used in the Mida chat bubble so the live
// preview matches how the article body will be rendered elsewhere.
const markdownComponents = {
    a: ({ node, ...props }) => (
        <a {...props} className="text-accent-ink underline underline-offset-2" />
    ),
    table: ({ node, ...props }) => (
        <div className="overflow-x-auto my-2">
            <table {...props} className="w-full text-xs border-collapse" />
        </div>
    ),
    th: ({ node, ...props }) => (
        <th {...props} className="border border-neutral-300 bg-neutral-100 px-2 py-1 text-left font-semibold" />
    ),
    td: ({ node, ...props }) => (
        <td {...props} className="border border-neutral-200 px-2 py-1 align-top" />
    ),
    ul: ({ node, ...props }) => <ul {...props} className="list-disc pl-4 space-y-0.5" />,
    ol: ({ node, ...props }) => <ol {...props} className="list-decimal pl-4 space-y-0.5" />,
    code: ({ node, ...props }) => (
        <code {...props} className="bg-neutral-100 rounded-lg px-1 py-0.5 text-[0.8em]" />
    ),
    img: ({ node, ...props }) => (
        <img {...props} className="max-w-full rounded-lg my-2" />
    ),
};

const statusOptions = [
    { id: "draft", name: "Rascunho" },
    { id: "published", name: "Publicado" },
];

export default function ManualForm({ article = null, categories = [], roles = [] }) {
    const isEdit = !!article;
    const { errors: pageErrors } = usePage().props;
    const bodyRef = useRef(null);
    const [uploadingImage, setUploadingImage] = useState(false);
    const [submitting, setSubmitting] = useState(false);

    const { data, setData, errors: formErrors } = useForm({
        title: article?.title || "",
        slug: article?.slug || "",
        category: article?.category || (categories[0] ?? ""),
        feature_key: article?.feature_key || "",
        summary: article?.summary || "",
        body: article?.body || "",
        is_general: article?.is_general ?? false,
        include_in_mida: article?.include_in_mida ?? true,
        status: article?.status || "draft",
        order: article?.order ?? 0,
        role_ids: article?.role_ids ? article.role_ids.map((id) => Number(id)) : [],
    });

    const errors = { ...formErrors, ...(pageErrors || {}) };

    const categoryOptions = categories.map((category) => ({ id: category, name: category }));

    const toggleRole = (roleId) => {
        const id = Number(roleId);
        const current = data.role_ids || [];
        if (current.includes(id)) {
            setData("role_ids", current.filter((r) => r !== id));
        } else {
            setData("role_ids", [...current, id]);
        }
    };

    const insertIntoBody = (snippet) => {
        const textarea = bodyRef.current;
        const value = data.body || "";
        if (!textarea || typeof textarea.selectionStart !== "number") {
            setData("body", value + (value && !value.endsWith("\n") ? "\n" : "") + snippet + "\n");
            return;
        }
        const start = textarea.selectionStart;
        const end = textarea.selectionEnd;
        const next = value.slice(0, start) + snippet + value.slice(end);
        setData("body", next);
        // Restore focus/caret after React updates the value.
        requestAnimationFrame(() => {
            textarea.focus();
            const caret = start + snippet.length;
            textarea.setSelectionRange(caret, caret);
        });
    };

    const handleImageUpload = async (e) => {
        const file = e.target.files?.[0];
        e.target.value = "";
        if (!file) return;

        setUploadingImage(true);
        try {
            const formData = new FormData();
            formData.append("image", file);
            if (isEdit) {
                formData.append("article_id", article.id);
            }

            const response = await window.axios.post(route("admin.manual.images.upload"), formData, {
                headers: { "Content-Type": "multipart/form-data" },
            });

            insertIntoBody(response.data.markdown);
            handleToast({
                message: "Imagem carregada",
                type: "success",
                description: "A imagem foi inserida no corpo do artigo.",
            });
        } catch (error) {
            const imageError = error.response?.data?.errors?.image?.[0];

            handleToast({
                message: "Erro ao carregar imagem",
                type: "error",
                description: imageError || "Não foi possível carregar a imagem. Tente novamente.",
            });
        } finally {
            setUploadingImage(false);
        }
    };

    const submit = (e) => {
        e.preventDefault();

        const formData = new FormData();
        formData.append("title", data.title || "");
        formData.append("slug", data.slug || "");
        formData.append("category", data.category || "");
        formData.append("feature_key", data.feature_key || "");
        formData.append("summary", data.summary || "");
        formData.append("body", data.body || "");
        formData.append("is_general", data.is_general ? "1" : "0");
        formData.append("include_in_mida", data.include_in_mida ? "1" : "0");
        formData.append("status", data.status || "draft");
        formData.append("order", data.order === "" || data.order === null ? "0" : String(data.order));

        if (!data.is_general && Array.isArray(data.role_ids)) {
            data.role_ids.forEach((roleId) => formData.append("role_ids[]", roleId));
        }

        const successMessage = isEdit ? "Artigo atualizado com sucesso!" : "Artigo criado com sucesso!";
        const errorMessage = isEdit ? "Erro ao atualizar artigo" : "Erro ao criar artigo";

        setSubmitting(true);
        const options = {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                handleToast({ message: successMessage, type: "success" });
            },
            onError: () => {
                handleToast({
                    message: errorMessage,
                    type: "error",
                    description: "Por favor, verifique os campos e tente novamente.",
                });
            },
            onFinish: () => setSubmitting(false),
        };

        if (isEdit) {
            formData.append("_method", "PUT");
            router.post(route("admin.manual.update", article.id), formData, options);
        } else {
            router.post(route("admin.manual.store"), formData, options);
        }
    };

    return (
        <form onSubmit={submit} className="bg-white rounded-lg shadow-sm p-6 space-y-6">
            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                <TextInput
                    title="Título"
                    value={data.title}
                    onChange={(e) => setData("title", e.target.value)}
                    errorMessage={errors.title}
                />
                <TextInput
                    title="Slug"
                    value={data.slug}
                    onChange={(e) => setData("slug", e.target.value)}
                    errorMessage={errors.slug}
                    placeholder="gerado automaticamente"
                    optional
                />
            </div>

            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                <SelectInput
                    title="Categoria"
                    options={categoryOptions}
                    value={data.category}
                    onChange={(e) => setData("category", e.target.value)}
                    errorMessage={errors.category}
                />
                <TextInput
                    title="Chave de funcionalidade (feature key)"
                    value={data.feature_key}
                    onChange={(e) => setData("feature_key", e.target.value)}
                    errorMessage={errors.feature_key}
                    placeholder="Ex: houses.index"
                    optional
                />
            </div>

            <TextAreaInput
                title="Resumo"
                value={data.summary}
                onChange={(e) => setData("summary", e.target.value)}
                errorMessage={errors.summary}
                optional
                rows={3}
            />

            {/* Body + live preview */}
            <div className="border-t pt-6">
                <div className="flex items-center justify-between mb-2">
                    <h3 className="text-lg font-bold text-primary">Conteúdo (Markdown)</h3>
                    <label
                        className={`inline-flex items-center gap-2 text-sm font-bold px-4 py-2 rounded-full cursor-pointer transition-colors ${
                            uploadingImage
                                ? "bg-neutral-200 text-neutral-700 cursor-not-allowed"
                                : "bg-accent hover:bg-accent-dark text-accent-foreground"
                        }`}
                    >
                        <ImagePlus className="w-4 h-4" />
                        {uploadingImage ? "A carregar..." : "Inserir imagem"}
                        <input
                            type="file"
                            accept="image/*"
                            className="hidden"
                            disabled={uploadingImage}
                            onChange={handleImageUpload}
                        />
                    </label>
                </div>
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    <div>
                        <TextAreaInput
                            title="Editor"
                            value={data.body}
                            onChange={(e) => setData("body", e.target.value)}
                            errorMessage={errors.body}
                            ref={bodyRef}
                            optional
                            rows={18}
                            className="font-mono text-sm"
                        />
                    </div>
                    <div className="flex flex-col">
                        <label className="text-primary uppercase font-bold mb-2 text-xs">
                            Pré-visualização
                        </label>
                        <div className="rounded-2xl bg-primary-light p-4 min-h-[6rem] overflow-x-auto prose prose-sm max-w-none text-black [&_p]:my-2 [&_h1]:text-xl [&_h1]:font-bold [&_h2]:text-lg [&_h2]:font-bold [&_h3]:font-bold">
                            {data.body ? (
                                <ReactMarkdown remarkPlugins={[remarkGfm]} components={markdownComponents}>
                                    {data.body}
                                </ReactMarkdown>
                            ) : (
                                <p className="text-neutral-600 text-sm">A pré-visualização aparece aqui.</p>
                            )}
                        </div>
                    </div>
                </div>
            </div>

            {/* Visibility / roles */}
            <div className="border-t pt-6">
                <h3 className="text-lg font-bold text-primary mb-4">Visibilidade</h3>
                <div className="space-y-3">
                    <CheckboxInput
                        name="Artigo geral (visível para todos)"
                        checked={data.is_general}
                        onChange={(e) => setData("is_general", e.target.checked)}
                    />
                    <p className="text-sm text-neutral-700">
                        Quando ativo, o artigo é visível para todos os utilizadores e a seleção de funções é ignorada.
                    </p>

                    <div className={`mt-4 ${data.is_general ? "opacity-50 pointer-events-none" : ""}`}>
                        <label className="text-primary uppercase font-bold mb-2 text-xs block">
                            Funções com acesso
                        </label>
                        <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-2">
                            {roles.map((role) => (
                                <label
                                    key={role.id}
                                    className="inline-flex min-h-11 sm:min-h-0 items-center gap-2 bg-neutral-50 border border-neutral-100 rounded-lg px-3 py-2 cursor-pointer"
                                >
                                    <input
                                        type="checkbox"
                                        className="rounded-none border-neutral-200 text-primary focus:ring-primary checked:bg-primary"
                                        checked={(data.role_ids || []).includes(Number(role.id))}
                                        disabled={data.is_general}
                                        onChange={() => toggleRole(role.id)}
                                    />
                                    <span className="text-sm text-black">{role.display_name}</span>
                                </label>
                            ))}
                        </div>
                        {errors.role_ids && (
                            <span className="text-red-500 text-xs mt-1 block">{errors.role_ids}</span>
                        )}
                    </div>
                </div>
            </div>

            {/* Settings */}
            <div className="border-t pt-6">
                <h3 className="text-lg font-bold text-primary mb-4">Definições</h3>
                <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <SelectInput
                        title="Estado"
                        options={statusOptions}
                        value={data.status}
                        onChange={(e) => setData("status", e.target.value)}
                        errorMessage={errors.status}
                    />
                    <NumberInput
                        title="Ordem"
                        value={data.order === null || data.order === undefined ? "" : String(data.order)}
                        onChange={(e) => setData("order", e.target.value)}
                        errorMessage={errors.order}
                    />
                </div>
                <div className="mt-4">
                    <CheckboxInput
                        name="Incluir na base de conhecimento da Mida"
                        checked={data.include_in_mida}
                        onChange={(e) => setData("include_in_mida", e.target.checked)}
                    />
                </div>
            </div>

            {/* Existing images (edit only) */}
            {isEdit && article.images && article.images.length > 0 && (
                <div className="border-t pt-6">
                    <h3 className="text-lg font-bold text-primary mb-4">Imagens do artigo</h3>
                    <p className="text-sm text-neutral-700 mb-4">
                        Imagens carregadas para este artigo. Utilize o botão "Inserir imagem" para as adicionar ao conteúdo.
                    </p>
                    <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
                        {article.images.map((image) => (
                            <div key={image.id} className="relative">
                                <img
                                    src={image.image_path}
                                    alt={image.alt || "Imagem do artigo"}
                                    className="w-full h-32 object-cover rounded-lg"
                                />
                                <button
                                    type="button"
                                    onClick={() => insertIntoBody(`![${image.alt || "imagem"}](${image.image_path})`)}
                                    className="mt-1 w-full text-xs text-primary hover:text-accent-ink"
                                >
                                    Inserir no conteúdo
                                </button>
                            </div>
                        ))}
                    </div>
                </div>
            )}

            <div className="flex gap-4 justify-end pt-6 border-t">
                <SecondaryButton
                    type="button"
                    onClick={() => router.visit(route("admin.manual.index"))}
                >
                    Cancelar
                </SecondaryButton>
                <PrimaryButton type="submit" disabled={submitting}>
                    {submitting ? "A guardar..." : isEdit ? "Guardar Artigo" : "Criar Artigo"}
                </PrimaryButton>
            </div>
        </form>
    );
}
