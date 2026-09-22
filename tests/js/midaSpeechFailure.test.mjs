// LF-100278 — a Mida ficava muda durante ~2 minutos e voltava sozinha.
//
// O MECANISMO, em duas metades:
//
//  1. A CAUSA, e é nossa. `MidaController::speechToken` guardava o token do
//     Azure numa cache de 9 minutos fixos; o token do Azure vive 10 minutos a
//     partir da EMISSÃO. A cache é partilhada por todos os separadores, por isso
//     quem pedia o token quando a entrada já tinha `a` minutos recebia um token
//     com `10 − a` minutos de vida. Do outro lado, o cliente fazia
//     `expiresAt = Date.now() + 9 min` — assumia que um token acabado de RECEBER
//     tinha acabado de ser EMITIDO. Entre uma coisa e outra fica uma janela de
//     `a − 1` minutos em que cada handshake para o Azure leva 401, e um 401 no
//     upgrade de um websocket chega ao browser como um fecho 1006 sem razão
//     nenhuma. Zero SSML enviado, porque nada chegou a ser pedido.
//     A cura sem reload era, precisamente, a renovação dos 9 minutos do cliente.
//     (O lado do servidor é asserido em tests/Feature/Mida/MidaSpeechTokenTest.php.)
//
//     Confirmado com a captura de browser em `1a6ca6a9d`: 1.º socket ao minuto
//     0,72 (⇒ o cliente renova aos 9,72), 1.ª recusa ao minuto 6,86 (⇒ o token
//     real morria aí, logo fora emitido 10 min antes, com a cache do servidor já
//     com ~3,8 min), última recusa ao minuto 9,65 e recuperação ao minuto 10,02 —
//     o primeiro socket DEPOIS da renovação do cliente. Nove recusas seguidas,
//     todas `opened:false`, `sends:0`, `1006`. Um limite de débito do Azure não
//     sararia exactamente na nossa fronteira de renovação, a 22 s de distância.
//
//  2. O COMPORTAMENTO perante a falha — e aqui a leitura óbvia da assinatura
//     estava ao contrário, o que vale a pena deixar escrito. O `connectImpl` do
//     SDK REJEITA quando o handshake falha e o `Speak()` chama-nos de volta com
//     `ResultReason.Canceled`: o SDK sabe e diz. Na captura, socket fechado com
//     1006 em `t=412302` e `pause() 0.00` em `t=412303` — o `pause()` é o nosso
//     `failed()`, não o `cancelSpeech()` do turno seguinte (esse vinha 40 s
//     depois). A fila NÃO ficava presa e o leitor NÃO ficava pendurado.
//
//     O que faltava era saber: o erro ia para um `useState` que só aparece como
//     uma linha de 11px no cabeçalho da Sheet, some no turno seguinte e não
//     existe no ecrã inteiro. Zero na consola, zero no GlitchTip. Sobra ainda um
//     caminho sem callback nenhum (`receiveMessage` acaba num
//     `catch (e) { // TODO: What goes here? }`), e é para esse que há um vigia.
//
// O gatilho é remoto: o Azure recusar um handshake não se provoca a partir de um
// teste, e um teste que finja que sim está a testar as suas próprias suposições.
// O que se testa aqui é o que é nosso: a conta do prazo do token, e a política
// de falha — registar, repetir com token novo, largar o leitor morto e libertar
// a fila. Sem isso, o que acontece é o que aconteceu: dois minutos de silêncio.
//
//   node --test tests/js/midaSpeechFailure.test.mjs
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

import {
    resolveTokenExpiry,
    TOKEN_SAFETY_MS,
    TOKEN_FALLBACK_MS,
} from "../../resources/js/Components/Mida/speechToken.js";
import {
    decideSpeechFailure,
    MAX_SPEECH_ATTEMPTS,
    SYNTHESIS_TIMEOUT_MS,
} from "../../resources/js/Components/Mida/speechFailure.js";

const root = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const read = (p) => readFileSync(join(root, p), "utf8");
const hook = read("resources/js/Components/Mida/useMidaAzureVoice.js");

const SEC = 1000;
const MIN = 60 * SEC;

// ---------------------------------------------------------------- o prazo ----

test("REGRESSÃO LF-100278: o prazo do cliente nunca passa a validade real do token", () => {
    const now = 1_700_000_000_000;

    // O caso que partia: a cache do servidor tinha 8 minutos quando este
    // separador pediu o token, logo sobram 2 minutos de vida real.
    const expiraDaquiA2Min = { expires_at: (now + 2 * MIN) / 1000 };
    const prazo = resolveTokenExpiry(expiraDaquiA2Min, now);

    assert.ok(
        prazo <= now + 2 * MIN,
        "o cliente não pode confiar no token para além do `exp` do próprio token"
    );
    // A conta antiga dava exactamente isto, e era 7 minutos de Mida muda.
    assert.ok(prazo < now + 9 * MIN, "a conta antiga (agora + 9 min) está morta");
    assert.equal(prazo, now + 2 * MIN - TOKEN_SAFETY_MS, "com a margem de handshake descontada");
});

