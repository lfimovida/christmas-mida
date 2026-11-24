// Azure OpenAI (chat + embeddings) and Azure Speech (TTS with visemes, continuous pt-PT STT).
// Keys never leave the server: the avatar page receives finished audio + viseme timings.
import sdk from 'microsoft-cognitiveservices-speech-sdk';
import { config } from './config.js';
import { request } from './http.js';
import { configureRecognition, addRecognitionPhrases } from './speech-profile.js';

// LF-101133: a provider failure is a timeout/no connection, 401/403, 408, 429 or 5xx. 401/403
// count because a rotated or revoked Azure key is exactly what the second provider covers (the
// 18/11 outage was a 401 after a key rotation). Any other 4xx (bad request, wrong deployment) or
// an unreadable answer is not: the second provider would not fix it.
export function isProviderFailure(error) {
    if (error instanceof SyntaxError) return false;
    // Our own egress policy refused the Azure URL: a configuration error, not a provider failure.
    if (error?.message === 'destination not allowed') return false;
    const status = error?.status;
    if (typeof status !== 'number') return true;
    return status === 401 || status === 403 || status === 408 || status === 429 || status >= 500;
}

export function chatFallbackConfigured() {
    const f = config.chatFallback;
    return Boolean(f.baseUrl && f.key && f.model);
}

function parseAnswer(out, json) {
    const text = out.choices?.[0]?.message?.content ?? '';
    return json ? JSON.parse(text || '{}') : text.trim();
}

async function azureChat(body, { json, onUsage, operation }) {
    const a = config.azure;
    const url = `${a.endpoint}/openai/deployments/${a.deployment}/chat/completions?api-version=${a.apiVersion}`;
    const res = await request(fetch, url, { method: 'POST', headers: { 'api-key': a.key, 'content-type': 'application/json' }, body: JSON.stringify(body) }, { timeoutMs: a.chatTimeoutMs, maxBytes: 4 * 1024 * 1024 });
    if (!res.ok) throw Object.assign(new Error(`Azure chat ${res.status}`), { status: res.status });
    const out = await res.json();
    if (onUsage && typeof out.usage?.total_tokens === 'number') onUsage(out.usage.total_tokens, { operation, input_tokens: out.usage.prompt_tokens, output_tokens: out.usage.completion_tokens, total_tokens: out.usage.total_tokens, provider: 'azure_openai', service: 'chat', model: out.model, deployment: a.deployment, unit: 'token' });
    return parseAnswer(out, json);
}

// Any OpenAI-compatible /chat/completions host (Mistral: https://api.mistral.ai/v1).
async function fallbackChat(body, { json, onUsage, operation }) {
    const f = config.chatFallback;
    const res = await request(fetch, `${f.baseUrl}/chat/completions`, { method: 'POST', headers: { authorization: `Bearer ${f.key}`, 'content-type': 'application/json' }, body: JSON.stringify({ ...body, model: f.model }) }, { timeoutMs: f.timeoutMs, maxBytes: 4 * 1024 * 1024 });
    if (!res.ok) throw Object.assign(new Error(`Fallback chat ${res.status}`), { status: res.status });
    const out = await res.json();
    if (onUsage && typeof out.usage?.total_tokens === 'number') onUsage(out.usage.total_tokens, { operation, input_tokens: out.usage.prompt_tokens, output_tokens: out.usage.completion_tokens, total_tokens: out.usage.total_tokens, provider: f.provider, service: 'chat', model: out.model ?? f.model, deployment: f.model, unit: 'token' });
    return parseAnswer(out, json);
}

// onUsage(tokens) receives the provider's own usage.total_tokens for each call (counted per meeting for costs).
// Azure first; the second provider (MIDA_CHAT_FALLBACK_*) only after a provider failure, and only when configured.
export async function chat(messages, { json = false, maxTokens = 400, temperature = 0.4, onUsage = null, operation = 'answer' } = {}) {
    const body = { messages, max_tokens: maxTokens, temperature };
    if (json) body.response_format = { type: 'json_object' };
    try {
        return await azureChat(body, { json, onUsage, operation });
    } catch (error) {
        if (!chatFallbackConfigured() || !isProviderFailure(error)) throw error;
        console.warn(JSON.stringify({ event: 'mida-meet chat falling back', operation, from: 'azure_openai', to: config.chatFallback.provider, status: error.status ?? null, error: error.status ? undefined : error.name }));
        return fallbackChat(body, { json, onUsage, operation });
    }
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
