// LF-1660 — «InvalidStateError: The object is in an invalid state.» (Safari).
//
// O `SpeakerAudioDestination` do Azure Speech SDK (1.51) cria um MediaSource
// quando o sintetizador lhe define o `format`, e o handler `onsourceopen` que
// regista faz logo `mediaSource.duration = …`. O Safari recusa esse setter com
// InvalidStateError (DOMException 11) quando o MediaSource já não está `open` —
// e o handler corre numa tarefa própria do browser, fora de qualquer promessa do
// SDK, por isso a exceção sobe ao `window.onerror` e chega ao GlitchTip como
// erro por tratar, com a stack só dentro do bundle do SDK.
//
// Acontece com um leitor que NÓS já largámos (barge-in, cancelamento, desistência
// do vigia): o `sourceopen` já estava na fila quando o leitor foi descartado.
// Para esse leitor não há nada a fazer — o handler passa a não fazer nada. Para
// o leitor ainda em uso, a mesma avaria significa que o áudio nunca vai começar;
// quem trata disso é o vigia do `speakOne` (repete ou desiste e reporta), e
// aqui só se deixa um breadcrumb para o evento dele levar o contexto.
//
// Mexe em `privMediaSource`, um campo privado do SDK, tal como o hook já lê
// `internalAudio`. Se uma versão futura do SDK mudar a forma, o guarda fica
// inerte (não embrulha nada) em vez de partir a voz.

const RETIRED = Symbol("midaSpeakerRetired");

const findAccessor = (obj, name) => {
    for (let o = obj; o; o = Object.getPrototypeOf(o)) {
        const d = Object.getOwnPropertyDescriptor(o, name);
        if (d) return d;
    }
    return null;
};

/** Marca um leitor como descartado: um `sourceopen` atrasado passa a ser ignorado. */
export const retireSpeaker = (player) => {
    if (player && typeof player === "object") player[RETIRED] = true;
};

export const isSpeakerRetired = (player) => Boolean(player?.[RETIRED]);

const wrapSourceOpen = (player, onProblem) => {
    const ms = player.privMediaSource;
    const original = ms?.onsourceopen;
    if (typeof original !== "function") return;
    ms.onsourceopen = function guardedSourceOpen(event) {
        if (player[RETIRED]) return;
        if (ms.readyState !== "open") {
            onProblem?.("mediasource-not-open", { readyState: ms.readyState ?? null });
            return;
        }
        try {
            return original.call(this, event);
        } catch (e) {
            onProblem?.("sourceopen-threw", { name: e?.name ?? null, message: e?.message ?? String(e) });
            return undefined;
        }
    };
};

/**
 * Instala o guarda num `SpeakerAudioDestination` acabado de criar, ANTES de o
 * entregar ao sintetizador (é ele quem define o `format`, que cria o MediaSource).
 *
 * @param player     instância de sdk.SpeakerAudioDestination
 * @param onProblem  (kind, detail) — chamado para o leitor AINDA em uso cujo
 *                   `sourceopen` não pôde correr; nunca para um leitor descartado.
 */
export const guardSpeaker = (player, onProblem) => {
    if (!player || typeof player !== "object") return player;
    const desc = findAccessor(Object.getPrototypeOf(player), "format");
    if (!desc?.set) return player;   // forma do SDK desconhecida: não mexer
    Object.defineProperty(player, "format", {
        configurable: true,
        enumerable: false,
        get() {
            return desc.get ? desc.get.call(this) : undefined;
        },
        set(format) {
            desc.set.call(this, format);
            wrapSourceOpen(this, onProblem);
        },
    });
    return player;
};
