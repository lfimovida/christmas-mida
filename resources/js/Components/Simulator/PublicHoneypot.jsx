// LF-100805 — campo-armadilha dos simuladores públicos de seguros, igual ao do
// simulador de crédito (M-7): fora do fluxo visual e do tab order, escondido
// dos leitores de ecrã. Só um robô que preenche tudo lhe toca; o servidor
// recusa esse pedido sem chamar a seguradora. O valor sai com withHoneypot().
import { HONEYPOT_FIELD_ID } from "@/lib/publicHoneypot";

export default function PublicHoneypot() {
    return (
        <div aria-hidden="true" className="absolute w-px h-px -left-[9999px] overflow-hidden">
            <label htmlFor={HONEYPOT_FIELD_ID}>Não preencher</label>
            <input type="text" id={HONEYPOT_FIELD_ID} name="website" tabIndex={-1} autoComplete="off" defaultValue="" />
        </div>
    );
}
