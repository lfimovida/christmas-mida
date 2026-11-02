import { Head, useForm, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import TextInput from "@/Components/TextInput";
import TextAreaInput from "@/Components/TextAreaInput";
import Modal from "@/Components/Modal";
import { handleToast } from "@/Components/toast";
import { useEffect, useState } from "react";
import { maybeCompressImage } from "@/lib/compressImage";

export default function HomepageContent({ auth, settings }) {
    const { flash } = usePage().props;

    const { data, setData, post, processing, errors } = useForm({
        // Welcome section
        homepage_welcome_tags: settings?.homepage_welcome_tags?.value ?? '',
        homepage_welcome_title: settings?.homepage_welcome_title?.value ?? '',
        homepage_welcome_description: settings?.homepage_welcome_description?.value ?? '',
        homepage_welcome_image: null,
        // News section
        homepage_news_tags: settings?.homepage_news_tags?.value ?? '',
        homepage_news_title: settings?.homepage_news_title?.value ?? '',
        homepage_news_description: settings?.homepage_news_description?.value ?? '',
        homepage_news_button_text: settings?.homepage_news_button_text?.value ?? '',
        homepage_news_button_pdf: null,
        homepage_news_image: null,
    });

    // Helper function to get image URL
    const getImageUrl = (imagePath) => {
        if (!imagePath) return null;
        // If it's already a full URL or absolute path, use as is
        if (imagePath.startsWith('http') || imagePath.startsWith('/')) {
            return imagePath;
        }
        // Otherwise, it's in storage
        return `/storage/${imagePath}`;
    };

    const [welcomeImagePreview, setWelcomeImagePreview] = useState(
        settings?.homepage_welcome_image?.value
            ? getImageUrl(settings.homepage_welcome_image.value)
            : null
    );

    const [newsImagePreview, setNewsImagePreview] = useState(
        settings?.homepage_news_image?.value
            ? getImageUrl(settings.homepage_news_image.value)
            : null
    );

    const [newsPdfPreview, setNewsPdfPreview] = useState(
        settings?.homepage_news_button_pdf?.value
            ? getImageUrl(settings.homepage_news_button_pdf.value)
            : null
    );

    const [showPdfPreview, setShowPdfPreview] = useState(false);
    const [pdfObjectUrl, setPdfObjectUrl] = useState(null);

    useEffect(() => {
        if (flash?.success) {
            handleToast({ message: flash.success, type: 'success' });
        }
        if (flash?.error) {
            handleToast({ message: flash.error, type: 'error' });
        }
    }, [flash]);

    const handleWelcomeImageChange = async (e) => {
        const file = e.target.files[0];
        if (file) {
            try {
                const compressed = await maybeCompressImage(file);
                setData("homepage_welcome_image", compressed);
                const reader = new FileReader();
                reader.onloadend = () => {
                    setWelcomeImagePreview(reader.result);
                };
                reader.readAsDataURL(compressed);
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

    const handleNewsImageChange = async (e) => {
        const file = e.target.files[0];
        if (file) {
            try {
                const compressed = await maybeCompressImage(file);
                setData("homepage_news_image", compressed);
                const reader = new FileReader();
                reader.onloadend = () => {
                    setNewsImagePreview(reader.result);
                };
                reader.readAsDataURL(compressed);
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

    const handleNewsPdfChange = (e) => {
        const file = e.target.files[0];
        if (file) {
            // Validate file size (16MB = 16 * 1024 * 1024 bytes)
            const maxSize = 16 * 1024 * 1024; // 16MB
            if (file.size > maxSize) {
                handleToast({ message: 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.', type: 'error' });
                e.target.value = ''; // Clear the input
                return;
            }
            setData("homepage_news_button_pdf", file);
            // Show filename in preview
            setNewsPdfPreview(file.name);
            // Create object URL for preview
            if (pdfObjectUrl) {
                URL.revokeObjectURL(pdfObjectUrl);
            }
            const objectUrl = URL.createObjectURL(file);
            setPdfObjectUrl(objectUrl);
        }
    };

    const getPdfUrl = () => {
        // If there's a new file uploaded (object URL), use it
        if (pdfObjectUrl) {
            return pdfObjectUrl;
        }
        // Otherwise, use the saved PDF from settings
        if (settings?.homepage_news_button_pdf?.value) {
            return getImageUrl(settings.homepage_news_button_pdf.value);
        }
        return null;
    };

    // Cleanup object URL on unmount
    useEffect(() => {
        return () => {
            if (pdfObjectUrl) {
                URL.revokeObjectURL(pdfObjectUrl);
            }
        };
    }, [pdfObjectUrl]);

    const submit = (e) => {
        e.preventDefault();

        // Check if there are any files to upload
        const hasFiles = data.homepage_welcome_image || data.homepage_news_image || data.homepage_news_button_pdf;

        if (hasFiles) {
            const formData = new FormData();
            // Append all text fields
            Object.keys(data).forEach(key => {
                if (key !== 'homepage_welcome_image' && key !== 'homepage_news_image' && key !== 'homepage_news_button_pdf') {
                    const value = data[key];
                    // Always append tags fields (even if empty) to allow clearing them
                    // For other fields, only append if not null/undefined/empty
                    if (key === 'homepage_welcome_tags' || key === 'homepage_news_tags') {
                        formData.append(key, value || '');
                    } else if (value !== null && value !== undefined && value !== '') {
                        formData.append(key, value);
                    }
                }
            });
            // Append files if they exist
            if (data.homepage_welcome_image) {
                formData.append('homepage_welcome_image', data.homepage_welcome_image);
            }
            if (data.homepage_news_image) {
                formData.append('homepage_news_image', data.homepage_news_image);
            }
            if (data.homepage_news_button_pdf) {
                formData.append('homepage_news_button_pdf', data.homepage_news_button_pdf);
            }
            formData.append('_method', 'PUT');

            post(route("admin.homepage-content.update"), {
                data: formData,
                forceFormData: true,
                preserveScroll: true,
                onSuccess: () => {
                    handleToast({ message: 'Conteúdo da página inicial atualizado com sucesso!', type: 'success' });
                    setData("homepage_welcome_image", null);
                    setData("homepage_news_image", null);
                    setData("homepage_news_button_pdf", null);
                    // Cleanup PDF object URL
                    if (pdfObjectUrl) {
                        URL.revokeObjectURL(pdfObjectUrl);
                        setPdfObjectUrl(null);
                    }
                    // Reset previews to current settings values
                    const welcomeImg = settings?.homepage_welcome_image?.value;
                    setWelcomeImagePreview(welcomeImg ? getImageUrl(welcomeImg) : null);
                    const newsImg = settings?.homepage_news_image?.value;
                    setNewsImagePreview(newsImg ? getImageUrl(newsImg) : null);
                    const newsPdf = settings?.homepage_news_button_pdf?.value;
                    setNewsPdfPreview(newsPdf ? 'PDF carregado' : null);
                },
                onError: () => {
                    handleToast({ message: 'Erro ao atualizar conteúdo. Verifique os campos com erro.', type: 'error' });
                }
            });
        } else {
            post(route("admin.homepage-content.update"), {
                data: {
                    ...data,
                    _method: 'PUT'
                },
                preserveScroll: true,
                onSuccess: () => {
                    handleToast({ message: 'Conteúdo da página inicial atualizado com sucesso!', type: 'success' });
                },
                onError: () => {
                    handleToast({ message: 'Erro ao atualizar conteúdo. Verifique os campos com erro.', type: 'error' });
                }
            });
        }
    };

    return (
        <>
            <Head title="Conteúdo da página inicial" />
            <AuthenticatedLayout
                user={auth.user}
                news={true}
            >
                <div className="py-6 sm:py-12">
                    <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                        <div className="bg-white rounded-lg shadow-sm p-6">
                            <h2 className="text-2xl font-bold text-primary mb-6">Conteúdo da página inicial</h2>

                            <form onSubmit={submit} className="space-y-6">
                                {/* Welcome Section */}
                                <div className="border-b border-neutral-100 pb-6">
                                    <h3 className="text-lg font-semibold text-primary mb-4">Secção de Boas-vindas</h3>

                                    <div className="flex flex-col space-y-4">
                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <TextInput
                                                    name="homepage_welcome_tags"
                                                    title="Tags"
                                                    value={data.homepage_welcome_tags}
                                                    onChange={(e) => setData("homepage_welcome_tags", e.target.value)}
                                                    className="bg-white text-primary p-4 border border-neutral-200 focus:border-primary"
                                                    noUppercase={true}
                                                    optional={true}
                                                />
                                                <p className="text-sm text-neutral-700 mt-1">
                                                    {settings?.homepage_welcome_tags?.description ||
                                                     'Tags exibidas na secção de boas-vindas (ex: #seguros #financiamentos #imobiliaria)'}
                                                </p>
                                            </div>
                                        </div>
                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <TextInput
                                                    name="homepage_welcome_title"
                                                    title="Título"
                                                    value={data.homepage_welcome_title}
                                                    onChange={(e) => setData("homepage_welcome_title", e.target.value)}
                                                    className="bg-white text-primary p-4 border border-neutral-200 focus:border-primary"
                                                    errorMessage={errors.homepage_welcome_title}
                                                />
                                                <p className="text-sm text-neutral-700 mt-1">
                                                    {settings?.homepage_welcome_title?.description ||
                                                     'Título da secção de boas-vindas'}
                                                </p>
                                            </div>
                                        </div>
                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <TextAreaInput
                                                    name="homepage_welcome_description"
                                                    title="Descrição"
                                                    value={data.homepage_welcome_description}
                                                    onChange={(e) => setData("homepage_welcome_description", e.target.value)}
                                                    className="bg-white text-primary p-4 border border-neutral-200 focus:border-primary"
                                                    rows={5}
                                                    errorMessage={errors.homepage_welcome_description}
                                                />
                                                <p className="text-sm text-neutral-700 mt-1">
                                                    {settings?.homepage_welcome_description?.description ||
                                                     'Texto descritivo da secção de boas-vindas'}
                                                </p>
                                            </div>
                                        </div>
                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <label className="block text-primary font-bold text-sm uppercase mb-2">
                                                    Imagem (Opcional)
                                                </label>
                                                {welcomeImagePreview && (
                                                    <div className="mb-4">
                                                        <img
                                                            src={welcomeImagePreview}
                                                            alt="Preview"
                                                            className="max-w-xs h-auto rounded-lg border border-neutral-200"
                                                            onError={(e) => {
                                                                e.target.style.display = 'none';
                                                            }}
                                                        />
                                                    </div>
                                                )}
                                                <input
                                                    type="file"
                                                    accept="image/jpeg,image/png,image/jpg,image/gif"
                                                    onChange={handleWelcomeImageChange}
                                                    className={`block w-full text-sm text-neutral-600 file:mr-4 file:py-2 file:px-4 file:rounded-full file:border-0 file:text-sm file:font-semibold file:bg-primary file:text-white hover:file:bg-primary/90 ${errors.homepage_welcome_image ? 'border border-red-500' : ''}`}
                                                />
                                                {errors.homepage_welcome_image && (
                                                    <p className="text-sm text-red-600 mt-1">{errors.homepage_welcome_image}</p>
                                                )}
                                                <p className="text-sm text-neutral-700 mt-1">
                                                    {settings?.homepage_welcome_image?.description ||
                                                     'Imagem para a secção de boas-vindas (JPG, PNG, GIF). A imagem será guardada em /storage/.'}
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                {/* Newsletter Section */}
                                <div className="border-b border-neutral-100 pb-6">
                                    <h3 className="text-lg font-semibold text-primary mb-4">Newsletter</h3>

                                    <div className="flex flex-col space-y-4">
                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <TextInput
                                                    name="homepage_news_tags"
                                                    title="Tags"
                                                    value={data.homepage_news_tags}
                                                    onChange={(e) => setData("homepage_news_tags", e.target.value)}
                                                    className="bg-white text-primary p-4 border border-neutral-200 focus:border-primary"
                                                    noUppercase={true}
                                                    optional={true}
                                                />
                                                <p className="text-sm text-neutral-700 mt-1">
                                                    {settings?.homepage_news_tags?.description ||
                                                     'Tags exibidas na secção de newsletter (ex: #jornal #noticias)'}
                                                </p>
                                            </div>
                                        </div>
                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <TextInput
                                                    name="homepage_news_title"
                                                    title="Título"
                                                    value={data.homepage_news_title}
                                                    onChange={(e) => setData("homepage_news_title", e.target.value)}
                                                    className="bg-white text-primary p-4 border border-neutral-200 focus:border-primary"
                                                    errorMessage={errors.homepage_news_title}
                                                />
                                                <p className="text-sm text-neutral-700 mt-1">
                                                    {settings?.homepage_news_title?.description ||
                                                     'Título da secção de newsletter'}
                                                </p>
                                            </div>
                                        </div>
                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <TextAreaInput
                                                    name="homepage_news_description"
                                                    title="Descrição"
                                                    value={data.homepage_news_description}
                                                    onChange={(e) => setData("homepage_news_description", e.target.value)}
                                                    className="bg-white text-primary p-4 border border-neutral-200 focus:border-primary"
                                                    rows={5}
                                                    errorMessage={errors.homepage_news_description}
                                                />
                                                <p className="text-sm text-neutral-700 mt-1">
                                                    {settings?.homepage_news_description?.description ||
                                                     'Texto descritivo da secção de newsletter'}
                                                </p>
                                            </div>
                                        </div>
                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <TextInput
                                                    name="homepage_news_button_text"
                                                    title="Texto do Botão"
                                                    value={data.homepage_news_button_text}
                                                    onChange={(e) => setData("homepage_news_button_text", e.target.value)}
                                                    className="bg-white text-primary p-4 border border-neutral-200 focus:border-primary"
                                                    optional={true}
                                                    errorMessage={errors.homepage_news_button_text}
                                                />
                                                <p className="text-sm text-neutral-700 mt-1">
                                                    {settings?.homepage_news_button_text?.description ||
                                                     'Texto exibido no botão'}
                                                </p>
                                            </div>
                                        </div>
                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <label className="block text-primary font-bold text-sm uppercase mb-2">
                                                    PDF do Botão {data.homepage_news_button_text ? '' : '(Opcional)'}
                                                </label>
                                                {newsPdfPreview && (
                                                    <div className="mb-4">
                                                        <div className="flex items-center justify-between p-3 bg-neutral-50 rounded-lg border border-neutral-200">
                                                            <div className="flex items-center gap-2">
                                                                <svg className="w-6 h-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z" />
                                                                </svg>
                                                                <span className="text-sm text-neutral-800 font-medium">
                                                                    {pdfObjectUrl || (settings?.homepage_news_button_pdf?.value)
                                                                        ? 'PDF carregado'
                                                                        : newsPdfPreview}
                                                                </span>
                                                            </div>
                                                            <button
                                                                type="button"
                                                                onClick={() => setShowPdfPreview(true)}
                                                                className="text-primary hover:text-primary/80 font-semibold text-sm"
                                                            >
                                                                Pré-visualizar
                                                            </button>
                                                        </div>
                                                    </div>
                                                )}
                                                <input
                                                    type="file"
                                                    accept="application/pdf"
                                                    onChange={handleNewsPdfChange}
                                                    className={`block w-full text-sm text-neutral-600 file:mr-4 file:py-2 file:px-4 file:rounded-full file:border-0 file:text-sm file:font-semibold file:bg-primary file:text-white hover:file:bg-primary/90 ${errors.homepage_news_button_pdf ? 'border border-red-500' : ''}`}
                                                />
                                                {errors.homepage_news_button_pdf && (
                                                    <p className="text-sm text-red-600 mt-1">{errors.homepage_news_button_pdf}</p>
                                                )}
                                                <p className="text-sm text-neutral-700 mt-1">
                                                    {settings?.homepage_news_button_pdf?.description ||
                                                     'PDF para download no botão' + (data.homepage_news_button_text ? ' (obrigatório quando o texto do botão é preenchido)' : '')}
                                                </p>
                                            </div>
                                        </div>
                                        <div className="flex items-start gap-4">
                                            <div className="flex-1">
                                                <label className="block text-primary font-bold text-sm uppercase mb-2">
                                                    Imagem (Opcional)
                                                </label>
                                                {newsImagePreview && (
                                                    <div className="mb-4">
                                                        <img
                                                            src={newsImagePreview}
                                                            alt="Preview"
                                                            className="max-w-xs h-auto rounded-lg border border-neutral-200"
                                                            onError={(e) => {
                                                                e.target.style.display = 'none';
                                                            }}
                                                        />
                                                    </div>
                                                )}
                                                <input
                                                    type="file"
                                                    accept="image/jpeg,image/png,image/jpg,image/gif"
                                                    onChange={handleNewsImageChange}
                                                    className={`block w-full text-sm text-neutral-600 file:mr-4 file:py-2 file:px-4 file:rounded-full file:border-0 file:text-sm file:font-semibold file:bg-primary file:text-white hover:file:bg-primary/90 ${errors.homepage_news_image ? 'border border-red-500' : ''}`}
                                                />
                                                {errors.homepage_news_image && (
                                                    <p className="text-sm text-red-600 mt-1">{errors.homepage_news_image}</p>
                                                )}
                                                <p className="text-sm text-neutral-700 mt-1">
                                                    {settings?.homepage_news_image?.description ||
                                                     'Imagem para a secção de newsletter (JPG, PNG, GIF)'}
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                {/* Submit Button */}
                                <div className="flex justify-end">
                                    <PrimaryButton disabled={processing}>
                                        {processing ? 'A guardar...' : 'Guardar Alterações'}
                                    </PrimaryButton>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

                {/* PDF Preview Modal */}
                <Modal show={showPdfPreview} onClose={() => setShowPdfPreview(false)} maxWidth="2xl">
                    <div className="p-6">
                        <div className="flex justify-between items-center mb-4">
                            <h3 className="text-lg font-semibold text-neutral-900">Pré-visualização do PDF</h3>
                            <button
                                onClick={() => setShowPdfPreview(false)}
                                className="text-neutral-600 hover:text-neutral-700"
                            >
                                <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        </div>
                        <div className="flex justify-center">
                            {getPdfUrl() && (
                                <iframe
                                    src={getPdfUrl()}
                                    className="w-full h-[70vh] border rounded-lg"
                                    title="PDF Preview"
                                />
                            )}
                        </div>
                        <div className="mt-4 flex justify-end gap-2">
                            <button
                                onClick={() => setShowPdfPreview(false)}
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

