// End-to-end replay without a real call: synthesizes pt-PT phrases with Azure TTS as 16 kHz PCM and
// streams them to /ws/recall exactly like Recall's audio_mixed_raw.data + participant speech events,
// while listening on /ws/avatar for what Mida says back.
// MANUAL ONLY (calls real Azure TTS/STT; not part of `node --test`; the automated two-meeting replay is test/replay.mjs).
// Usage (env from the worker .env): node scripts/live-replay.mjs <sid> <avatarToken> [baseUrl]
import sdk from 'microsoft-cognitiveservices-speech-sdk';
import WebSocket from 'ws';

const [sid, avatarToken, base = 'wss://mida-meet.outsmartis.dev'] = process.argv.slice(2);
const SCRIPT = [
    [1, 'Bom dia a todos, vamos começar a reunião de vendas de outubro.'],
    [2, 'Temos de rever a campanha na mídia social este mês, a média de leads caiu.'],
    [1, 'Mida, qual é o período de carência do seguro de saúde para partos?'],
    [2, 'A Mida vai gravar isto tudo para a ata, certo?'],
    [1, 'Mida?'],
    [1, 'Resume em duas frases o que dissemos até agora.'],
    [2, 'Mida, silêncio.'],
    [1, 'Ficou decidido que o Ricardo envia a proposta ao cliente até sexta-feira.'],
    [2, 'Mida, podes falar.'],
];
const NAMES = { 1: 'André', 2: 'Ricardo' };

function pcm(text) {
    return new Promise((resolve, reject) => {
        const cfg = sdk.SpeechConfig.fromSubscription(process.env.MIDA_SPEECH_KEY, process.env.MIDA_SPEECH_REGION);
        cfg.speechSynthesisOutputFormat = sdk.SpeechSynthesisOutputFormat.Raw16Khz16BitMonoPcm;
        cfg.speechSynthesisVoiceName = 'pt-PT-DuarteNeural';
        const s = new sdk.SpeechSynthesizer(cfg, null);
        s.speakTextAsync(text, (r) => { s.close(); r.audioData ? resolve(Buffer.from(r.audioData)) : reject(new Error(r.errorDetails)); }, (e) => { s.close(); reject(e); });
    });
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const avatar = new WebSocket(`${base}/ws/avatar?s=${sid}&t=${avatarToken}`);
const heard = [];
avatar.on('message', (raw) => {
    const m = JSON.parse(raw.toString());
    if (m.type === 'speak') {
        heard.push(m.text);
        console.log(`  << AVATAR speak #${m.id}: "${m.text}" (${Math.round(m.audio.length * 0.75 / 1024)} KB mp3, ${m.visemes.length} visemes)`);
        setTimeout(() => avatar.send(JSON.stringify({ type: 'ended', id: m.id })), 1500);
    } else if (m.type !== 'state') console.log('  << AVATAR', m.type);
});
await new Promise((r) => avatar.on('open', r));
avatar.send(JSON.stringify({ type: 'ready' }));

const rec = new WebSocket(`${base}/ws/recall?token=${process.env.WEBHOOK_SECRET}&sid=${sid}`);
await new Promise((r, j) => { rec.on('open', r); rec.on('error', j); });
let rel = 0;
const ev = (event, data) => rec.send(JSON.stringify({ event, data: { data, bot: { id: null } } }));
const ts = () => ({ absolute: new Date().toISOString(), relative: rel });
for (const id of [1, 2]) ev('participant_events.join', { participant: { id, name: NAMES[id] }, timestamp: ts() });
const silence = Buffer.alloc(3200); // 100 ms
async function stream(buf) {
    for (let i = 0; i < buf.length; i += 3200) {
        ev('audio_mixed_raw.data', { buffer: buf.subarray(i, i + 3200).toString('base64'), timestamp: ts() });
        rel += 0.1;
        await sleep(100);
    }
}
await stream(Buffer.concat(Array(10).fill(silence)));
for (const [id, text] of SCRIPT) {
    const audio = await pcm(text);
    console.log(`>> ${NAMES[id]}: ${text}`);
    ev('participant_events.speech_on', { participant: { id, name: NAMES[id] }, timestamp: ts() });
    await stream(audio);
    ev('participant_events.speech_off', { participant: { id, name: NAMES[id] }, timestamp: ts() });
    await stream(Buffer.concat(Array(25).fill(silence)));
}
await stream(Buffer.concat(Array(150).fill(silence)));
console.log(`done; avatar heard ${heard.length} answers`);
rec.close(); avatar.close();
