/**
 * LF-1661 fatia B — as mesmas regras do servidor (MidaUploadLimit e
 * MidaAttachmentStore), verificadas no browser antes de gastar um pedido. O
 * servidor continua a ser a autoridade: o tipo real (finfo), o limite diário e
 * as imagens que não abrem só ele os sabe, e a mensagem dele é mostrada tal e
 * qual. As frases são as do servidor, para a pessoa ler a mesma coisa nos dois
 * caminhos.
 */
export const MAX_FILE_BYTES = 15 * 1024 * 1024;
export const PER_MESSAGE = 5;

export const ALLOWED_MIME = ["application/pdf", "image/jpeg", "image/png"];
const ALLOWED_EXTENSIONS = ["pdf", "jpg", "jpeg", "png"];
/** O `accept` do clipe: só o que o servidor aceita (sem HEIC: o servidor recusa-o). */
export const ACCEPT = ".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png";

export const REFUSED_TYPE = "Só aceito PDF, JPG ou PNG.";
export const REFUSED_SIZE = "Cada ficheiro pode ter até 15 MB.";
export const REFUSED_COUNT = `Pode enviar até ${PER_MESSAGE} ficheiros de cada vez.`;

function allowedType(file) {
    const mime = String(file?.type ?? "").toLowerCase();
    if (mime !== "") return ALLOWED_MIME.includes(mime);
    // Alguns browsers não dão o tipo: fica a extensão (o servidor confirma o real).
    const ext = String(file?.name ?? "").toLowerCase().split(".").pop();
    return ALLOWED_EXTENSIONS.includes(ext);
}

/**
 * null = pode seguir; senão a razão (pt-PT). `alreadyPending` = os ficheiros
 * que já estão à espera desta mensagem.
 */
export function precheck(files, alreadyPending = 0) {
    const list = Array.from(files ?? []);
    if (list.length === 0) return null;
    if (alreadyPending + list.length > PER_MESSAGE) return REFUSED_COUNT;
    if (list.some((file) => !allowedType(file))) return REFUSED_TYPE;
    if (list.some((file) => !(file.size > 0) || file.size > MAX_FILE_BYTES)) return REFUSED_SIZE;
    return null;
}

/** «820 KB», «2,4 MB» (pt-PT). */
export function formatSize(bytes) {
    const n = Number(bytes) || 0;
    if (n < 1024 * 1024) return `${Math.max(1, Math.round(n / 1024))} KB`;
    return `${(n / (1024 * 1024)).toFixed(1).replace(".", ",")} MB`;
}
