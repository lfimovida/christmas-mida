import imageCompression from 'browser-image-compression';

/**
 * Compress an image file before upload.
 * Only compresses image types; returns PDFs unchanged.
 *
 * @param {File} file
 * @param {object} options - override defaults
 * @returns {Promise<File>}
 */
export async function compressImage(file, options = {}) {
    if (!file.type.startsWith('image/')) {
        return file; // PDFs and other non-image types pass through unchanged
    }

    const defaultOptions = {
        maxSizeMB: 1,           // max 1MB after compression
        maxWidthOrHeight: 1920, // max dimension
        useWebWorker: true,     // non-blocking
        fileType: file.type,    // preserve original type (jpeg/png)
    };

    return await imageCompression(file, { ...defaultOptions, ...options });
}
