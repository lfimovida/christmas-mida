// Fila de locuções da Mida.
//
// Uma resposta em streaming chega frase a frase, por isso as locuções TÊM de ficar
// em fila em vez de cada uma cancelar a anterior. O problema é o bloqueio: quem
// começa a falar marca "ocupado" e só quem termina o desmarca — e o caminho de
// síntese tem várias saídas (texto que fica vazio depois de limpar a markdown,
// geração obsoleta, erro do SDK, exceção) que não passam pelo fim do áudio.
// Bastava uma delas para o bloqueio ficar preso para sempre: tudo o que viesse a
// seguir era enfileirado e nunca tocado, e o `onIdle` (que reabre o micro no modo
// mãos livres) nunca mais disparava.
//
// Este módulo é puro de propósito — sem React, sem SDK — para que essas saídas
// possam ser testadas sem browser (tests/js/midaSpeechQueue.test.mjs).
//
// Contrato:
//   createSpeechQueue({ start, onIdle })
//     start(texto, id)  arranca UMA locução; quem a arranca tem de chamar
//                       release(id) em TODOS os caminhos de saída, sem exceção.
//     onIdle()          a fila esvaziou depois de ter falado algo (fim de resposta).
//   push(texto)  enfileira (e arranca, se nada estiver a tocar)
//   release(id)  liberta o bloqueio dessa locução e avança; idempotente
//   reset()      descarta tudo (cancelamento); NÃO dispara onIdle

// Uma resposta normal tem poucas dezenas de fragmentos. Acima disto alguma coisa
// correu mal (um modelo em ciclo, por exemplo) e não vale a pena guardar minutos
// de áudio por falar: recusamos em silêncio em vez de crescer sem limite.
export const DEFAULT_QUEUE_LIMIT = 64;

export function createSpeechQueue({ start, onIdle, limit = DEFAULT_QUEUE_LIMIT } = {}) {
    const pending = [];
    let playing = false;
    let currentId = 0;   // 0 = nada a tocar
    let nextId = 0;
    let pumping = false;

    // Avança a fila. Reentrante de propósito: `start` pode falhar de imediato e
    // chamar release() ainda dentro desta chamada — o ciclo de fora apanha-o em
    // vez de recorrer em profundidade pelo tamanho da fila.
    const pump = () => {
        if (pumping) return;
        pumping = true;
        try {
            while (!playing && pending.length > 0) {
                playing = true;
                currentId = nextId + 1;
                nextId = currentId;
                start?.(pending.shift(), currentId);
            }
        } finally {
            pumping = false;
        }
        if (!playing && pending.length === 0 && currentId !== 0) {
            currentId = 0;
            onIdle?.();
        }
    };

    return {
        /**
         * Enfileira um fragmento. Devolve false quando não há nada para falar
         * (texto vazio) ou quando a fila atingiu o limite.
         */
        push(text) {
            const clean = String(text ?? "");
            if (!clean.trim()) return false;
            if (pending.length >= limit) return false;
            pending.push(clean);
            pump();
            return true;
        },
        /**
         * Liberta o bloqueio da locução `id` e arranca a seguinte. Idempotente e
         * imune a chamadas atrasadas: um callback de uma locução já ultrapassada
         * traz um id diferente do atual e é ignorado.
         */
        release(id) {
            if (!playing || id !== currentId) return false;
            playing = false;
            pump();
            return true;
        },
        /** Cancelamento: esquece tudo. Não é um fim de resposta, logo sem onIdle. */
        reset() {
            pending.length = 0;
            playing = false;
            currentId = 0;
        },
        /** Estado, só para testes e diagnóstico. */
        get playing() {
            return playing;
        },
        get size() {
            return pending.length;
        },
        get currentId() {
            return currentId;
        },
    };
}

export default createSpeechQueue;
