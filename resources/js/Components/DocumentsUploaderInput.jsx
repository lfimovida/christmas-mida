import { MdOutlineFileUpload } from "react-icons/md";
import { handleToast } from '@/Components/toast';
import { maybeCompressImages } from '@/lib/compressImage';

export default function DocumentsUploaderInput({
    title,
    description,
    onFilesUploaded,
    required = true,
}) {
    const handleFileChange = async (e) => {
        const selectedFiles = Array.from(e.target.files); // Convert FileList to an array
        const validFiles = [];

        selectedFiles.forEach((file) => {
            // Validate file type
            const isGood = /\.(gif|jpg|png|jpeg)$/i.test(file.name);
            if (!isGood) {
                alert(
                    "Invalid file type. Only gif, jpg, png, or jpeg are allowed."
                );
                return;
            }

            validFiles.push(file);
        });

        try {
            const compressed = await maybeCompressImages(validFiles);
            onFilesUploaded(compressed);
        } catch (err) {
            if (err?.imageTooLarge) {
                handleToast({
                    message: 'Imagem demasiado grande',
                    type: 'error',
                    description: 'A imagem excede os limites de processamento do browser. Por favor, redimensione-a antes de carregar.',
                });
            }
        }
    };

    return (
        <div className="flex flex-col">
            {title && (
                <div className="inline-flex">
                    <span className="text-primary uppercase font-bold">
                        {title}
                    </span>

                    {required && (
                        <span className="text-accent-ink uppercase font-bold">
                            *
                        </span>
                    )}
                </div>
            )}
            <div className="flex items-center gap-x-2 w-full">
                <input
                    type="file"
                    id="file-upload"
                    onChange={handleFileChange}
                    className="hidden w-full"
                />

                <label
                    htmlFor="file-upload"
                    className="cursor-pointer inline-flex items-center mt-1 bg-primary-light focus:ring-0 rounded-2xl shadow-sm p-3 text-xs text-primary uppercase"
                >
                    <MdOutlineFileUpload size={20} />
                </label>

                <span className="text-xs font-thin">{description}</span>
            </div>
        </div>
    );
}
