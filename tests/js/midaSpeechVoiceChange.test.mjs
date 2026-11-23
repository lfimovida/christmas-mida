// LF-100579 — «mudar a voz da Mida não funciona».
//
// Duas metades. A do servidor (gravar Definições Gerais dava 500 em MyISAM, por
// isso a voz nunca chegava à BD) está em tests/Feature/GeneralSettingsMyIsamSaveTest.php.
// Esta é a do browser: o token de /web-api/mida/speech/token traz a voz, o widget
// guarda-o até expirar (~10 min) e a Mida não é remontada ao navegar. Sem aviso,
// quem gravava uma voz nova continuava a ouvir a antiga durante minutos.
//
// Não há harness de DOM neste repositório: as duas pontas (quem avisa e quem ouve)
// são lidas no código-fonte, e o canal entre elas é exercitado a sério.
//
//   node --test tests/js/midaSpeechVoiceChange.test.mjs
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

import * as speechToken from "../../resources/js/Components/Mida/speechToken.js";

const root = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const read = (p) => readFileSync(join(root, p), "utf8");

test("gravar as definições avisa quem está à escuta, e desligar deixa de ouvir", () => {
    assert.equal(typeof speechToken.announceSpeechSettingsChanged, "function");
    assert.equal(typeof speechToken.onSpeechSettingsChanged, "function");

    const target = new EventTarget();
    let cache = { voice: "en-US-Ava:DragonHDLatestNeural", expiresAt: Date.now() + 9 * 60 * 1000 };
    const off = speechToken.onSpeechSettingsChanged(() => {
        cache = null;
    }, target);

    speechToken.announceSpeechSettingsChanged(target);
    assert.equal(cache, null, "o token (e a voz que traz) em cache tem de ser deitado fora");

    cache = { voice: "pt-PT-Harper:MAI-Voice-2.1-Flash" };
    off();
    speechToken.announceSpeechSettingsChanged(target);
    assert.notEqual(cache, null, "depois de desligado, o aviso já não mexe em nada");
});

test("sem window (SSR, testes) as duas funções não rebentam", () => {
    assert.doesNotThrow(() => speechToken.announceSpeechSettingsChanged(undefined));
    const off = speechToken.onSpeechSettingsChanged(() => {}, undefined);
    assert.doesNotThrow(off);
});

test("o widget de voz ouve o aviso e larga o token em cache", () => {
    const src = read("resources/js/Components/Mida/useMidaAzureVoice.js");
    assert.match(src, /import\s*\{[^}]*\bonSpeechSettingsChanged\b[^}]*\}\s*from\s*["']\.\/speechToken["']/);
    assert.match(
        src,
        // LF-1919: the same handler also drops a token request already in flight (it would bring the old voice back).
        /useEffect\(\(\) => onSpeechSettingsChanged\(\(\) => \{\s*tokenRef\.current = null;\s*tokenInflightRef\.current = null;[^\n]*\s*tokenGenRef\.current \+= 1;\s*\}\), \[\]\);/,
        "a subscrição é devolvida ao useEffect (desliga-se ao desmontar) e limpa o tokenRef",
    );
});

test("Definições Gerais avisa só depois de uma gravação bem-sucedida", () => {
    const src = read("resources/js/Pages/Admin/GeneralSettings.jsx");
    assert.match(src, /import\s*\{\s*announceSpeechSettingsChanged\s*\}\s*from\s*["']@\/Components\/Mida\/speechToken["']/);
    const onSuccess = src.slice(src.indexOf("onSuccess:"), src.indexOf("onError:"));
    assert.ok(onSuccess.length > 0, "o submit tem onSuccess antes de onError");
    assert.match(onSuccess, /announceSpeechSettingsChanged\(\);/);
    assert.equal((src.match(/announceSpeechSettingsChanged\(\)/g) || []).length, 1, "um único aviso, no onSuccess");
});
