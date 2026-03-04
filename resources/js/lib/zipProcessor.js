import JSZip from 'jszip';
import { compressImage } from '@/lib/compressImage';

const IMAGE_EXTENSIONS = /\.(jpe?g|png|gif|bmp|webp|tiff?)$/i;
const PDF_EXTENSION = /\.pdf$/i;
const SKIP_PATTERN = /(^__MACOSX\/|\/\.|^\.|\.DS_Store$)/;
const SERVER_UPLOAD_LIMIT = 16 * 1024 * 1024; // 16MB — PHP upload_max_filesize on server
const MAX_ZIP_SIZE = 200 * 1024 * 1024; // 200MB — browser memory safety limit

/**
 * Process a ZIP file: extract → compress images → repack.
 * Unsupported files (.docx, .xlsx, etc.) are excluded from the repack
 * since the backend only accepts pdf/jpg/jpeg/png.
 *
 * @param {File} zipFile
 * @param {(state: object) => void} onProgress
 * @param {AbortSignal} [abortSignal]
 * @returns {Promise<{ optimizedFile: File, files: object[], originalSize: number, optimizedSize: number, tooLarge: boolean }>}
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
            optimizedZipSize: originalSize,
            sizeMB,
            limitMB: (SERVER_UPLOAD_LIMIT / (1024 * 1024)).toFixed(0),
            reason: `O ZIP (${sizeMB} MB) é demasiado grande para ser processado pelo browser. O limite de processamento é ${limitMB} MB.`,
        });
        return { optimizedFile: zipFile, files, originalSize, optimizedSize: originalSize, tooLarge: true };
    }

    // --- Stage 1: Extract ---
    onProgress({ stage: 'extracting', files, overallProgress: 5, originalZipSize: originalSize, optimizedZipSize: 0 });

    let zip;
    try {
        zip = await JSZip.loadAsync(zipFile);
    } catch {
        onProgress({ stage: 'error', files, overallProgress: 0, originalZipSize: originalSize, optimizedZipSize: 0 });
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
        onProgress({ stage: 'done', files, overallProgress: 100, originalZipSize: originalSize, optimizedZipSize: originalSize, hasImages });
        return { optimizedFile: zipFile, files, originalSize, optimizedSize: originalSize, tooLarge: false };
    }

    // --- Stage 2: Compress images, pass through PDFs, drop unsupported ---
    const processedBlobs = new Map();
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
                overallProgress: 10 + Math.round((imagesProcessed / Math.max(imageCount, 1)) * 60),
                originalZipSize: originalSize,
                optimizedZipSize: 0,
                currentFile: imagesProcessed + 1,
                totalImages: imageCount,
                hasImages,
            });

            try {
                const imageFile = new File([blob], relativePath.split('/').pop(), { type: blob.type || 'image/jpeg' });
                const compressed = await compressImage(imageFile);
                processedBlobs.set(relativePath, compressed);
                fileInfo.compressedSize = compressed.size;
                fileInfo.status = 'compressed';
            } catch (err) {
                // Fallback to original on compression error
                processedBlobs.set(relativePath, blob);
                fileInfo.compressedSize = blob.size;
                fileInfo.status = 'error';
                fileInfo.error = err?.imageTooLarge
                    ? 'Não processável pelo browser'
                    : 'Falha na compressão';
            }
            imagesProcessed++;
        } else if (type === 'pdf') {
            processedBlobs.set(relativePath, blob);
            fileInfo.compressedSize = blob.size;
            fileInfo.status = 'passthrough';
        } else {
            // Unsupported files — don't include in repack (backend rejects them anyway)
            fileInfo.compressedSize = 0;
            fileInfo.status = 'excluded';
        }

        onProgress({
            stage: 'compressing',
            files: [...files],
            overallProgress: 10 + Math.round(((i + 1) / entries.length) * 60),
            originalZipSize: originalSize,
            optimizedZipSize: 0,
            hasImages,
        });
    }

    if (abortSignal?.aborted) throw new DOMException('Aborted', 'AbortError');

    // --- Stage 3: Repack ---
    onProgress({ stage: 'repacking', files: [...files], overallProgress: 75, originalZipSize: originalSize, optimizedZipSize: 0, hasImages });

    const newZip = new JSZip();
    for (const [path, blob] of processedBlobs) {
        newZip.file(path, blob);
    }

    // Wrap generateAsync with abort support
    let optimizedBlob;
    try {
        optimizedBlob = await new Promise((resolve, reject) => {
            const onAbort = () => reject(new DOMException('Aborted', 'AbortError'));
            abortSignal?.addEventListener('abort', onAbort, { once: true });

            newZip.generateAsync(
                { type: 'blob', compression: 'DEFLATE', compressionOptions: { level: 6 } },
                (metadata) => {
                    onProgress({
                        stage: 'repacking',
                        files: [...files],
                        overallProgress: 75 + Math.round(metadata.percent * 0.2),
                        originalZipSize: originalSize,
                        optimizedZipSize: 0,
                        hasImages,
                    });
                },
            ).then(resolve, reject).finally(() => {
                abortSignal?.removeEventListener('abort', onAbort);
            });
        });
    } catch (err) {
        if (err.name === 'AbortError') throw err;
        throw new Error('Erro ao recriar o ZIP');
    }

    const optimizedSize = optimizedBlob.size;

    // If optimized ZIP is not smaller, use original
    const finalSize = optimizedSize < originalSize ? optimizedSize : originalSize;
    const finalFile = optimizedSize < originalSize
        ? new File([optimizedBlob], zipFile.name, { type: 'application/zip' })
        : zipFile;

    // Check against server upload limit
    if (finalSize > SERVER_UPLOAD_LIMIT) {
        // Mark non-image files and failed images as too_large
        files.forEach(f => {
            if (f.type !== 'image') f.status = 'too_large';
        });

        const formatMB = (bytes) => (bytes / (1024 * 1024)).toFixed(1);

        // Build a contextual reason based on what actually happened
        const hasPdfs = files.some(f => f.type === 'pdf');
        const hasFailedImages = files.some(f => f.type === 'image' && f.status === 'error');
        const hasCompressedImages = files.some(f => f.type === 'image' && f.status === 'compressed');

        let reason;
        if (hasFailedImages && hasPdfs) {
            reason = 'Os PDFs não podem ser comprimidos e algumas imagens excedem os limites de processamento do browser.';
        } else if (hasFailedImages && !hasCompressedImages) {
            reason = 'As imagens excedem os limites de processamento do browser e não puderam ser comprimidas.';
        } else if (hasFailedImages && hasCompressedImages) {
            reason = 'Algumas imagens foram otimizadas mas outras excedem os limites de processamento do browser.';
        } else if (hasPdfs && hasCompressedImages) {
            reason = 'As imagens foram otimizadas mas os PDFs mantêm o tamanho original.';
        } else if (hasPdfs) {
            reason = 'Os PDFs não podem ser comprimidos.';
        } else {
            reason = 'Não foi possível reduzir o tamanho do ZIP o suficiente.';
        }

        onProgress({
            stage: 'too_large',
            files: [...files],
            overallProgress: 100,
            originalZipSize: originalSize,
            optimizedZipSize: finalSize,
            sizeMB: formatMB(finalSize),
            limitMB: (SERVER_UPLOAD_LIMIT / (1024 * 1024)).toFixed(0),
            reason,
            hasImages,
        });
        return { optimizedFile: finalFile, files, originalSize, optimizedSize: finalSize, tooLarge: true };
    }

    onProgress({
        stage: 'done',
        files: [...files],
        overallProgress: 100,
        originalZipSize: originalSize,
        optimizedZipSize: finalSize,
        usedOriginal: optimizedSize >= originalSize,
        hasImages,
    });

    return { optimizedFile: finalFile, files, originalSize, optimizedSize: finalSize, tooLarge: false };
}
