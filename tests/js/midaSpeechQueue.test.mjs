// LF — fila de voz da Mida (PR #316 continuada).
//
// O bug que estes testes fecham: `playingRef` era limpo num único sítio
// (player.onAudioEnd) e o caminho de síntese tinha quatro saídas que nunca lá
// chegavam. Bastava uma delas para a fila ficar presa PARA SEMPRE — tudo o que
// viesse a seguir era enfileirado e nunca tocado, e o fim-de-resposta (que
// reabre o microfone em mãos livres) nunca mais disparava.
//
// Duas metades, porque não há harness de DOM neste repositório:
//   1. a máquina de estados pura de resources/js/Components/Mida/speechQueue.js,
//      exercitada saída a saída, incluindo a repro concreta do relatório: uma
//      resposta com uma tabela markdown, em que o separador `|---|---|` chega
//      como fragmento próprio e fica vazio depois de limpo;
//   2. a ligação no hook e no widget, lida do código-fonte como faz
//      simulatorResultsSlotWiring.test.mjs — que a fila é libertada em cada
//      saída de speakOne e que uma pergunta nova cancela a locução anterior.
//
//   node --test tests/js/midaSpeechQueue.test.mjs
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

import { createSpeechQueue, DEFAULT_QUEUE_LIMIT } from "../../resources/js/Components/Mida/speechQueue.js";
import { stripMarkdownForSpeech } from "../../resources/js/Components/Mida/speechText.js";

const root = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const read = (p) => readFileSync(join(root, p), "utf8");

/** Uma fila que regista o que arrancou e quantas vezes ficou vazia. */
const harness = (opts = {}) => {
    const started = [];
    let idle = 0;
    const queue = createSpeechQueue({
        start: (text, id) => started.push({ text, id }),
        onIdle: () => {
            idle += 1;
        },
        ...opts,
    });
    return {
        queue,
        started,
        idle: () => idle,
        last: () => started[started.length - 1],
    };
};

test("a primeira locução arranca logo e as seguintes ficam em fila", () => {
    const h = harness();
    h.queue.push("Olá.");
    h.queue.push("Como posso ajudar?");
    assert.equal(h.started.length, 1, "só uma locução pode estar a tocar");
    assert.equal(h.queue.size, 1);
    assert.equal(h.queue.playing, true);

    h.queue.release(h.last().id);
    assert.deepEqual(h.started.map((s) => s.text), ["Olá.", "Como posso ajudar?"]);
});

test("a fila só se dá por terminada depois de a última locução ser libertada", () => {
    const h = harness();
    h.queue.push("Uma frase.");
    assert.equal(h.idle(), 0, "ainda está a falar");
    h.queue.release(h.last().id);
    assert.equal(h.idle(), 1, "fim de resposta: é isto que reabre o micro em mãos livres");
    assert.equal(h.queue.playing, false);
});

test("release é idempotente — não salta uma frase quando dois caminhos libertam a mesma locução", () => {
    // Acontece de verdade: o callback de erro do SDK liberta, e a seguir o
    // player.close() ainda dispara o onAudioEnd da mesma locução.
    const h = harness();
    h.queue.push("A.");
    h.queue.push("B.");
    h.queue.push("C.");
    const first = h.last().id;
    assert.equal(h.queue.release(first), true);
    assert.equal(h.queue.release(first), false, "a segunda chamada não avança nada");
    assert.deepEqual(h.started.map((s) => s.text), ["A.", "B."]);
});

test("um callback atrasado de uma locução já ultrapassada não mexe na fila", () => {
    const h = harness();
    h.queue.push("A.");
    const stale = h.last().id;
    h.queue.release(stale);            // A termina, B arranca
    h.queue.push("B.");
    h.queue.push("C.");
    const playing = h.last().id;
    assert.equal(h.queue.release(stale), false, "id velho é ignorado");
    assert.equal(h.queue.currentId, playing, "B continua a tocar");
    assert.equal(h.queue.size, 1);
});

