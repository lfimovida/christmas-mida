// LF-100390 — the few Azure Communication Services Call Automation calls the worker needs,
// over plain REST with ACS's HMAC-SHA256 access-key signature (no SDK dependency).
// Docs: «Sign an HTTP request» (ACS) and the Call Automation REST reference.
import crypto from 'node:crypto';

/** The ACS HMAC headers for one request. Exported for the test vector. */
export function signRequest({ method, url, body = '', key, date = new Date().toUTCString() }) {
    const u = new URL(url);
    const contentHash = crypto.createHash('sha256').update(body, 'utf8').digest('base64');
    const pathAndQuery = `${u.pathname}${u.search}`;
    const stringToSign = `${method.toUpperCase()}\n${pathAndQuery}\n${date};${u.host};${contentHash}`;
    const signature = crypto.createHmac('sha256', Buffer.from(key, 'base64')).update(stringToSign, 'utf8').digest('base64');
    return {
        'x-ms-date': date,
        'x-ms-content-sha256': contentHash,
        Authorization: `HMAC-SHA256 SignedHeaders=x-ms-date;host;x-ms-content-sha256&Signature=${signature}`,
    };
}

export function createAcsClient({ endpoint, key, apiVersion, fetchImpl = fetch, timeoutMs = 15000 }) {
    async function call(method, path, payload) {
        const url = `${endpoint}${path}${path.includes('?') ? '&' : '?'}api-version=${encodeURIComponent(apiVersion)}`;
        const body = payload === undefined ? '' : JSON.stringify(payload);
        const headers = { ...signRequest({ method, url, body, key }), 'content-type': 'application/json' };
        const res = await fetchImpl(url, { method, headers, body: payload === undefined ? undefined : body, signal: AbortSignal.timeout(timeoutMs) });
        const text = await res.text();
        if (!res.ok) {
            // Never the body: ACS errors can echo the incoming call context.
            throw new Error(`ACS ${method} ${path.split('?')[0]} → HTTP ${res.status}`);
        }
        return text ? JSON.parse(text) : {};
    }

    return {
        /** Answer with bidirectional media streaming to our WebSocket; returns { callConnectionId }. */
        answer({ incomingCallContext, callbackUri, transportUrl, sampleRate }) {
            return call('POST', '/calling/callConnections:answer', {
                incomingCallContext,
                callbackUri,
                mediaStreamingOptions: {
                    transportUrl,
                    transportType: 'websocket',
                    contentType: 'audio',
                    audioChannelType: 'mixed',
                    startMediaStreaming: true,
                    enableBidirectional: true,
                    audioFormat: sampleRate === 24000 ? 'pcm24KMono' : 'pcm16KMono',
                },
            });
        },
        /** Refuse without answering: no audio of the caller is ever processed. */
        reject({ incomingCallContext, reason = 'forbidden' }) {
            return call('POST', '/calling/callConnections:reject', { incomingCallContext, callRejectReason: reason });
        },
        /** Hang up for everyone (a 1:1 PSTN call ends). */
        hangUp(callConnectionId) {
            return call('POST', `/calling/callConnections/${encodeURIComponent(callConnectionId)}:terminate`, {});
        },
    };
}

/**
 * Event Grid delivers an array of events. Returns
 *  { validationCode } for the subscription handshake, or
 *  { incoming: [{ from, to, incomingCallContext, correlationId }] }.
 * Accepts both the Event Grid schema and the CloudEvents schema.
 */
export function parseEventGrid(body) {
    const events = Array.isArray(body) ? body : body ? [body] : [];
    const incoming = [];
    for (const ev of events) {
        const type = ev?.eventType ?? ev?.type;
        if (type === 'Microsoft.EventGrid.SubscriptionValidationEvent' && typeof ev?.data?.validationCode === 'string') {
            return { validationCode: ev.data.validationCode };
        }
        if (type === 'Microsoft.Communication.IncomingCall' && typeof ev?.data?.incomingCallContext === 'string') {
            const d = ev.data;
            incoming.push({
                from: d.from?.phoneNumber?.value ?? d.from?.rawId ?? null,
                fromKind: d.from?.kind ?? null,
                to: d.to?.phoneNumber?.value ?? d.to?.rawId ?? null,
                incomingCallContext: d.incomingCallContext,
                correlationId: d.correlationId ?? null,
            });
        }
    }
    return { incoming };
}

/** Call Automation mid-call events (callback URI): [{ type, callConnectionId }]. */
export function parseCallbacks(body) {
    const events = Array.isArray(body) ? body : body ? [body] : [];
    return events.map((ev) => ({
        type: String(ev?.type ?? ev?.eventType ?? '').replace(/^Microsoft\.Communication\./, ''),
        callConnectionId: ev?.data?.callConnectionId ?? null,
    })).filter((e) => e.type);
}
