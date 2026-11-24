// Azure OpenAI (chat + embeddings) and Azure Speech (TTS with visemes, continuous pt-PT STT).
// Keys never leave the server: the avatar page receives finished audio + viseme timings.
import sdk from 'microsoft-cognitiveservices-speech-sdk';
import { config } from './config.js';
import { request } from './http.js';
import { configureRecognition, addRecognitionPhrases } from './speech-profile.js';

// onUsage(tokens) receives Azure's own usage.total_tokens for each call (counted per meeting for costs).
export async function chat(messages, { json = false, maxTokens = 400, temperature = 0.4, onUsage = null, operation = 'answer' } = {}) {
    const a = config.azure;
    const url = `${a.endpoint}/openai/deployments/${a.deployment}/chat/completions?api-version=${a.apiVersion}`;
    const body = { messages, max_tokens: maxTokens, temperature };
    if (json) body.response_format = { type: 'json_object' };
    const res = await request(fetch, url, { method: 'POST', headers: { 'api-key': a.key, 'content-type': 'application/json' }, body: JSON.stringify(body) }, { timeoutMs: 30000, maxBytes: 4 * 1024 * 1024 });
    if (!res.ok) throw new Error(`Azure chat ${res.status}`);
    const out = await res.json();
    if (onUsage && typeof out.usage?.total_tokens === 'number') onUsage(out.usage.total_tokens, { operation, input_tokens: out.usage.prompt_tokens, output_tokens: out.usage.completion_tokens, total_tokens: out.usage.total_tokens, provider: 'azure_openai', service: 'chat', model: out.model, deployment: a.deployment, unit: 'token' });
    const text = out.choices?.[0]?.message?.content ?? '';
    return json ? JSON.parse(text || '{}') : text.trim();
}

export async function embed(text, { onUsage = null, operation = 'embeddings' } = {}) {
    const a = config.azure;
    if (!a.embeddingDeployment) return [];
    const url = `${a.endpoint}/openai/deployments/${a.embeddingDeployment}/embeddings?api-version=${a.apiVersion}`;
    const res = await request(fetch, url, { method: 'POST', headers: { 'api-key': a.key, 'content-type': 'application/json' }, body: JSON.stringify({ input: [text] }) }, { timeoutMs: 30000, maxBytes: 4 * 1024 * 1024 });
    if (!res.ok) throw new Error(`Azure embeddings ${res.status}`);
    const out = await res.json();
    if (onUsage && typeof out.usage?.total_tokens === 'number') onUsage(out.usage.total_tokens, { operation, input_tokens: out.usage.prompt_tokens ?? out.usage.total_tokens, output_tokens: 0, total_tokens: out.usage.total_tokens, provider: 'azure_openai', service: 'embeddings', model: out.model, deployment: a.embeddingDeployment, unit: 'token' });
    return out.data?.[0]?.embedding ?? [];
}