test("uma saída que liberta ainda dentro do start não recorre nem perde frases", () => {
    // É o caso do texto que fica vazio depois de limpar a markdown, ou da
    // geração obsoleta: speakOne devolve e liberta de imediato, sem áudio.
    const started = [];
    const queue = createSpeechQueue({
        start: (text, id) => {
            started.push(text);
            if (text.startsWith("vazio")) queue.release(id);   // falha imediata
        },
    });
    queue.push("vazio 1");
    queue.push("vazio 2");
    queue.push("boa frase.");
    assert.deepEqual(started, ["vazio 1", "vazio 2", "boa frase."]);
    assert.equal(queue.playing, true, "a boa frase está mesmo a tocar");
    assert.equal(queue.size, 0);
});

test("REGRESSÃO: uma saída que não libertasse prenderia a fila para sempre", () => {
    // O comportamento que a PR #316 introduziu, reproduzido de propósito: se
    // quem arranca a locução não libertar, nada mais é tocado e o fim de
    // resposta nunca chega. É exatamente isto que o `release()` em todos os
    // caminhos de speakOne impede.
    const started = [];
    let idle = 0;
    const queue = createSpeechQueue({
        start: (text) => started.push(text),
        onIdle: () => {
            idle += 1;
        },
    });
    queue.push("primeira.");           // arranca e nunca liberta
    queue.push("segunda.");
    queue.push("terceira.");
    assert.deepEqual(started, ["primeira."]);
    assert.equal(queue.size, 2, "tudo o resto ficou preso");
    assert.equal(idle, 0, "o micro nunca reabriria");
});

test("cancelar esquece a fila e não conta como fim de resposta", () => {
    const h = harness();
    h.queue.push("A.");
    h.queue.push("B.");
    h.queue.reset();
    assert.equal(h.queue.size, 0);
    assert.equal(h.queue.playing, false);
    assert.equal(h.idle(), 0, "cancelar não é acabar de falar");
    // Depois de cancelar, a fila volta a funcionar do zero.
    h.queue.push("C.");
    assert.equal(h.last().text, "C.");
});

test("um fragmento vazio nunca ocupa lugar na fila", () => {
    const h = harness();
    assert.equal(h.queue.push(""), false);
    assert.equal(h.queue.push("   \n  "), false);
    assert.equal(h.queue.push(null), false);
    assert.equal(h.queue.push(undefined), false);
    assert.equal(h.started.length, 0);
    assert.equal(h.queue.playing, false);
});

test("a fila tem um limite — uma resposta desbocada não guarda minutos de áudio", () => {
    const h = harness({ limit: 3 });
    h.queue.push("a tocar.");          // esta sai logo da fila
    assert.equal(h.queue.push("1."), true);
    assert.equal(h.queue.push("2."), true);
    assert.equal(h.queue.push("3."), true);
    assert.equal(h.queue.push("4."), false, "acima do limite é recusado em silêncio");
    assert.equal(h.queue.size, 3);
    assert.ok(DEFAULT_QUEUE_LIMIT >= 32, "o limite por omissão tem de caber numa resposta normal");
});

// --- A repro concreta do relatório: a tabela markdown -------------------------

// Cópia do splitSpeakable de MidaWidget.jsx (corta no último fim de frase, e `\n` conta).
const splitSpeakable = (buffer) => {
    const m = buffer.match(/^[\s\S]*[.!?…:\n]/);
    if (!m) return [null, buffer];
    return [m[0], buffer.slice(m[0].length)];
};

test("o separador de uma tabela markdown chega sozinho e fica vazio depois de limpo", () => {
    // É esta a peça que prendia a fila: o splitSpeakable corta em `\n`, por isso
    // `|---|---|` chega como fragmento próprio, passa a guarda de comprimento do
    // widget (trim().length > 1) e o replaceTables não o salva — precisa do
    // cabeçalho e do separador na MESMA string, e o streaming separa-os.
    const chunk = "|---|---|\n";
    const [speakable] = splitSpeakable(chunk);
    assert.equal(speakable, chunk, "o widget considera-o falável");
    assert.ok(speakable.trim().length > 1, "passa a guarda de comprimento do widget");
    assert.equal(stripMarkdownForSpeech(speakable), "", "mas não sobra nada para falar");
});

