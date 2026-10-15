// Thin Recall.ai REST client (EU region). Schema checked against docs.recall.ai on 2026-10-07.
import { config } from './config.js';
import { request } from './http.js';
import { requireAuthorization } from './authorization.js';

async function call(method, p, body) {
    const tries = Math.max(1, config.recall.capacityRetries);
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
        const text = await res.text();
        let json = null;
        try { json = text ? JSON.parse(text) : null; } catch { /* non-JSON */ }
        if (!res.ok) {
            const err = new Error(`Recall ${method} ${p} -> ${res.status}: ${text.slice(0, 600)}`);
            err.status = res.status;
            err.body = json ?? text;
            throw err;
        }
        return json;
    }
    throw new Error(`Recall: no bot capacity (507) after ${tries} attempts`);
}

const isMeet = (u) => /meet\.google\.com/i.test(u);
const isTeams = (u) => /teams\.(microsoft|live)\.com/i.test(u);

export const VARIANTS = ['web_gpu', 'web_4_core'];

export function buildCreateBotPayload({ meetingUrl, sid, avatarUrl, gpu, joinAt, generation = null }) {
    const variant = gpu ? 'web_gpu' : 'web_4_core';
    const legacy = config.allowUnsignedRecall && /^https?:\/\/(localhost|127\.0\.0\.1)(:\d+)?$/i.test(config.publicUrl) && !String(config.webhookSecret || '').startsWith('whsec_');
    const query = legacy ? `&token=${encodeURIComponent(config.webhookSecret)}` : '';
    const hookUrl = `${config.publicUrl}/webhook/recall?sid=${sid}&generation=${generation}${query}`;
    const wsUrl = `${config.publicUrl.replace(/^http/, 'ws')}/ws/recall?sid=${sid}&generation=${generation}${query}`;
    const payload = {
        meeting_url: meetingUrl,
        bot_name: config.botName,
        recording_config: {
            // Recall's own low-latency mode is English-only, so the live pt-PT transcript (wake word,
            // answers) comes from Azure STT on the raw mixed audio; this provider gives the more
            // accurate, diarised pt transcript for the minutes (arrives 3-10 min late).
            transcript: { provider: { recallai_streaming: { mode: 'prioritize_accuracy', language_code: 'pt' } } },
            audio_mixed_raw: {},
            realtime_endpoints: [
                { type: 'webhook', url: hookUrl, events: ['transcript.data', 'participant_events.join', 'participant_events.leave', 'participant_events.chat_message'] },
                { type: 'websocket', url: wsUrl, events: ['audio_mixed_raw.data', 'participant_events.speech_on', 'participant_events.speech_off', 'participant_events.join'] },
            ],
        },
        output_media: { camera: { kind: 'webpage', config: { url: avatarUrl } } },
        variant: { zoom: variant, google_meet: variant, microsoft_teams: variant, webex: variant },
        chat: { on_bot_join: { send_to: 'everyone', message: config.greeting, pin: isMeet(meetingUrl) || isTeams(meetingUrl) } },
        automatic_leave: { waiting_room_timeout: 1200, noone_joined_timeout: 1200 },
        metadata: { app: 'mida-meet', sid, generation },
    };
    if (joinAt) payload.join_at = joinAt;
    return payload;
}

export const createBot = (payload) => {
    // No payload, secret or environment switch can authorize the real transport.
    requireAuthorization({});
};
export const getBot = (id) => call('GET', `/bot/${id}/`);
export const deleteBot = (id) => call('DELETE', `/bot/${id}/`);
export const leaveCall = (id) => call('POST', `/bot/${id}/leave_call/`);
export const sendChat = (id, message) => call('POST', `/bot/${id}/send_chat_message/`, { to: 'everyone', message: message.slice(0, 500) });

export function lastStatus(bot) {
    const changes = bot?.status_changes || [];
    return changes.length ? changes[changes.length - 1] : null;
}

export function mediaUrls(bot) {
    const rec = (bot?.recordings || [])[0];
    const ms = rec?.media_shortcuts || {};
    return {
        video: ms.video_mixed?.data?.download_url || null,
        transcript: ms.transcript?.data?.download_url || null,
        transcriptStatus: ms.transcript?.status?.code || null,
    };
}
