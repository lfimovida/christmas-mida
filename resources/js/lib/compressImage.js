import imageCompression from 'browser-image-compression';

/**
 * Compress an image file before upload.
 * Only compresses image types; returns PDFs unchanged.
 *
 * Pipeline for large images (>5MB):
 *   1. createImageBitmap(file)          — async, off-thread decode, no UI freeze
 *   2. ctx.drawImage → canvas.toBlob    — GPU-accelerated resize, milliseconds
 *   3. imageCompression(blob, opts)     — runs in a web worker, no UI freeze
 *
 * JPEG is always used as the output format. PNG compression is lossless and
 * cannot be reduced via quality settings, so PNG inputs would exhaust
 * maxIteration and potentially exceed the server's 16MB upload limit on very
 * large source files. JPEG quality-based reduction reliably reaches the target.
 *
 * @param {File} file
 * @param {object} options - override defaults passed to imageCompression
 * @returns {Promise<File>}
 */
export async function compressImage(file, options = {}) {
    if (!file.type.startsWith('image/')) {
        return file; // PDFs and other non-image types pass through unchanged
    }

    const fileSizeMB = file.size / (1024 * 1024);

    const preScaled = fileSizeMB > 5
        ? await preScaleImage(file, 1920)
        : file;

    const defaultOptions = {
        maxSizeMB: 1,
        maxWidthOrHeight: 1920,
        useWebWorker: true,
        // Always target JPEG so quality-based compression can reach the 1MB target
        // regardless of source format or size.
        fileType: 'image/jpeg',
        initialQuality: 0.8,
        maxIteration: 10,
    };

    const compressed = await imageCompression(preScaled, { ...defaultOptions, ...options });

    // Restore original filename; update extension to .jpg when source was PNG
    // so the stored name matches the actual JPEG content.
    const outputName = file.name.replace(/\.png$/i, '.jpg');
    return new File([compressed], outputName, { type: 'image/jpeg' });
}

/**
 * Compress an image if it is an image type; otherwise return the file unchanged.
 * Re-throws imageTooLarge errors so callers can show appropriate UI.
 * All other compression errors fall back silently to the original file.
 *
 * @param {File} file
 * @returns {Promise<File>}
 */
export async function maybeCompressImage(file) {
    if (!file.type.startsWith('image/')) return file;
    try {
        const originalSizeMB = (file.size / (1024 * 1024)).toFixed(1);
        const compressed = await compressImage(file);
        const compressedSizeMB = (compressed.size / (1024 * 1024)).toFixed(1);
        if (parseFloat(originalSizeMB) > parseFloat(compressedSizeMB)) {
            console.info(`Compressed: ${originalSizeMB}MB → ${compressedSizeMB}MB`);
        }

        // Safety net: if the compressed image still exceeds 16MB (the server
        // upload limit), reject it so the caller can show an error.
        const maxUploadBytes = 16 * 1024 * 1024; // 16MB
        if (compressed.size > maxUploadBytes) {
            const err = new Error('Compressed image still exceeds 16MB');
            err.imageTooLarge = true;
            throw err;
        }

        return compressed;
    } catch (err) {
        if (err?.imageTooLarge) throw err; // caller shows error UI
        console.warn('Compression failed, using original', err);
        return file;
    }
}

/**
 * Compress an array of files, compressing each image and passing non-images through.
 *
 * @param {File[]} files
 * @returns {Promise<File[]>}
 */
export async function maybeCompressImages(files) {
    return Promise.all(files.map(f => maybeCompressImage(f)));
}

/**
 * Resize an image File to fit within maxDimension × maxDimension.
 * Outputs a JPEG Blob so the subsequent imageCompression step receives a small,
 * quality-reducible payload rather than a lossless (and potentially large) PNG.
 *
 * @param {File} file
 * @param {number} maxDimension
 * @returns {Promise<Blob>}
 */
async function preScaleImage(file, maxDimension) {
    let bitmap;
    try {
        bitmap = await createImageBitmap(file);
    } catch {
        // createImageBitmap fails when the decoded pixel data would exceed the
        // browser's memory limit (e.g. ultra-high-res panoramas or scans where
        // width × height × 4 bytes approaches several gigabytes). There is no
        // reliable way to resize such an image client-side.
        const err = new Error('IMAGE_TOO_LARGE_TO_PROCESS');
        err.imageTooLarge = true;
        throw err;
    }

    let { width, height } = bitmap;
    if (width > maxDimension || height > maxDimension) {
        const ratio = Math.min(maxDimension / width, maxDimension / height);
        width  = Math.round(width  * ratio);
        height = Math.round(height * ratio);
    }

    const canvas = document.createElement('canvas');
    canvas.width  = width;
    canvas.height = height;
    canvas.getContext('2d').drawImage(bitmap, 0, 0, width, height);
    bitmap.close(); // release GPU memory immediately

    // JPEG at 0.85 quality — the intermediate blob will be small (typically
    // <1MB for a 1920px image) so the worker compresses quickly and reliably.
    return new Promise((resolve) =>
        canvas.toBlob(resolve, 'image/jpeg', 0.85),
    );
}