test("uma resposta com tabela, fragmento a fragmento, não prende a fila", () => {
    // Simula o caminho real: deltas → splitSpeakable → filtro do speakNext → fila.
    const h = harness();
    const speakNext = (text) => {
        if (!stripMarkdownForSpeech(text)) return;    // o filtro que acrescentámos
        h.queue.push(text);
    };

    const deltas = [
        "Aqui estão as comissões.\n",
        "| Mês | Valor |\n",
        "|---|---|\n",
        "| Junho | 1.998,40 € |\n",
        "Precisas de mais alguma coisa?",
    ];
    let pending = "";
    for (const delta of deltas) {
        pending += delta;
        const [speakable, rest] = splitSpeakable(pending);
        if (speakable && speakable.trim().length > 1) {
            pending = rest;
            speakNext(speakable);
        }
    }
    if (pending.trim()) speakNext(pending);

    // Tudo o que entrou na fila tem mesmo texto para falar…
    for (const { text } of h.started) {
        assert.notEqual(stripMarkdownForSpeech(text), "", `fragmento mudo na fila: ${JSON.stringify(text)}`);
    }
    // …e a fila escoa até ao fim, frase a frase.
    let guard = 0;
    while (h.queue.playing) {
        h.queue.release(h.last().id);
        assert.ok((guard += 1) < 50, "a fila não escoou");
    }
    assert.equal(h.queue.size, 0);
    assert.equal(h.idle(), 1, "a resposta chegou ao fim e o micro pode reabrir");
    assert.ok(
        h.started.some((s) => /comissões/i.test(s.text)),
        "a primeira frase foi falada"
    );
    assert.ok(
        h.started.some((s) => /mais alguma coisa/i.test(s.text)),
        "a última frase, depois da tabela, também foi falada"
    );
});

// --- Ligação no código real ---------------------------------------------------

