// LF-1737 (André 27/11 prod): «sometimes she changes to a non-Portuguese voice».
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

const read = (p) => readFileSync(new URL(`../../${p}`, import.meta.url), "utf8");

test("the event stage swaps a multilingual voice for a native pt-PT one; other pages keep theirs", () => {
    const hook = read("resources/js/Components/Mida/useMidaAzureVoice.js");
    // pure helper copied from the hook source (the hook imports the Speech SDK lazily)
    const body = hook.match(/export function stageVoice\(voice, nativeOnly = false\) \{([\s\S]*?)\n\}/)[1];
    const NATIVE = hook.match(/export const NATIVE_PT_VOICE = "([^"]+)"/)[1];
    const stageVoice = new Function("voice", "nativeOnly", "NATIVE_PT_VOICE", body);
    assert.equal(NATIVE, "pt-PT-FernandaNeural");
    assert.equal(stageVoice("en-US-Ava:DragonHDLatestNeural", true, NATIVE), NATIVE);
    assert.equal(stageVoice("pt-PT-RaquelNeural", true, NATIVE), "pt-PT-RaquelNeural");
    assert.equal(stageVoice("en-US-Ava:DragonHDLatestNeural", false, NATIVE), "en-US-Ava:DragonHDLatestNeural");
    assert.match(hook, /const voice = stageVoice\(t\.voice, nativeOnlyRef\.current\);/);
    assert.match(hook, /cfg\.speechSynthesisVoiceName = voice;/);
    assert.match(read("resources/js/Pages/Mida/Evento.jsx"), /nativeOnly: true,/);
});
