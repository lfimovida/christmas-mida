import JSZip from 'jszip';
import { compressImage } from '@/lib/compressImage';

const IMAGE_EXTENSIONS = /\.(jpe?g|png|gif|bmp|webp|tiff?)$/i;
const PDF_EXTENSION = /\.pdf$/i;
const SKIP_PATTERN = /(^__MACOSX\/|\/\.|^\.|\.DS_Store$)/;
const MAX_ZIP_SIZE = 200 * 1024 * 1024; // 200MB — browser memory safety limit

/**
 * Process a ZIP file: extract → compress images → return individual blobs.
 * Unsupported files (.docx, .xlsx, etc.) are excluded since the backend
 * only accepts pdf/jpg/jpeg/png.
 *
 * @param {File} zipFile
 * @param {(state: object) => void} onProgress
 * @param {AbortSignal} [abortSignal]
 * @returns {Promise<{ processedFiles: Array<{path: string, blob: Blob, filename: string}>, files: object[], originalSize: number, hasImages: boolean, tooLarge: boolean }>}
 */
export async function processZipFile(zipFile, onProgress, abortSignal) {
    const originalSize = zipFile.size;
    const files = [];

    // Guard against very large ZIPs that could crash the browser tab
    if (originalSize > MAX_ZIP_SIZE) {
        const sizeMB = (originalSize / (1024 * 1024)).toFixed(0);
        const limitMB = (MAX_ZIP_SIZE / (1024 * 1024)).toFixed(0);
        onProgress({
            stage: 'too_large',
            files,
            overallProgress: 100,
            originalZipSize: originalSize,
            sizeMB,
            limitMB,
            reason: `O ZIP (${sizeMB} MB) é demasiado grande para ser processado pelo browser. O limite de processamento é ${limitMB} MB.`,
        });
        return { processedFiles: [], files, originalSize, hasImages: false, tooLarge: true };
    }

    // --- Stage 1: Extract ---
    onProgress({ stage: 'extracting', files, overallProgress: 5, originalZipSize: originalSize });

    let zip;
    try {
        zip = await JSZip.loadAsync(zipFile);
    } catch {
        onProgress({ stage: 'error', files, overallProgress: 0, originalZipSize: originalSize });
        throw new Error('ZIP inválido ou corrompido');
    }

    // Collect valid entries
    const entries = [];
    zip.forEach((relativePath, entry) => {
        if (entry.dir || SKIP_PATTERN.test(relativePath)) return;

        const type = IMAGE_EXTENSIONS.test(relativePath)
            ? 'image'
            : PDF_EXTENSION.test(relativePath)
              ? 'pdf'
              : 'unsupported';

        entries.push({ relativePath, entry, type });
        files.push({
            name: relativePath,
            originalSize: 0,
            compressedSize: 0,
            type,
            status: 'pending',
            error: null,
        });
    });

    // Content profile — used by modal to adapt messaging
    const imageCount = entries.filter(e => e.type === 'image').length;
    const hasImages = imageCount > 0;

    if (entries.length === 0) {
        onProgress({ stage: 'done', files, overallProgress: 100, originalZipSize: originalSize, hasImages });
        return { processedFiles: [], files, originalSize, hasImages, tooLarge: false };
    }

    // --- Stage 2: Compress images, collect blobs for individual upload ---
    const processedFiles = [];
    let imagesProcessed = 0;

    for (let i = 0; i < entries.length; i++) {
        if (abortSignal?.aborted) throw new DOMException('Aborted', 'AbortError');

        const { relativePath, entry, type } = entries[i];
        const fileInfo = files[i];

        const blob = await entry.async('blob');
        fileInfo.originalSize = blob.size;

        if (type === 'image') {
            fileInfo.status = 'compressing';
            onProgress({
                stage: 'compressing',
                files: [...files],
                overallProgress: 10 + Math.round((imagesProcessed / Math.max(imageCount, 1)) * 70),
                originalZipSize: originalSize,
                currentFile: imagesProcessed + 1,
                totalImages: imageCount,
                hasImages,
            });

            try {
                const imageFile = new File([blob], relativePath.split('/').pop(), { type: blob.type || 'image/jpeg' });
                const compressed = await compressImage(imageFile);
                processedFiles.push({ path: relativePath, blob: compressed, filename: relativePath.split('/').pop() });
                fileInfo.compressedSize = compressed.size;
                fileInfo.status = 'compressed';
            } catch (err) {
                // Fallback to original on compression error
                processedFiles.push({ path: relativePath, blob, filename: relativePath.split('/').pop() });
                fileInfo.compressedSize = blob.size;
                fileInfo.status = 'error';
                fileInfo.error = err?.imageTooLarge
                    ? 'Não processável pelo browser'
                    : 'Falha na compressão';
            }
            imagesProcessed++;
        } else if (type === 'pdf') {
            processedFiles.push({ path: relativePath, blob, filename: relativePath.split('/').pop() });
            fileInfo.compressedSize = blob.size;
            fileInfo.status = 'passthrough';
        } else {
            // Unsupported files — don't include (backend rejects them anyway)
            fileInfo.compressedSize = 0;
            fileInfo.status = 'excluded';
        }

        onProgress({
            stage: 'compressing',
            files: [...files],
            overallProgress: 10 + Math.round(((i + 1) / entries.length) * 70),
            originalZipSize: originalSize,
            hasImages,
        });
    }

    if (abortSignal?.aborted) throw new DOMException('Aborted', 'AbortError');

    onProgress({
        stage: 'processed',
        files: [...files],
        overallProgress: 80,
        originalZipSize: originalSize,
        hasImages,
    });

    return { processedFiles, files, originalSize, hasImages, tooLarge: false };
}
