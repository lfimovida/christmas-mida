import { useCallback, useState } from 'react';
import { useDropzone } from 'react-dropzone';
import { FaCamera, FaTimes } from 'react-icons/fa';
import { handleToast } from '@/Components/toast';
import { maybeCompressImage } from '@/lib/compressImage';

export default function PhotoUpload({ 
    onPhotoChange, 
    currentPhoto = null, 
    title = "Foto do Utilizador",
    className = ""
}) {
    const [preview, setPreview] = useState(currentPhoto);
    const [isUploading, setIsUploading] = useState(false);

    const onDrop = useCallback(async (acceptedFiles) => {
        const file = acceptedFiles[0];
        if (file) {
            setIsUploading(true);

            let compressed;
            try {
                compressed = await maybeCompressImage(file);
            } catch (err) {
                setIsUploading(false);
                if (err?.imageTooLarge) {
                    handleToast({
                        message: 'Imagem demasiado grande',
                        type: 'error',
                        description: 'A imagem excede os limites de processamento do browser. Por favor, redimensione-a para menos de 25 megapixéis antes de carregar.',
                    });
                }
                return;
            }

            // Create preview URL from compressed file
            const previewUrl = URL.createObjectURL(compressed);
            setPreview(previewUrl);

            // Call parent callback with compressed file
            onPhotoChange(compressed);

            setIsUploading(false);

            handleToast({
                message: 'Foto carregada com sucesso!',
                type: 'success',
                description: 'A foto foi selecionada e está pronta para ser guardada.'
            });
        }
    }, [onPhotoChange]);

    const { getRootProps, getInputProps, isDragActive } = useDropzone({
        onDrop,
        accept: {
            'image/jpeg': ['.jpg', '.jpeg'],
            'image/png': ['.png'],
            'image/gif': ['.gif']
        },
        multiple: false,
        onDropRejected: (fileRejections) => {
            const { errors } = fileRejections[0];
            if (errors[0]?.code === 'file-invalid-type') {
                handleToast({
                    message: 'Tipo de ficheiro inválido',
                    type: 'error',
                    description: 'Os formatos permitidos são JPG, PNG e GIF.'
                });
            }
        }
    });

    const removePhoto = () => {
        setPreview(null);
        onPhotoChange(null);
        
        handleToast({
            message: 'Foto removida',
            type: 'info',
            description: 'A foto foi removida com sucesso.'
        });
    };

    return (
        <div className={`flex flex-col ${className}`}>
            <div className="inline-flex">
                <span className="text-primary uppercase font-bold">
                    {title}
                </span>
                <span className="text-accent-ink uppercase font-bold ml-1">
                    *
                </span>
            </div>

            <div className="mt-2 flex flex-col items-center">
                {/* Photo Preview */}
                {preview && (
                    <div className="relative mb-4">
                        <img
                            src={preview}
                            alt="Preview"
                            className="w-32 h-32 rounded-full object-cover border-4 border-primary"
                        />
                        <button
                            type="button"
                            onClick={removePhoto}
                            className="absolute -top-2 -right-2 bg-red-500 text-white rounded-full p-1 hover:bg-red-600 transition-colors"
                        >
                            <FaTimes size={12} />
                        </button>
                    </div>
                )}

                {/* Upload Area */}
                <div
                    {...getRootProps()}
                    className={`
                        flex flex-col items-center justify-center rounded-full w-32 h-32 p-2 cursor-pointer transition-colors
                        ${isDragActive ? 'bg-accent' : 'bg-neutral-100 hover:bg-neutral-200'}
                        ${isUploading ? 'opacity-50' : ''}
                    `}
                >
                    <input {...getInputProps()} />
                    <FaCamera 
                        size={24} 
                        className={`text-white ${isUploading ? 'animate-pulse' : ''}`} 
                    />
                    <span className="text-center uppercase font-bold text-xs text-white mt-1">
                        {isUploading ? 'A carregar...' : 'Faz upload de uma foto'}
                    </span>
                </div>

                {/* Instructions */}
                <div className="mt-2 text-center text-xs text-neutral-700 max-w-xs">
                    <p>Arraste uma foto para aqui ou clique para selecionar</p>
                    <p className="mt-1">Formatos: JPG, PNG, GIF</p>
                </div>
            </div>
        </div>
    );
}
