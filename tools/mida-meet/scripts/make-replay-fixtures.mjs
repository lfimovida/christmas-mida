// Regenerates test/fixtures/replay-{a,b}.jsonl (+ .recall-transcript.json): two recorded Recall realtime
// streams for the two-meeting replay test. Each line is one websocket message as Recall sends it to
// /ws/recall (participant speech events + audio_mixed_raw.data). Audio is silence except one "phrase"
// frame per utterance carrying MARKER + the text, which the fake STT in test-support/harness.mjs
// recognises. Both meetings reuse participant ids 1 and 2 on purpose (cross-talk would show up by name).
// Usage: node scripts/make-replay-fixtures.mjs
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const MARKER = Buffer.from('\0PHRASE\0');
const out = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'test', 'fixtures');

const MEETINGS = {
    a: {
        names: { 1: 'Ana Alfa', 2: 'Bruno Alfa' },
        script: [
            [1, 'Bom dia, esta é a reunião Alfa sobre a campanha de saúde.'],
            [2, 'Mida, qual é a carência para partos no plano Alfa?'],
            [1, 'Ficou decidido que a proposta Alfa segue na sexta-feira.'],
            [2, 'Obrigado a todos pela reunião Alfa.'],
        ],
        chat: [1, 'link do documento Alfa'],
    },
    b: {
        names: { 1: 'Carla Beta', 2: 'Duarte Beta' },
        script: [
            [1, 'Boa tarde, reunião Beta sobre crédito habitação.'],
            [2, 'Mida, silêncio.'],
            [1, 'Ficou decidido que o processo Beta fecha em novembro.'],
            [2, 'Mida, qual é o prazo do processo Beta?'],
        ],
        chat: [2, 'ata Beta por email'],
    },
};

const silence = Buffer.alloc(640); // 20 ms of 16 kHz mono S16LE

for (const [key, def] of Object.entries(MEETINGS)) {
    const lines = [];
    const finals = [];
    let rel = 0;
    const ts = () => ({ absolute: null, relative: +rel.toFixed(3) });
    const msg = (event, data) => lines.push(JSON.stringify({ event, data: { data: { ...data, timestamp: ts() }, bot: { id: null } } }));
    const audio = (buf) => { msg('audio_mixed_raw.data', { buffer: buf.toString('base64') }); rel += buf.length / 32000; };
    for (const id of [1, 2]) msg('participant_events.join', { participant: { id, name: def.names[id] } });
    for (let i = 0; i < 5; i++) audio(silence);
    for (const [id, text] of def.script) {
        const participant = { id, name: def.names[id] };
        msg('participant_events.speech_on', { participant });
        const start = rel;
        let phrase = Buffer.concat([MARKER, Buffer.from(text, 'utf8')]);
        if (phrase.length % 2) phrase = Buffer.concat([phrase, Buffer.alloc(1)]);
        audio(phrase);
        for (let i = 0; i < 25; i++) audio(silence); // the rest of the utterance (~0.5 s)
        msg('participant_events.speech_off', { participant });
        for (let i = 0; i < 10; i++) audio(silence);
        finals.push({ participant, words: text.split(' ').map((w, j) => ({ text: w, start_timestamp: { relative: start + j * 0.02 } })) });
    }
    const [cid, ctext] = def.chat;
    msg('participant_events.chat_message', { participant: { id: cid, name: def.names[cid] }, data: { text: ctext } });
    fs.writeFileSync(path.join(out, `replay-${key}.jsonl`), lines.join('\n') + '\n');
    fs.writeFileSync(path.join(out, `replay-${key}.recall-transcript.json`), JSON.stringify(finals, null, 1) + '\n');
    console.log(`replay-${key}: ${lines.length} messages, ${rel.toFixed(2)} s`);
}
