// LF-100369 D6 — guarda contra submissões repetidas.
//
// O `processing` do useForm só passa a true no render SEGUINTE ao primeiro
// clique: três cliques seguidos em «Entrar» mandavam 3 POST (medido). A guarda
// é síncrona — um objecto mutável, fora do ciclo de render — e só se liberta
// quando o pedido termina (onFinish), com sucesso ou erro.
export function createSubmitGuard() {
    let busy = false;

    return {
        /**
         * Corre `send(release)` se não houver um envio em curso. `send` recebe
         * a função que liberta a guarda; tem de a chamar quando o pedido
         * acabar. Devolve true se enviou, false se ignorou o clique.
         */
        run(send) {
            if (busy) return false;
            busy = true;
            send(() => {
                busy = false;
            });
            return true;
        },
        get busy() {
            return busy;
        },
    };
}