test("um token com muita vida pela frente é usado até perto do fim", () => {
    const now = 1_700_000_000_000;
    const prazo = resolveTokenExpiry({ expires_at: (now + 10 * MIN) / 1000 }, now);
    assert.equal(prazo, now + 10 * MIN - TOKEN_SAFETY_MS);
});

test("um token que chega sem margem nenhuma já nasce vencido — e força renovação", () => {
    const now = 1_700_000_000_000;
    // Vinte segundos de vida: menos do que a margem de handshake.
    const prazo = resolveTokenExpiry({ expires_at: (now + 20 * SEC) / 1000 }, now);
    assert.ok(prazo < now, "um prazo no passado obriga o pedido seguinte a renovar");
});

test("sem validade absoluta assume-se o MÍNIMO, nunca os 9 minutos de antes", () => {
    const now = 1_700_000_000_000;
    for (const data of [{}, { expires_at: null }, { expires_at: 0 }, { expires_at: "nada" }, undefined]) {
        const prazo = resolveTokenExpiry(data, now);
        assert.equal(prazo, now + TOKEN_FALLBACK_MS, `resposta ${JSON.stringify(data)}`);
        assert.ok(prazo < now + 9 * MIN, "confiar a mais custa dois minutos de assistente muda");
    }
});

// ------------------------------------------------------- a política de falha --

test("REGRESSÃO LF-100278: uma síntese que nunca responde não pode passar em silêncio", () => {
    const plano = decideSpeechFailure({ stage: "reprodução nunca começou", attempt: 1 });

    assert.equal(plano.report, true, "o primeiro falhanço é o sinal que nunca existiu");
    assert.equal(plano.clearPlayer, true, "o <audio> morto não fica pendurado no playerRef");
    assert.equal(plano.retry, true, "recupera-se em vez de se perder o turno");
    assert.equal(plano.invalidateToken, true, "com token novo — é o que o reload fazia");
    assert.equal(plano.release, false, "a locução ainda está em curso: a fila não se solta");
});

test("esgotadas as tentativas, perde-se a locução mas em voz alta", () => {
    const plano = decideSpeechFailure({
        stage: "reprodução nunca começou",
        attempt: MAX_SPEECH_ATTEMPTS,
    });

    assert.equal(plano.retry, false, "duas repetições seriam um ciclo à frente de quem espera");
    assert.equal(plano.report, true, "chega aos nossos registos");
    assert.equal(plano.surfaceError, true, "e a quem está à espera de a ouvir");
    assert.equal(plano.clearPlayer, true);
    assert.equal(plano.release, true, "a fila avança — a regra do #346 continua de pé");
});

test("um cancelamento não é uma avaria: não se regista, não se repete, mas LIBERTA", () => {
    const plano = decideSpeechFailure({ stage: "erro de síntese", attempt: 1, cancelled: true });

    assert.equal(plano.report, false, "pergunta nova, barge-in ou fechar a Mida não são avarias");
    assert.equal(plano.surfaceError, false, "nem põem uma linha vermelha debaixo da cara dela");
    assert.equal(plano.retry, false, "repetir uma locução cancelada era voltar a falar por cima");
    assert.equal(plano.release, true, "mas a fila avança sempre — os seis caminhos de saída do #346");
    assert.equal(plano.clearPlayer, true);
});

test("um callback atrasado de uma tentativa já substituída não mexe em nada", () => {
    const plano = decideSpeechFailure({ stage: "erro de síntese", attempt: 1, superseded: true });

    assert.equal(plano.ignore, true);
    assert.equal(
        plano.release,
        false,
        "libertar aqui soltava a fila por baixo da tentativa que a substituiu"
    );
    assert.equal(plano.retry, false);
    assert.equal(plano.report, false);
});

test("ser cancelada ganha a ser repetida, e ser substituída ganha a tudo", () => {
    // Uma tentativa substituída E cancelada (o caso real: a repetição incrementa
    // a geração, por isso a anterior vê-se cancelada) tem de ficar quieta.
    const plano = decideSpeechFailure({
        stage: "erro de síntese",
        attempt: 1,
        superseded: true,
        cancelled: true,
    });
    assert.equal(plano.ignore, true);
});

