// O que fazer quando uma locução da Mida falha — LF-100278.
//
// Porque é que isto é um módulo e não três `if` espalhados pelo `speakOne`:
// o gatilho desta falha é REMOTO (o Azure recusar um handshake com um 1006 que
// não traz razão nenhuma) e não se consegue provocar a partir de um teste. O que
// é nosso — e é isso que aqui se decide — é o COMPORTAMENTO perante a falha.
//
// E há aqui uma coisa a endireitar, porque a leitura óbvia da assinatura estava
// ao contrário. O `connectImpl` do SDK REJEITA quando o handshake falha, o
// `Speak()` apanha a rejeição e chama-nos de volta com `ResultReason.Canceled`:
// **o SDK sabe, e diz**. A captura mostra-o ao milissegundo — socket fechado com
// 1006 em `t=412302`, `pause() 0.00` em `t=412303`. Esse `pause()` solitário, a
// assinatura pela qual o bug foi apanhado, é o NOSSO `failed()` a correr, não o
// `cancelSpeech()` do turno seguinte (esse só viria 40 s depois). A fila era
// libertada e o leitor era largado; o turno a seguir começava limpo.
//
// Ou seja, o que faltava não era libertar nada: era **saber**. O erro ia parar a
// um `useState` que só aparece como uma linha de 11px dentro do cabeçalho da
// Sheet, some-se no turno seguinte (`setError(null)` no topo de cada locução) e
// nem sequer existe no ecrã inteiro. Nada na consola, nada no GlitchTip. Dois
// minutos de assistente muda e zero rasto — ficávamos a saber por um utilizador.
//
// Fica na mesma um caminho em que não chega callback NENHUM: o `receiveMessage`
// do SynthesisAdapterBase acaba literalmente num
// `catch (e) { // TODO: What goes here? }`. É para esse que existe o vigia do
// lado do hook, e é por isso que `release` continua a ser exigido aqui.
//
// As três exigências que esta política codifica:
//   1. VISIBILIDADE — uma falha que cala a Mida tem de chegar aos nossos registos
//      e ao utilizador. Sempre, seja qual for a causa. É a que faltava a sério.
//   2. RECUPERAÇÃO — uma tentativa nova, com token novo, antes de desistir.
//      Uma só: duas seriam um ciclo à frente de quem está à espera.
//   3. NUNCA DEIXAR O LEITOR MORTO — o `<audio>` que errou sai do `playerRef`.
//      Já saía pelo caminho observado; passa a sair também quando não chega
//      callback nenhum, que é o caminho que ninguém vigiava.
//
// Puro de propósito (sem React, sem SDK, sem temporizadores) para que estas três
// decisões se testem sem browser: tests/js/midaSpeechFailure.test.mjs.

/** Quanto esperar pela reprodução antes de dar a locução por perdida. */
export const SYNTHESIS_TIMEOUT_MS = 8000;

/** Quantas vezes se tenta a MESMA locução, no total. */
export const MAX_SPEECH_ATTEMPTS = 2;

/**
 * Espera antes de repetir. Repetir no mesmo instante não ajuda em nada — se o
 * Azure acabou de recusar o handshake, recusa-o outra vez — e numa resposta em
 * streaming de N frases seriam 2N sockets encostados uns aos outros. A dispersão
 * (o chamador soma até `RETRY_JITTER_MS`) evita que as frases de uma resposta
 * batam todas à porta ao mesmo tempo.
 */
/**
 * Timeout do POST a /web-api/mida/speech/token. O `window.axios` não define
 * nenhum, e sem ele um pedido que nunca resolvesse pendurava a locução — fila
 * presa e o `onIdle` (que reabre o micro em mãos livres) a nunca disparar.
 */
export const TOKEN_REQUEST_TIMEOUT_MS = 5000;

export const RETRY_DELAY_MS = 400;
export const RETRY_JITTER_MS = 200;

/**
 * @typedef {object} SpeechFailureContext
 * @property {string}  stage       onde falhou ("handshake", "cancelada", ...)
 * @property {number}  attempt     tentativa em curso, a começar em 1
 * @property {boolean} [superseded] esta tentativa já foi ultrapassada por outra
 * @property {boolean} [cancelled]  a locução foi cancelada entretanto
 * @property {number}  [maxAttempts]
 */

/**
 * @typedef {object} SpeechFailurePlan
 * @property {boolean} ignore          não mexer em nada (callback atrasado)
 * @property {boolean} clearPlayer     tirar o leitor morto do playerRef
 * @property {boolean} invalidateToken forçar token novo no próximo pedido
 * @property {boolean} retry           tentar outra vez esta mesma locução
 * @property {false|"breadcrumb"|"event"} report  como registar. UM evento por
 *   locução perdida; a falha que ainda vai ser repetida fica em migalha, senão
 *   uma resposta em streaming de N frases enchia o GlitchTip com 2N entradas.
 * @property {boolean} surfaceError    dizer ao utilizador que a voz falhou
 * @property {boolean} release         libertar o bloqueio da fila
 */

/**
 * Decide o que fazer com uma locução que falhou.
 *
 * @param {SpeechFailureContext} ctx
 * @returns {SpeechFailurePlan}
 */
export function decideSpeechFailure({
    stage = "desconhecida",
    attempt = 1,
    superseded = false,
    cancelled = false,
    maxAttempts = MAX_SPEECH_ATTEMPTS,
} = {}) {
    // Um callback de uma tentativa já ultrapassada não pode mexer em nada: se
    // libertasse a fila, soltava-a a meio da tentativa que a substituiu.
    if (superseded) {
        return plan({ ignore: true });
    }

    // Cancelada de propósito (pergunta nova, barge-in, fechar a Mida, mudar de
    // conversa, navegar): não é uma avaria, não se avisa ninguém e não se repete.
    // Mas LIBERTA — é a regra que o #346 fixou e que continua a valer.
    if (cancelled) {
        return plan({ clearPlayer: true, release: true });
    }

    // Avaria a sério. Há tentativa nova? Então ainda não se desiste: não se
    // liberta a fila (a locução continua em curso) nem se assusta o utilizador.
    // Fica na consola e numa migalha — se a repetição salvar o turno, não vale
    // um evento; se não salvar, o evento a seguir conta a história inteira.
    if (attempt < maxAttempts) {
        return plan({
            clearPlayer: true,
            invalidateToken: true,
            retry: true,
            report: "breadcrumb",
        });
    }

    // Esgotadas as tentativas: perde-se a locução, mas em voz alta — e UMA vez.
    return plan({
        clearPlayer: true,
        invalidateToken: true,
        report: "event",
        surfaceError: true,
        release: true,
    });
}

const plan = (over) => ({
    ignore: false,
    clearPlayer: false,
    invalidateToken: false,
    retry: false,
    report: false,
    surfaceError: false,
    release: false,
    ...over,
});

export default decideSpeechFailure;
