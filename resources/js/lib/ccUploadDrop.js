import { notifyUnfinishedUpload, uploadToastId } from './networkError.js';

// LF-100070 / revisão E1 — UM só caminho para as três zonas de upload do CC
// (frente, verso, documento único).
//
// Antes cada zona tinha a sua cópia do mesmo fluxo, e o aviso de falha ficou em
// duplicado numa delas e a faltar nas outras duas: um verso que falhava não
// dizia nada ao cliente. Com um fluxo partilhado, «uma das zonas esquecer-se de
// avisar» deixa de ser possível.

export const MAX_UPLOAD_BYTES = 16 * 1024 * 1024; // 16MB — igual ao max:16384 do servidor

export const SIZE_ERROR_MESSAGE =
    'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.';

/**
 * @returns {Promise<'skipped'|'too-large'|'compression-failed'|'uploaded'|'failed'>}
 */
export async function runUploadDrop(args) {
    const {
        acceptedFiles,
        side,
        compress,
        toast,
        dismiss,
        upload,
        setUploading,
        onUploaded,
        maxBytes = MAX_UPLOAD_BYTES,
    } = args;

    const file = acceptedFiles?.[0];
    if (!file) return 'skipped';

    // Um ficheiro novo nesta zona substitui o que falhou: o aviso anterior, com
    // o «Tentar novamente» preso ao ficheiro ANTIGO, fecha-se já — senão, depois
    // de um upload bom, o botão ainda reenviava o antigo por cima (revisão F1).
    if (dismiss) dismiss(uploadToastId(side));

    // Um PDF grande não passa pela compressão, por isso é aqui que se corta.
    if (!file.type.startsWith('image/') && file.size > maxBytes) {
        toast({ message: SIZE_ERROR_MESSAGE, type: 'error' });
        return 'too-large';
    }

    let compressed;
    try {
        compressed = await compress(file);
    } catch (err) {
        if (err?.imageTooLarge) {
            toast({
                message: 'Imagem demasiado grande',
                type: 'error',
                description: 'A imagem excede os limites de processamento do browser. Por favor, redimensione-a antes de carregar.',
            });
        }
        return 'compression-failed';
    }

    setUploading(true);
    try {
        await upload(compressed);
        if (onUploaded) onUploaded(compressed);
        return 'uploaded';
    } catch (error) {
        console.error('Upload error:', error?.message);
        // O retry repete ESTA zona, com os mesmos ficheiros.
        notifyUnfinishedUpload({ toast, side, error, retry: () => runUploadDrop(args) });
        return 'failed';
    } finally {
        setUploading(false);
    }
}