test("a política é fechada: nenhum caminho deixa a fila presa sem repetir", () => {
    for (const attempt of [1, MAX_SPEECH_ATTEMPTS]) {
        for (const cancelled of [false, true]) {
            const plano = decideSpeechFailure({ stage: "x", attempt, cancelled });
            assert.ok(
                plano.release || plano.retry,
                `attempt=${attempt} cancelled=${cancelled}: ou liberta, ou tenta outra vez`
            );
        }
    }
});

// ------------------------------------------------------------- a ligação ----

test("o hook usa a validade que o servidor manda, e não uma conta sua", () => {
    assert.match(
        hook,
        /expiresAt:\s*resolveTokenExpiry\(res\.data\)/,
        "getToken tem de derivar o prazo do corpo da resposta"
    );
    assert.doesNotMatch(
        hook,
        /Date\.now\(\)\s*\+\s*9\s*\*\s*60\s*\*\s*1000/,
        "a conta dos 9 minutos é o bug do LF-100278 e não pode voltar"
    );
});

test("uma repetição pede token novo em vez de reutilizar o que falhou", () => {
    assert.match(hook, /getToken\s*=\s*useCallback\(async \(force = false\)/);
    assert.match(hook, /if \(!force && t && t\.expiresAt > Date\.now\(\)\) return t;/);
    assert.match(hook, /attempt\(\{ number: number \+ 1, freshToken: true \}\)/);
    assert.match(hook, /makeConfig\(freshToken\)/);
});

test("há um vigia, e só a reprodução a começar o desarma", () => {
    assert.match(hook, /watchdog = setTimeout\(/, "sem vigia, um 1006 engolido é silêncio eterno");
    assert.match(
        hook,
        /player\.onAudioStart = \(\) => \{\s*(?:\/\/[^\n]*\n\s*)*stopWatchdog\(\);/,
        "é a reprodução, não a ligação, que prova que a locução está viva"
    );
    assert.ok(SYNTHESIS_TIMEOUT_MS > 0 && SYNTHESIS_TIMEOUT_MS <= 30000, "um prazo humano");
});

test("o leitor morto sai do playerRef sem esperar pelo turno seguinte", () => {
    assert.match(hook, /const dropPlayer = \(\) => \{\s*if \(playerRef\.current === player\) playerRef\.current = null;/);
    assert.match(hook, /if \(plan\.clearPlayer\) \{/, "a política manda largar o leitor");
});

test("a falha chega ao GlitchTip — e nunca leva o texto da locução", () => {
    assert.match(hook, /Sentry\.captureMessage\(`Mida speech failed: \$\{stage\}`/);
    assert.match(hook, /console\.warn\("\[Mida\] falha de síntese de voz:"/);

    // A função de report só recebe `stage` e `detail`; o texto falado nunca lá
    // entra. Esta é a mesma regra do MidaErrorReporter: a forma da avaria, não o
    // seu conteúdo — é conversa com dados de clientes.
    const chamadas = hook.match(/reportSpeechFailure\([^)]*\)/g) ?? [];
    assert.ok(chamadas.length >= 2, "há falhas reportadas");
    for (const chamada of chamadas) {
        assert.doesNotMatch(chamada, /\b(clean|text|ssml)\b/, `fuga de conteúdo em ${chamada}`);
    }
});

test("um GlitchTip em baixo não pode ser mais uma razão para a Mida falhar", () => {
    const corpo = hook.slice(hook.indexOf("export const reportSpeechFailure"));
    const fim = corpo.indexOf("\n};");
    assert.match(corpo.slice(0, fim), /try \{[\s\S]*Sentry\.captureMessage[\s\S]*\} catch \{/);
});

test("NÃO REGREDIR: a voz continua a falar através de uma navegação do Inertia", () => {
    // O LF-100267 validou isto: a Mida vive FORA do <App>, por isso uma
    // navegação não a desmonta e a locução não é interrompida. Nada nesta
    // correcção pode ligar cancelamento a navegação.
    const app = read("resources/js/app.jsx");
    assert.match(app, /<MidaWidget/, "a Mida é montada ao lado do <App>, não dentro dele");
    assert.doesNotMatch(hook, /router\.(visit|on)|inertia:/i, "a voz não sabe o que é navegar");
});

test("NÃO REGREDIR: o palco bloqueia o scroll por classe, nunca pelo style inline do body", () => {
    // react-remove-scroll tira uma fotografia ao style inline do body; escrever
    // lá deixa o scroll partido depois de fechar.
    const widget = read("resources/js/Components/Mida/MidaWidget.jsx");
    assert.doesNotMatch(widget, /document\.body\.style/);
    assert.match(widget, /mida-stage-open/);
});
