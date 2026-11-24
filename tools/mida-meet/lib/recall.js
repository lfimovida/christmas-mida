// Thin Recall.ai REST client (EU region). Recording controls checked on 2026-10-20.
import { config } from './config.js';
import { request } from './http.js';
import { requireAuthorization } from './authorization.js';
import { consumeCapturePermit } from './capture-control.js';

async function call(method, p, body, { retryCapacity = true } = {}) {
    const tries = retryCapacity ? Math.max(1, config.recall.capacityRetries) : 1;
    for (let attempt = 0; attempt < tries; attempt++) {
        const res = await request(fetch, config.recall.base + p, {
            method,
            headers: { Authorization: `Token ${config.recall.key}`, 'content-type': 'application/json', accept: 'application/json' },
            body: body ? JSON.stringify(body) : undefined,
        }, { timeoutMs: 30000, maxBytes: 16 * 1024 * 1024 });
        // 507 = no bot capacity right now; the docs ask for a retry every 30 s, up to 10 times.
        if (res.status === 507 && method === 'POST' && p === '/bot/' && attempt < tries - 1) {
            await new Promise((r) => setTimeout(r, config.recall.capacityRetryMs));
            continue;
        }
        if (!res.ok) {
            // Provider bodies may reflect keys, signed URLs or meeting content.
            const err = new Error(`Recall ${method} ${p} -> ${res.status}`);
            err.status = res.status;
            throw err;
        }
        const text = await res.text();
        let json = null;
        try { json = text ? JSON.parse(text) : null; } catch { /* non-JSON */ }
        return json;
    }
    throw new Error(`Recall: no bot capacity (507) after ${tries} attempts`);
}

const isMeet = (u) => /meet\.google\.com/i.test(u);
const isTeams = (u) => /teams\.(microsoft|live)\.com/i.test(u);

export const VARIANTS = ['web_gpu', 'web_4_core'];

export function buildRecordingConfig({ sid, generation }) {
    const legacy = config.allowUnsignedRecall && /^https?:\/\/(localhost|127\.0\.0\.1)(:\d+)?$/i.test(config.publicUrl) && !String(config.webhookSecret || '').startsWith('whsec_');
    const query = legacy ? `&token=${encodeURIComponent(config.webhookSecret)}` : '';
    const hookUrl = `${config.publicUrl}/webhook/recall?sid=${sid}&generation=${generation}${query}`;
    const wsUrl = `${config.publicUrl.replace(/^http/, 'ws')}/ws/recall?sid=${sid}&generation=${generation}${query}`;
    return {
        // Live pt-PT responses use Azure STT; Recall supplies the diarised transcript for minutes.
        transcript: { provider: { recallai_streaming: { mode: 'prioritize_accuracy', language_code: 'pt' } } },
        audio_mixed_raw: {},
        audio_mixed_mp3: {},
        // Match the existing 30-day recording policy explicitly at the provider.
        retention: { type: 'timed', hours: 720 },
        video_mixed_mp4: null,
        video_mixed_flv: null,
        video_separate_mp4: null,
        video_separate_png: null,
        video_separate_h264: null,
        realtime_endpoints: [
                { type: 'webhook', url: hookUrl, events: ['transcript.data', 'participant_events.join', 'participant_events.leave', 'participant_events.update'] },
            { type: 'websocket', url: wsUrl, events: ['audio_mixed_raw.data', 'participant_events.speech_on', 'participant_events.speech_off', 'participant_events.join'] },
        ],
    };
}

export function buildCreateBotPayload({ meetingUrl, sid, avatarUrl, gpu, joinAt, generation = null }) {
    const variant = gpu ? 'web_gpu' : 'web_4_core';
    const payload = {
        meeting_url: meetingUrl,
        bot_name: config.botName,
        // Explicit null is essential: omitting this field enables Recall defaults.
        recording_config: null,
        output_media: { camera: { kind: 'webpage', config: { url: avatarUrl } } },
        variant: { zoom: variant, google_meet: variant, microsoft_teams: variant, webex: variant },
        chat: { on_bot_join: { send_to: 'everyone', message: 'Olá, sou a MIDA, assistente virtual da LF Seguros. Ainda não iniciei a recolha de áudio ou vídeo.', pin: isMeet(meetingUrl) || isTeams(meetingUrl) } },
        automatic_leave: { waiting_room_timeout: 1200, noone_joined_timeout: 1200 },
        metadata: { app: 'mida-meet', sid, generation },
    };
    if (joinAt) payload.join_at = joinAt;
    return payload;
}

export const createBot = (payload, permit) => {
    if (!permit) requireAuthorization({});
    const binding = { uuid: String(payload?.metadata?.sid || '').replace(/^(.{8})(.{4})(.{4})(.{4})(.{12})$/, '$1-$2-$3-$4-$5'), generation: payload?.metadata?.generation };
    consumeCapturePermit(permit, 'join', binding);
    if (payload?.recording_config !== null) throw Object.assign(new Error('unrecorded admission required'), { status: 423 });
    return call('POST', '/bot/', payload, { retryCapacity: false });
};
export const startRecording = (id, body, permit, binding) => {
    consumeCapturePermit(permit, 'start', { ...binding, botId: id });
    if (!body || typeof body !== 'object') throw new Error('explicit recording configuration required');
    return call('POST', `/bot/${encodeURIComponent(id)}/start_recording/`, body);
};
// Safety operations never need permission to start/process content.
export const stopRecording = (id) => call('POST', `/bot/${encodeURIComponent(id)}/stop_recording/`);
export const getBot = (id) => call('GET', `/bot/${id}/`);
export const getAudioMixed = (recordingId) => call('GET', `/audio_mixed/?recording_id=${encodeURIComponent(recordingId)}`);
export const deleteBot = (id) => call('DELETE', `/bot/${id}/`);
// LF-1845: permanently deletes the bot's recording media at Recall (only for a bot no longer in a call).
export const deleteMedia = (id) => call('POST', `/bot/${encodeURIComponent(id)}/delete_media/`);
export const leaveCall = (id) => call('POST', `/bot/${id}/leave_call/`);
export const sendChat = (id, message) => call('POST', `/bot/${id}/send_chat_message/`, { to: 'everyone', message: message.slice(0, 500) });

export function lastStatus(bot) {
    const changes = bot?.status_changes || [];
    return changes.length ? changes[changes.length - 1] : null;
}

export function mediaUrls(bot, { controlled = false } = {}) {
    if (controlled && bot?.recordings?.length !== 1) return { video:null, audio:null, transcript:null, transcriptStatus:null };
    const rec = (bot?.recordings || [])[0];
    const ms = rec?.media_shortcuts || {};
    return {
        video: ms.video_mixed?.data?.download_url || null,
        audio: (controlled ? ms.audio_mixed?.format !== 'mp3' : ms.audio_mixed?.format && ms.audio_mixed.format !== 'mp3') ? null : ms.audio_mixed?.data?.download_url || null,
        transcript: ms.transcript?.data?.download_url || null,
        transcriptStatus: ms.transcript?.status?.code || null,
    };
}