test("speakOne liberta a fila em todos os caminhos de saída", () => {
    const src = read("resources/js/Components/Mida/useMidaAzureVoice.js");
    const body = src.slice(src.indexOf("const speakOne = useCallback"), src.indexOf("speakOneRef.current = speakOne"));
    assert.ok(body.length > 0, "speakOne não foi encontrado");

    assert.ok(
        /queueRef\.current\.release\(utteranceId\)/.test(body),
        "a libertação tem de passar pela fila"
    );
    // Desde o LF-100278 uma locução pode ser TENTADA mais do que uma vez (um
    // handshake recusado pelo Azure não produz callback nenhum), por isso as
    // saídas passam por `releaseAttempt`, que é o `release` com uma única guarda:
    // uma tentativa já substituída por outra não pode soltar a fila por baixo
    // dela. Fora desse caso, liberta exactamente como antes.
    assert.ok(
        /const releaseAttempt = \(\) => \{\s*if \(!superseded\(\)\) release\(\);\s*\};/.test(body),
        "releaseAttempt é o release com a guarda da tentativa substituída"
    );

    // Uma guarda por cada saída descrita no relatório.
    assert.ok(/if \(!clean\) \{\s*release\(\);/.test(body), "texto vazio depois de limpo liberta");
    assert.ok(
        /if \(cancelled\(\)\) \{\s*(?:\/\/[^\n]*\n\s*)?(?:stopWatchdog\(\);\s*)?releaseAttempt\(\);/.test(body),
        "geração obsoleta (cancelada durante o pedido do token) liberta"
    );
    assert.ok(/catch \(e\) \{[\s\S]*?releaseAttempt\(\);/.test(body), "a exceção liberta");
    // As duas saídas com áudio (fim normal e falha de síntese) passam pelo mesmo
    // encerramento, e esse liberta sempre — mesmo quando a locução já foi ultrapassada.
    assert.ok(
        /const endUtterance = \(\) => \{[\s\S]*?releaseAttempt\(\);\s*\};/.test(body),
        "o encerramento liberta"
    );
    assert.ok(/const failed = \(\) => \{[\s\S]*?endUtterance\(\);/.test(body), "a falha de síntese encerra");
    assert.ok(/player\.onAudioEnd = \(\) => \{[\s\S]*?endUtterance\(\);/.test(body), "o fim do áudio encerra");
    // …e o release não pode ficar preso atrás da guarda de geração, senão uma locução
    // cancelada a meio do handshake voltava a prender a fila.
    assert.ok(
        /A libertação, essa, é sempre incondicional[\s\S]{0,160}?releaseAttempt\(\);/.test(body),
        "o release do encerramento fica fora da guarda de geração"
    );
    // A sétima saída, nova: a que não produz callback nenhum. Sem ela a locução
    // ficava eternamente «em curso» — dois minutos de Mida muda, LF-100278.
    assert.ok(
        /watchdog = setTimeout\([\s\S]{0,600}?giveUp\(/.test(body),
        "a saída sem resposta nenhuma do serviço também encerra"
    );
    // E nunca mais existe um bloqueio manual fora da fila.
    assert.ok(!/playingRef/.test(src), "o bloqueio manual playingRef tem de desaparecer");
});

test("speakNext e speak recusam o que fica vazio depois de limpar a markdown", () => {
    const src = read("resources/js/Components/Mida/useMidaAzureVoice.js");
    const speakNext = src.slice(src.indexOf("const speakNext = useCallback"));
    assert.ok(
        /if \(!stripMarkdownForSpeech\(text\)\) return false;\s*queueRef\.current\.push\(text\);\s*return true;/.test(speakNext),
        "speakNext filtra antes de enfileirar e diz se enfileirou (LF-1919: a voz híbrida não espera pelo que caiu)"
    );
    const speak = src.slice(src.indexOf("const speak = useCallback"), src.indexOf("const speakNext = useCallback"));
    assert.ok(/if \(!stripMarkdownForSpeech\(text\)\) return;/.test(speak), "speak filtra antes de enfileirar");
});

test("uma pergunta nova cancela a locução anterior em todos os níveis de voz", () => {
    const src = read("resources/js/Components/Mida/MidaWidget.jsx");
    const send = src.slice(src.indexOf("const send = useCallback"), src.indexOf("const sendStreaming = useCallback"));
    assert.ok(send.length > 0, "send não foi encontrado");
    // Antes do primeiro await: tem de calar a resposta anterior logo no início do turno.
    const beforeAwait = send.slice(0, send.indexOf("await"));
    assert.ok(
        /voiceRef\.current\?\.cancelSpeech\?\.\(\)/.test(beforeAwait),
        "send() tem de cancelar a voz no início do turno, não só no caminho sem streaming"
    );
});

test("o temporizador que reabre o microfone é guardado e cancelado", () => {
    const src = read("resources/js/Components/Mida/useMidaAzureVoice.js");
    assert.ok(
        /restartTimerRef\.current = setTimeout\(/.test(src),
        "a reabertura da sessão tem de ficar guardada"
    );
    assert.ok(/clearRestartTimer/.test(src), "e tem de haver forma de a cancelar");
    // O stopListening cancela-a, e o unmount chama o stopListening + o clear.
    const stop = src.slice(src.indexOf("const stopListening = useCallback"), src.indexOf("const continuousRef"));
    assert.ok(/clearRestartTimer\(\)/.test(stop), "parar de ouvir cancela a reabertura agendada");
    const unmount = src.slice(src.indexOf("// Unmount: release mic and speaker."));
    assert.ok(/clearRestartTimer\(\)/.test(unmount), "desmontar cancela a reabertura agendada");
});

test("o ecrã inteiro bloqueia o scroll por classe, nunca pelo style inline do body", () => {
    const src = read("resources/js/Components/Mida/MidaWidget.jsx");
    assert.ok(
        /document\.body\.classList\.add\("mida-stage-open"\)/.test(src) &&
            /document\.body\.classList\.remove\("mida-stage-open"\)/.test(src),
        "o palco tem de usar a classe"
    );
    // O style inline do body é o que o react-remove-scroll do Radix fotografa e repõe:
    // escrever lá deixava a página sem scroll quando as ordens se invertiam (risco da PR #326).
    assert.ok(
        !/document\.body\.style\.overflow/.test(src),
        "MidaWidget não pode escrever no style inline do body"
    );
    assert.ok(
        /body\.mida-stage-open\s*\{[^}]*overflow:\s*hidden/.test(read("resources/css/app.css")),
        "a regra tem de existir no CSS"
    );
});

test("em ecrã inteiro o Esc volta ao painel em vez de fechar a Mida", () => {
    const src = read("resources/js/Components/Mida/MidaWidget.jsx");
    const sheet = src.slice(src.indexOf("<SheetContent"));
    const escape = sheet.slice(sheet.indexOf("onEscapeKeyDown"), sheet.indexOf("className="));
    assert.ok(escape.length > 0, "onEscapeKeyDown não foi encontrado");
    assert.ok(/if \(!stage\) return;/.test(escape), "fora do palco o Esc continua a fechar");
    assert.ok(/event\.preventDefault\(\)/.test(escape), "no palco o Radix não pode fechar a Sheet");
    assert.ok(/setStage\(false\)/.test(escape), "e volta-se ao painel");
});

test("a Sheet escondida por trás do palco sai da ordem de tabulação", () => {
    const src = read("resources/js/Components/Mida/MidaWidget.jsx");
    const sheet = src.slice(src.indexOf("<SheetContent"), src.indexOf("<SheetHeader"));
    assert.ok(/modal=\{!stage\}/.test(src), "a Sheet fica não-modal com o palco aberto");
    assert.ok(
        /\{\.\.\.\(stage \? \{ inert: "" \} : \{\}\)\}/.test(sheet),
        "sem aprisionamento de foco, o Tab chegava aos botões da Sheet escondida"
    );
});

// LF-100276 — SÉTIMA saída. As capacidades deixaram de ser fixas (passaram a
// acompanhar a página actual), e o `if (!enabled) return null` ESCONDE a Mida
// sem desmontar os hooks de voz, que vivem acima dele. Sem esta saída, sair da
// sessão com ela a meio de uma frase deixava-a a falar na página de entrada.
test("largar a voz larga SEMPRE os dois níveis", () => {
    const src = read("resources/js/Components/Mida/MidaWidget.jsx");
    const release = src.slice(
        src.indexOf("const releaseVoice = useCallback"),
        src.indexOf("// LF-100276 — SÉTIMO caminho de saída da fala,")
    );
    assert.ok(release.length > 0, "o releaseVoice não foi encontrado");

    // Qual dos níveis estava a falar é o que já se perdeu quando se chega aqui.
    assert.ok(/browserVoiceRef\.current\?\.cancelSpeech\?\.\(\)/.test(release), "o nível do browser tem de ser calado");
    assert.ok(/browserVoiceRef\.current\?\.stopListening\?\.\(\)/.test(release), "e largar o microfone");
    assert.ok(/azureVoiceRef\.current\?\.cancelSpeech\?\.\(\)/.test(release), "o nível Azure tem de ser calado");
    assert.ok(/azureVoiceRef\.current\?\.stopListening\?\.\(\)/.test(release), "e largar o microfone");
});

test("perder as capacidades cala a Mida", () => {
    const src = read("resources/js/Components/Mida/MidaWidget.jsx");
    const effect = src.slice(src.indexOf("const capabilitiesRef = useRef(null);"));
    assert.ok(effect.length > 0, "o efeito das capacidades não foi encontrado");

    const body = effect.slice(0, effect.indexOf("}, [enabled, voice, speech, releaseVoice]);"));
    assert.ok(body.length > 0, "o efeito tem de depender de enabled, voice e speech — e só deles");

    assert.ok(/releaseVoice\(\)/.test(body), "a voz tem de ser largada nos dois níveis");
    assert.ok(/setConversation\(false\)/.test(body), "as mãos livres não podem ficar ligadas");

    // A primeira montagem não larga nada: uma chamada a cancelSpeech() à entrada
    // não faz mal nenhum hoje, mas é a diferença entre "reagir a uma mudança" e
    // "correr a cada render" — e esta guarda é o que impede o segundo.
    assert.ok(
        /if \(capabilitiesRef\.current === null\) \{[\s\S]*?return;/.test(body),
        "a primeira montagem não tem capacidade nenhuma para largar"
    );
    // E NUNCA na navegação: é isso que deixa a voz continuar a falar através
    // dela (validado com áudio real no #346/#347).
    assert.doesNotMatch(body, /router\.on\(/, "a guarda é a mudança de capacidades, não a navegação");
});

// LF-100276 (adenda — Francisco, em testes, 22/09). As capacidades não chegam:
// CEO → MarketingDirector não lhes mexe (ambos os cargos têm avatar e voz de
// origem), e o histórico visível da pessoa anterior ficava à vista.
test("mudar de PESSOA limpa a conversa e cala a Mida", () => {
    const src = read("resources/js/Components/Mida/MidaWidget.jsx");
    const effect = src.slice(src.indexOf("const userRef = useRef(undefined);"));
    assert.ok(effect.length > 0, "o efeito da identidade não foi encontrado");

    const body = effect.slice(0, effect.indexOf("}, [userId, releaseVoice]);"));
    assert.ok(body.length > 0, "o efeito tem de depender do userId — e só dele");

    // O que é da PESSOA e não da página.
    assert.ok(/setMessages\(\[\]\)/.test(body), "a transcrição tem de ser limpa");
    assert.ok(/setConversationId\(null\)/.test(body), "a conversa do servidor deixa de estar acessível daqui");
    assert.ok(/setConversations\(\[\]\)/.test(body), "o histórico da pessoa anterior deixa de estar visível");
    assert.ok(/setHistoryOpen\(false\)/.test(body), "a sidebar da pessoa anterior fecha");
    assert.ok(/setInput\(""\)/.test(body), "o que estava por enviar era da pessoa anterior");
    assert.ok(/releaseVoice\(\)/.test(body), "e a voz cala-se");
    assert.ok(/turnGenRef\.current \+= 1;/.test(body), "um turno já a caminho tem de desistir");

    // A MESMA pessoa a navegar não pode perder nada: é a metade que o card
    // avisava que se parte sem dar por ela.
    assert.ok(
        /if \(userRef\.current === userId\) return;/.test(body),
        "sem isto, cada render limpava a conversa"
    );
    assert.ok(
        /if \(userRef\.current === undefined\) \{[\s\S]*?return;/.test(body),
        "a primeira montagem não é uma troca de pessoa"
    );
    // O discriminador é a identidade, nunca o cargo (dois utilizadores podem
    // partilhar cargo) e nunca a navegação.
    assert.doesNotMatch(body, /enabled|voice|speech/, "a identidade não se infere das capacidades");
    assert.doesNotMatch(body, /router\.on\(|window\.location/, "e não se infere da navegação");
});

// A INTERACÇÃO com o #350 (LF-100278), que trouxe repetição e vigia à síntese.
//
// Vale um teste próprio porque atravessa duas correcções e nenhuma das duas o
// cobria sozinha: o #350 prende o que a repetição faz, o LF-100276 prende o que
// a troca de pessoa limpa, e a pergunta que fica entre os dois é «uma repetição
// AGENDADA, que dispara depois de a pessoa ter mudado, chega a falar?». Se
// chegasse, falava a conversa da pessoa anterior à pessoa seguinte em voz alta
// — a pior forma possível deste defeito. Os dois lados ligam-se por uma
// GERAÇÃO, e é essa ligação que aqui se prende.
test("uma repetição agendada não sobrevive a uma troca de pessoa", () => {
    const hook = read("resources/js/Components/Mida/useMidaAzureVoice.js");
    const widget = read("resources/js/Components/Mida/MidaWidget.jsx");

    // 1. Quem cala, invalida: o cancelamento sobe a geração.
    const cancel = hook.slice(hook.indexOf("const cancelSpeech = useCallback"), hook.indexOf("const stale = synthRef.current;"));
    assert.ok(cancel.length > 0, "cancelSpeech não foi encontrado");
    assert.ok(/speakGenRef\.current \+= 1;/.test(cancel), "calar a voz tem de invalidar o que está em voo");

    // 2. A repetição agendada confirma a geração ANTES de tentar outra vez.
    const retry = hook.slice(hook.indexOf("if (plan.retry) {"), hook.indexOf("if (plan.surfaceError)"));
    assert.ok(retry.length > 0, "o ramo da repetição não foi encontrado");
    assert.ok(
        /if \(number !== attemptNo \|\| cancelled\(\)\) \{[\s\S]*?return;/.test(retry),
        "a repetição tem de desistir quando a geração já mudou"
    );
    assert.ok(/const cancelled = \(\) => gen !== speakGenRef\.current;/.test(hook), "e `cancelled` é isso mesmo");

    // 3. O vigia também, no ponto em que volta de um await.
    assert.ok(
        /if \(cancelled\(\)\) \{[^\n]*\n\s*stopWatchdog\(\);/.test(hook),
        "o vigia tem de desistir quando a geração mudou durante a espera do token"
    );

    // 4. E a ponta deste lado: a troca de pessoa CALA antes de limpar, que é o
    //    que faz subir a geração que os pontos 2 e 3 consultam.
    const effect = widget.slice(widget.indexOf("const userRef = useRef(undefined);"));
    const body = effect.slice(0, effect.indexOf("}, [userId, releaseVoice]);"));
    assert.ok(
        body.indexOf("releaseVoice()") < body.indexOf("setMessages([])"),
        "calar tem de vir antes de limpar: ao contrário, a repetição ainda via a geração antiga"
    );
    assert.ok(/releaseVoice\(\)/.test(body) && /cancelSpeech/.test(read("resources/js/Components/Mida/MidaWidget.jsx")),
        "e o largar passa pelo cancelSpeech dos dois níveis");
});

test("a troca de pessoa a meio de criar a conversa não repõe o id do dono anterior", () => {
    const src = read("resources/js/Components/Mida/MidaWidget.jsx");
    const ensure = src.slice(src.indexOf("const ensureConversation = useCallback"), src.indexOf("const splitSpeakable"));
    assert.ok(ensure.length > 0, "ensureConversation não foi encontrado");

    // O `POST /conversations` é um ida-e-volta como outro qualquer, e a troca
    // pode cair lá dentro. Sem esta guarda, o `setConversationId` corria DEPOIS
    // de o efeito da identidade ter posto o id a `null` e repunha-o: as
    // mensagens da pessoa nova iam para a conversa da anterior. Não há fuga — o
    // `ownedConversation()` recusa com 403 — mas a Mida dela ficava partida
    // neste separador, atrás de um erro genérico.
    assert.ok(/const gen = turnGenRef\.current;/.test(ensure), "tem de guardar a geração antes do pedido");
    assert.ok(
        /if \(gen !== turnGenRef\.current\) return id;\s*\n\s*setConversationId\(id\);/.test(ensure),
        "e não guardar o id quando a geração já mudou"
    );

    // E o turno pára já a seguir, para não gastar um pedido que só podia levar 403.
    const send = src.slice(src.indexOf("const send = useCallback"), src.indexOf("const sendStreaming = useCallback"));
    assert.ok(
        /const id = await ensureConversation\(\);\s*\n(?:[^\n]*\n)*?\s*if \(gen !== turnGenRef\.current\) return;/.test(send),
        "depois de criar a conversa, o turno confirma a geração antes de seguir"
    );
});

test("uma resposta a caminho da pessoa ANTERIOR não aterra no painel da nova", () => {
    const src = read("resources/js/Components/Mida/MidaWidget.jsx");

    // Limpar a transcrição não chega: o turno que estava em voo voltava a
    // enchê-la — e, com a leitura em voz alta ligada, a dizê-la em voz alta.
    const send = src.slice(src.indexOf("const send = useCallback"), src.indexOf("const sendStreaming = useCallback"));
    assert.ok(/const gen = turnGenRef\.current;/.test(send), "o turno tem de guardar a geração em que começou");
    assert.ok(/sendStreaming\(id, text, gen, client\)/.test(send), "e passá-la ao caminho streaming");
    assert.equal(
        (send.match(/if \(gen !== turnGenRef\.current\) return;/g) || []).length,
        4,
        "criar a conversa, terminar streaming, o caminho alternativo e o catch desistem quando a geração mudou"
    );

    const stream = src.slice(src.indexOf("const sendStreaming = useCallback"), src.indexOf("const onTranscript = "));
    // A guarda tem de estar DENTRO do `handle`, e antes de qualquer coisa que
    // escreva ou fale. Afirmado por POSIÇÃO e não por linhas contadas, para que
    // um comentário entre as duas não passe por regressão.
    const handle = stream.slice(stream.indexOf("const handle = (evt, dataText) => {"), stream.indexOf("// eslint-disable-next-line no-constant-condition"));
    assert.ok(handle.length > 0, "handle() não foi encontrado");
    const guarda = handle.indexOf("if (gen !== turnGenRef.current) return;");
    const primeiraEscrita = handle.indexOf("setMessages(");
    const primeiraFala = handle.indexOf("voiceRef.current?.speakNext");
    assert.ok(guarda !== -1, "cada fatia do stream tem de confirmar a geração");
    assert.ok(guarda < primeiraEscrita, "antes de escrever");
    assert.ok(guarda < primeiraFala, "e antes de falar — é a metade audível que escapa sem isto");
    // `true` e não `false`: devolver false punha quem chamou a repetir a
    // pergunta da pessoa anterior pelo caminho alternativo. Três: o fetch
    // rejeitado (LF-100651: antes `return gen !== …`), a resposta e o fim do stream.
    assert.equal(
        (stream.match(/if \(gen !== turnGenRef\.current\) return true;/g) || []).length,
        3,
        "o stream desiste sem mandar o chamador repetir a pergunta"
    );
});

// LF-100276 (adenda B3) — o resumo proactivo é da PESSOA, e desenha-se por cima
// do botão FECHADO. O Francisco viu a transcrição porque ABRIU o painel; isto
// vê-se sem tocar em nada — nome de cliente e número de processo da pessoa
// anterior, à vista de quem entrar a seguir.
test("o resumo proactivo segue a pessoa, não só o `enabled`", () => {
    const src = read("resources/js/Components/Mida/MidaProactive.jsx");

    // `enabled` NÃO muda de CEO para MarketingDirector: os dois cargos veem a
    // Mida. Sem o `userId` nas dependências não havia pedido novo nenhum.
    assert.ok(/\}, \[enabled, userId\]\);/.test(src), "o efeito do resumo tem de depender também do userId");
    assert.ok(/setItems\(\[\]\);/.test(src), "e limpar o resumo anterior antes de pedir o novo");

    // As dispensas eram uma chave só, partilhada: quem trocasse de conta
    // herdava as dispensas da pessoa anterior e ficava sem ver os SEUS alertas.
    assert.doesNotMatch(src, /const STORAGE_KEY = /, "a chave única foi substituída por uma por pessoa");
    assert.ok(/storageKey = \(userId\) =>/.test(src), "a chave do localStorage é por pessoa");
    assert.ok(/readDismissed\(userId\)/.test(src), "ler é por pessoa");
    assert.ok(/writeDismissed\(userId, next\)/.test(src), "escrever também");
});

test("o widget passa mesmo a identidade ao resumo proactivo", () => {
    const src = read("resources/js/Components/Mida/MidaWidget.jsx");
    assert.match(
        src,
        /<MidaProactive enabled=\{enabled\} userId=\{userId\}/,
        "sem isto o resumo nunca sabe que a pessoa mudou"
    );
});

// LF-1424 (revisão do #407). Abaixo de 640 px o histórico é uma gaveta por cima
// das mensagens: abrir ou criar uma conversa tem de a fechar, senão a pessoa
// escolhe a conversa e continua a ver só a lista.
test("em ecrã estreito, escolher ou criar uma conversa fecha a gaveta do histórico", () => {
    const src = read("resources/js/Components/Mida/MidaWidget.jsx");
    const helper = src.slice(src.indexOf("const closeHistoryOnNarrow = () => {"));
    assert.ok(helper.length > 0, "a guarda do ecrã estreito não foi encontrada");
    assert.match(helper.slice(0, 200), /max-width: 639px\)"\)\.matches\) setHistoryOpen\(false\)/, "fecha só abaixo do breakpoint sm (640 px)");

    for (const fn of ["const newConversation = async", "const openConversation = async"]) {
        const start = src.indexOf(fn);
        assert.ok(start > 0, `${fn} não foi encontrada`);
        const body = src.slice(start, src.indexOf("} catch", start));
        assert.ok(/setConversationId\(res\.data\.conversation\.id\)/.test(body), `${fn}: âncora — o caminho de sucesso`);
        assert.ok(/closeHistoryOnNarrow\(\);/.test(body), `${fn}: a gaveta tem de fechar no caminho de sucesso`);
    }
});
