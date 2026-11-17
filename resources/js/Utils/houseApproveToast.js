// LF-1590 — o servidor recusa aprovar uma casa sem Certificado Energético com
// um redirect + flash `error`; o Inertia trata-o como sucesso (onSuccess), por
// isso o toast tem de ler o flash em vez de dizer sempre «aprovada».
export function approveToast(flash) {
    if (flash?.error) {
        return { message: flash.error, type: 'error' };
    }

    return {
        message: 'Casa aprovada com sucesso!',
        type: 'success',
        description: 'A casa foi aprovada e está agora ativa.',
    };
}
