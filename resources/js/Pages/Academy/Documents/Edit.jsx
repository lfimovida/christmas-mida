import React, { useState, useEffect } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm, router } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import InputError from '@/Components/InputError';
import { handleToast } from '@/Components/toast';
import { maybeCompressImage } from '@/lib/compressImage';
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

export default function Edit({ auth, document, categories, academyUsers, isTrainer = false }) {
    const isExternalLink = !document.path && document.url && (document.url.startsWith('http://') || document.url.startsWith('https://'));

    const academyUserIds = new Set(academyUsers?.map(u => u.id) || []);
    const [selectedUsers, setSelectedUsers] = useState(
        document.assigned_users
            ? document.assigned_users.map(u => u.id).filter(id => academyUserIds.has(id))
            : []
    );
    const [filePreview, setFilePreview] = useState(null);
    const [isPdf, setIsPdf] = useState(false);
    const [uploadFile, setUploadFile] = useState(!isExternalLink); // Checkbox state - true if has file, false if external link

    const { data, setData, put, processing, errors, progress } = useForm({
        file: null,
        url: document.url || '',
        name: document.name || '',
        category: document.category || '',
        assigned_role: document.assigned_role || '',
        assigned_user_ids: [],
        document_type: document.document_type || '',
    });

    useEffect(() => {
        // Set initial selected users, filtering out users no longer in the academy
        if (document.assigned_users) {
            setSelectedUsers(document.assigned_users.map(u => u.id).filter(id => academyUserIds.has(id)));
        }
    }, [document]);

    const handleSubmit = (e) => {
        e.preventDefault();

        // Validation: must have either URL or file
        if (!uploadFile && !data.url?.trim()) {
            setData('url', '');
            return; // Error will be shown by backend validation
        }
        if (uploadFile && !data.file && !document.path) {
            return; // Error will be shown by backend validation - only required if no existing file
        }

        // Build form data with current values including selectedUsers
        const formData = new FormData();
        if (uploadFile && data.file) {
            formData.append('file', data.file);
        }
        if (!uploadFile && data.url) {
            formData.append('url', data.url.trim());
        }
        formData.append('name', data.name || '');
        formData.append('category', data.category || '');
        formData.append('assigned_role', data.assigned_role || '');
        formData.append('document_type', data.document_type || '');
        formData.append('upload_file', uploadFile ? '1' : '0');
        formData.append('_method', 'PUT');
        selectedUsers.forEach(id => formData.append('assigned_user_ids[]', id));

        const route_name = isTrainer ? 'academy.trainer.documents.update' : 'academy.documents.update';
        router.post(route(route_name, document.id), formData, {
            forceFormData: true,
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
            let compressed;
            try {
                compressed = await maybeCompressImage(file);
            } catch (err) {
                if (err?.imageTooLarge) {
                    handleToast({
                        message: 'Imagem demasiado grande',
                        type: 'error',
                        description: 'A imagem excede os limites de processamento do browser. Por favor, redimensione-a antes de carregar.',
                    });
                    e.target.value = '';
                    setData('file', null);
                    setFilePreview(null);
                    setIsPdf(false);
                }
                return;
            }

            // Set both file and name together to avoid race condition
            const newName = !data.name ? file.name.replace(/\.[^/.]+$/, '') : data.name;
            setData(prevData => ({
                ...prevData,
                file: compressed,
                name: newName,
            }));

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
            setData('file', null);
            setFilePreview(null);
            setIsPdf(false);
        }
    };

    const handleUserSelect = (userId) => {
        if (selectedUsers.includes(userId)) {
            setSelectedUsers(selectedUsers.filter(id => id !== userId));
        } else {
            setSelectedUsers([...selectedUsers, userId]);
            setData('assigned_role', ''); // Specific users take precedence; "Visível para" no longer applies
        }
    };

    const hasSpecificUsers = selectedUsers.length > 0;

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Editar Documento" />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <h2 className="font-semibold text-2xl text-neutral-900 leading-tight">Editar Documento</h2>
                        <SecondaryButton href={isTrainer ? route('academy.trainer.documents.index') : route('academy.documents.index')}>Voltar</SecondaryButton>
                    </div>

                    {/* Form */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        <form onSubmit={handleSubmit} className="space-y-6">
                            {/* Upload File Checkbox */}
                            <div className="flex items-center gap-2">
                                <input
                                    type="checkbox"
                                    id="upload_file"
                                    checked={uploadFile}
                                    onChange={(e) => {
                                        setUploadFile(e.target.checked);
                                        if (e.target.checked) {
                                            // Clear URL when enabling upload
                                            setData('url', '');
                                        } else {
                                            // Clear file when disabling upload
                                            setData('file', null);
                                            setFilePreview(null);
                                            setIsPdf(false);
                                        }
                                    }}
                                    className="rounded-none border-neutral-200 text-blue-600 focus:ring-blue-500"
                                />
                                <label htmlFor="upload_file" className="text-sm font-medium text-neutral-800 cursor-pointer">
                                    Fazer upload de ficheiro
                                </label>
                            </div>

                            {/* URL Input (shown by default or if external link) */}
                            {!uploadFile && (
                                <div>
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">
                                        Link do Documento *
                                    </label>
                                    <TextInput
                                        type="url"
                                        value={data.url}
                                        onChange={(e) => setData('url', e.target.value)}
                                        className="w-full"
                                        placeholder="https://drive.google.com/... ou https://sharepoint.com/..."
                                        required={!uploadFile}
                                    />
                                    <p className="mt-1 text-xs text-neutral-600">
                                        Cole o link externo do documento (Google Drive, SharePoint, Dropbox, etc.)
                                    </p>
                                    <InputError message={errors.url} />
                                </div>
                            )}

                            {/* File Upload (shown when checkbox is checked) */}
                            {uploadFile && (
                                <div>
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">
                                        Ficheiro {document.path ? '(opcional - deixe vazio para manter o ficheiro atual)' : '*'}
                                    </label>
                                    {document.path && !data.file && (
                                        <div className="mb-2 p-3 bg-neutral-50 rounded-lg border border-neutral-100">
                                            <p className="text-sm text-neutral-700">
                                                <strong>Ficheiro atual:</strong> {document.name}
                                            </p>
                                            <p className="text-xs text-neutral-600 mt-1">
                                                Selecione um novo ficheiro para substituir ou deixe vazio para manter o atual.
                                            </p>
                                        </div>
                                    )}
                                    <div className="mt-1 flex justify-center px-6 pt-5 pb-6 border-2 border-neutral-200 border-dashed rounded-lg hover:border-blue-500 transition-colors relative">
                                        <div className="space-y-1 text-center">
                                            {data.file ? (
                                                <div className="text-sm text-neutral-700">
                                                    <p className="font-medium">{data.file.name}</p>
                                                    <p className="text-xs text-neutral-600">
                                                        {(data.file.size / 1024 / 1024).toFixed(2)} MB
                                                    </p>
                                                    {/* File Preview */}
                                                    {filePreview && (
                                                        <img
                                                            src={filePreview}
                                                            alt="Preview"
                                                            className="mt-2 mx-auto max-w-xs h-32 object-contain rounded-lg border border-neutral-100"
                                                        />
                                                    )}
                                                    {isPdf && (
                                                        <div className="mt-2 mx-auto w-32 h-32 flex items-center justify-center bg-neutral-50 rounded-lg border border-neutral-100">
                                                            <div className="text-center">
                                                                <svg className="mx-auto h-10 w-10 text-red-500" fill="currentColor" viewBox="0 0 24 24">
                                                                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm-1 2l5 5h-5V4zm-1 7v6h-2v-6h2zm4 0v6h-2v-6h2z"/>
                                                                </svg>
                                                                <p className="text-xs text-neutral-700 mt-1">PDF</p>
                                                            </div>
                                                        </div>
                                                    )}
                                                </div>
                                            ) : (
                                                <>
                                                    <svg className="mx-auto h-12 w-12 text-neutral-600" stroke="currentColor" fill="none" viewBox="0 0 48 48">
                                                        <path d="M28 8H12a4 4 0 00-4 4v20m32-12v8m0 0v8a4 4 0 01-4 4H12a4 4 0 01-4-4v-4m32-4l-3.172-3.172a4 4 0 00-5.656 0L28 28M8 32l9.172-9.172a4 4 0 015.656 0L28 28m0 0l4 4m4-24h8m-4-4v8m-12 4h.02" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" />
                                                    </svg>
                                                    <p className="text-sm text-neutral-700">
                                                        Arraste e solte ou <span className="text-blue-600">selecione um ficheiro</span>
                                                    </p>
                                                    <p className="text-xs text-neutral-600">PDF, DOC, XLS, PNG, JPG</p>
                                                </>
                                            )}
                                            <input
                                                type="file"
                                                className="absolute inset-0 w-full h-full opacity-0 cursor-pointer"
                                                onChange={handleFileChange}
                                                required={!document.path}
                                            />
                                        </div>
                                    </div>
                                    {progress && (
                                        <div className="mt-2 bg-neutral-100 rounded-full h-2">
                                            <div
                                                className="bg-blue-600 h-2 rounded-full transition-all"
                                                style={{ width: `${progress.percentage}%` }}
                                            />
                                        </div>
                                    )}
                                    <InputError message={errors.file} />
                                </div>
                            )}

                            {/* Name */}
                            <div>
                                <label className="block text-sm font-medium text-neutral-800 mb-2">
                                    Nome do Documento *
                                </label>
                                <TextInput
                                    value={data.name}
                                    onChange={(e) => setData('name', e.target.value)}
                                    className="w-full"
                                    placeholder="Nome do documento"
                                    required
                                />
                                <InputError message={errors.name} />
                            </div>

                            {/* Category */}
                            <div>
                                <label className="block text-sm font-medium text-neutral-800 mb-2">
                                    Categoria *
                                </label>
                                <select
                                    value={data.category}
                                    onChange={(e) => setData('category', e.target.value)}
                                    required
                                    className={cn(fieldClass(), "pr-10 w-full")}
                                >
                                    <option value="">Selecionar categoria</option>
                                    {categories?.map((cat) => (
                                        <option key={cat} value={cat}>{cat}</option>
                                    ))}
                                </select>
                                <InputError message={errors.category} />
                            </div>

                            {/* Assigned Role - disabled when specific users are selected */}
                            <div>
                                <label className="block text-sm font-medium text-neutral-800 mb-2">
                                    Visível para
                                </label>
                                <select
                                    value={hasSpecificUsers ? '' : data.assigned_role}
                                    onChange={(e) => setData('assigned_role', e.target.value)}
                                    disabled={hasSpecificUsers}
                                    className={`w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500 ${hasSpecificUsers ? 'bg-neutral-50 cursor-not-allowed opacity-75' : ''}`}
                                >
                                    <option value="">Todos da Academia</option>
                                    <option value="AcademyDirector">Diretores da academia</option>
                                    <option value="Trainee">Apenas Formandos</option>
                                    <option value="Trainer">Apenas Formadores</option>
                                </select>
                                {hasSpecificUsers && (
                                    <p className="text-xs text-amber-600 mt-1 font-medium">
                                        O documento ficará visível apenas para os utilizadores selecionados abaixo. Desmarque todos para voltar a usar &quot;Visível para&quot;.
                                    </p>
                                )}
                                <InputError message={errors.assigned_role} />
                            </div>

                            {/* Assign to specific users */}
                            <div>
                                <label className="block text-sm font-medium text-neutral-800 mb-2">
                                    Atribuir a utilizadores específicos (opcional)
                                </label>
                                <div className="border rounded-lg p-4 max-h-48 overflow-y-auto">
                                    {academyUsers && academyUsers.length > 0 ? (
                                        <div className="space-y-2">
                                            {academyUsers.map((user) => (
                                                <label key={user.id} className="flex items-center gap-2 cursor-pointer hover:bg-neutral-50 p-1 rounded-lg">
                                                    <input
                                                        type="checkbox"
                                                        checked={selectedUsers.includes(user.id)}
                                                        onChange={() => handleUserSelect(user.id)}
                                                        className="rounded-none border-neutral-200 text-blue-600 focus:ring-blue-500"
                                                    />
                                                    <span className="text-sm">{user.name}</span>
                                                    <span className={`text-xs px-2 py-0.5 rounded-lg ${
                                                        user.type === 'trainee' ? 'bg-blue-100 text-blue-800' : 'bg-green-100 text-green-800'
                                                    }`}>
                                                        {user.type === 'trainee' ? 'Formando' : 'Formador'}
                                                    </span>
                                                </label>
                                            ))}
                                        </div>
                                    ) : (
                                        <p className="text-neutral-600 text-sm">Nenhum utilizador disponível</p>
                                    )}
                                </div>
                                <p className="text-xs text-neutral-600 mt-1">
                                    Se selecionar utilizadores específicos, apenas eles terão acesso ao documento. O campo &quot;Visível para&quot; deixa de ser aplicado.
                                </p>
                            </div>

                            {/* Submit */}
                            <div className="flex justify-end gap-4">
                                <Link href={isTrainer ? route('academy.trainer.documents.index') : route('academy.documents.index')}>
                                    <SecondaryButton type="button">Cancelar</SecondaryButton>
                                </Link>
                                <PrimaryButton type="submit" disabled={processing || (uploadFile && !data.file && !document.path) || (!uploadFile && !data.url?.trim())}>
                                    {processing ? 'A guardar...' : 'Guardar Alterações'}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

