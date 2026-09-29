import React from "react";

// A leitura parou (palavra-passe recusada ou ilegível depois de uma mudança
// da chave de cifra): tem de saltar à vista — nunca uma falha silenciosa.
export default function ReconnectBanner({ mailbox }) {
    if (!mailbox?.needs_reconnect) return null;
    return (
        <div role="alert" data-testid="reconnect-banner" className="mb-6 rounded-2xl border-2 border-red-300 bg-red-50 p-4 sm:p-5">
            <p className="text-base sm:text-lg font-extrabold text-red-800">Volta a ligar a tua caixa de email</p>
            {mailbox.reconnect_reason && <p className="mt-1 text-sm text-red-800">{mailbox.reconnect_reason}</p>}
            <p className="mt-1 text-sm text-red-800">
                Enquanto não o fizeres, os emails dos teus processos deixam de chegar à plataforma. Escreve a palavra-passe do email abaixo e carrega em «Guardar a palavra-passe nova».
            </p>
        </div>
    );
}