const escapeXml = (s) => s.replace(/[<>&'"]/g, (c) => ({ '<': '&lt;', '>': '&gt;', '&': '&amp;', "'": '&apos;', '"': '&quot;' }[c]));

/** Synthesize `text` → { audio: Buffer (mp3), visemes: [[offsetMs, visemeId], ...] }. */
export function tts(text, { signal = null, timeoutMs = config.speech.ttsTimeoutMs, sdk: sdkOverride = sdk } = {}) {
    return new Promise((resolve, reject) => {
        let synth;
        let timer;
        let settled = false;
        let closed = false;
        const close = () => {
            if (closed || !synth) return;
            closed = true;
            try { synth.close(); } catch { /* SDK close is best effort */ }
        };
        const finish = (error, value) => {
            if (settled) return;
            settled = true;
            if (timer) clearTimeout(timer);
            signal?.removeEventListener('abort', onAbort);
            close();
            if (error) reject(error); else resolve(value);
        };
        const onAbort = () => {
            if (settled) return;
            finish(new Error('TTS aborted'));
        };
        if (signal?.aborted) return onAbort();
        signal?.addEventListener('abort', onAbort, { once: true });
        try {
            const cfg = sdkOverride.SpeechConfig.fromSubscription(config.speech.key, config.speech.region);
            if (settled) return;
            cfg.speechSynthesisOutputFormat = sdkOverride.SpeechSynthesisOutputFormat.Audio24Khz48KBitRateMonoMp3;
            synth = new sdkOverride.SpeechSynthesizer(cfg, null);
            if (settled) {
                close();
                return;
            }
            const visemes = [];
            synth.visemeReceived = (_s, e) => { if (!settled) visemes.push([Math.round(e.audioOffset / 10000), e.visemeId]); };
            const ssml = `<speak version="1.0" xmlns="http://www.w3.org/2001/10/synthesis" xml:lang="pt-PT"><voice name="${config.speech.voice}"><prosody rate="+4%">${escapeXml(text)}</prosody></voice></speak>`;
            const requestedDeadline = Number.isFinite(timeoutMs) && timeoutMs > 0 ? timeoutMs : config.speech.ttsTimeoutMs;
            const deadline = Math.min(requestedDeadline, 2_147_483_647);
            timer = setTimeout(() => finish(new Error('TTS timeout')), deadline);
            synth.speakSsmlAsync(ssml, (result) => {
                if (settled) return;
                try {
                    if (result?.reason === sdkOverride.ResultReason.SynthesizingAudioCompleted) {
                        finish(null, { audio: Buffer.from(result.audioData), visemes });
                    } else {
                        finish(new Error('TTS failed'));
                    }
                } catch {
                    finish(new Error('TTS failed'));
                }
            }, () => {
                if (settled) return;
                finish(new Error('TTS error'));
            });
        } catch {
            finish(new Error('TTS error'));
        }
    });
}

/**
 * Continuous pt-PT recognition over a push stream of 16 kHz mono S16LE (Recall's audio_mixed_raw).
 * onFinal({ text, offsetSec, durationSec }) fires per finalized phrase; onPartial(same shape) per interim hypothesis.
 */
export function createRecognizer({ onFinal, onPartial = null, onError, language = config.speech.sttLanguage }) {
    const format = sdk.AudioStreamFormat.getWaveFormatPCM(16000, 16, 1);
    const stream = sdk.AudioInputStream.createPushStream(format);
    const cfg = configureRecognition(sdk, { ...config.speech, language });
    const rec = new sdk.SpeechRecognizer(cfg, sdk.AudioConfig.fromStreamInput(stream));
    addRecognitionPhrases(sdk, rec);
    rec.recognized = (_s, e) => {
        if (e.result.reason === sdk.ResultReason.RecognizedSpeech && e.result.text) {
            onFinal({ text: e.result.text, offsetSec: e.result.offset / 1e7, durationSec: e.result.duration / 1e7 });
        }
    };
    // LF-100584: partial hypotheses only say "someone is speaking now" (turn-taking, barge-in); never transcribed.
    // LF-101019: the same partials let Meeting spot «Mida, …» before the phrase is final (flag).
    rec.recognizing = (_s, e) => {
        if (onPartial && e.result?.text) onPartial({ text: e.result.text, offsetSec: e.result.offset / 1e7, durationSec: e.result.duration / 1e7 });
    };
    rec.canceled = () => onError?.(new Error('STT canceled'));
    rec.startContinuousRecognitionAsync(() => {}, () => onError?.(new Error('STT start failed')));
    return {
        push: (buf) => stream.write(buf.buffer.slice(buf.byteOffset, buf.byteOffset + buf.byteLength)),
        close: () => {
            try { stream.close(); } catch { /* already closed */ }
            rec.stopContinuousRecognitionAsync(() => rec.close(), () => rec.close());
        },
    };
}
