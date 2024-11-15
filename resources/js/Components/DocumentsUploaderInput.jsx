import { MdOutlineFileUpload } from "react-icons/md";

export default function DocumentsUploaderInput({
    title,
    description,
    onFilesUploaded,
    required = true,
}) {
    const handleFileChange = (e) => {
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

            // Validate file size (up to 2MB)
            const maxSizeInBytes = 2 * 1024 * 1024; // 2MB in bytes
            if (file.size > maxSizeInBytes) {
                alert("File size exceeds 2MB.");
                return;
            }

            validFiles.push(file);
        });

        onFilesUploaded(validFiles);

    };

    return (
        <div className="flex flex-col">
            {title && (
                <div className="inline-flex">
                    <span className="text-lf-blue uppercase font-bold">
                        {title}
                    </span>

                    {required && (
                        <span className="text-lf-orange uppercase font-bold">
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
                    className="cursor-pointer inline-flex items-center mt-1 bg-lf-light-gray focus:ring-0 rounded-3xl shadow-sm p-3 text-xs text-lf-blue uppercase"
                >
                    <MdOutlineFileUpload size={20} />
                </label>

                <span className="text-xs font-thin">{description}</span>
            </div>
        </div>
    );
}
