// LF-100390 — Azure Voice Live engine: one realtime speech-to-speech session per call
// (server VAD, pt-PT transcription, Azure pt-PT voice). The model never sees platform data
// directly: it has three tools, and the server enforces them —
//   verificar_codigo(codigo)      the spoken PIN; until it matches, no platform turn runs;
//   perguntar_plataforma(pergunta) one read-only Mida turn through the doorway (same as cascade);
//   terminar_chamada()             goodbye + hang up.
// BUILT, NOT VERIFIED against a live Voice Live resource (none provisioned yet, EU quota pending).
import { pinMatches, toSpeech } from '../spoken.js';

export const TOOLS = [
    {
        type: 'function', name: 'verificar_codigo',
        description: 'Verifica o código de acesso que a pessoa disse. Chame sempre antes de qualquer outra ferramenta.',
        parameters: { type: 'object', properties: { codigo: { type: 'string', description: 'Os algarismos que a pessoa disse.' } }, required: ['codigo'] },
    },
    {
        type: 'function', name: 'perguntar_plataforma',
        description: 'Faz uma pergunta à plataforma da L&F em nome da pessoa (só consulta: processos, clientes, leads, agenda). Use para qualquer dado.',
        parameters: { type: 'object', properties: { pergunta: { type: 'string', description: 'A pergunta da pessoa, completa, em português.' } }, required: ['pergunta'] },
    },
    {
        type: 'function', name: 'terminar_chamada',
        description: 'Termina a chamada quando a pessoa se despede.',
        parameters: { type: 'object', properties: {} },
    },
];

export function instructions(cfg) {
    return [
        'É a Mida, a assistente virtual da L&F, ao telefone, em português de Portugal (trate a pessoa por «você»).',
        `Comece sempre por dizer exatamente: «${cfg.greeting} Para continuar, diga o seu código de acesso.»`,
        'Quando a pessoa disser o código, chame verificar_codigo. Antes de o código estar verificado não responda a mais nada.',
        'Depois, para qualquer dado da plataforma chame perguntar_plataforma com a pergunta completa; nunca invente dados.',
        'Respostas faladas: no máximo 3 frases curtas, sem listas. Só pode consultar; ações fazem-se na plataforma.',
        'Se a pessoa se despedir, chame terminar_chamada.',
    ].join(' ');
}

export class VoiceLiveCall {
    /** ctx: as CascadeCall, plus openSocket(url, headers) → WebSocket-like {send, close, on(event, fn)}. */
    constructor(ctx) {
        this.ctx = ctx;
        this.verified = false;
        this.pinTries = 0;
        this.ended = false;
        this.timers = new Set();
        this.ws = null;
        this.ready = false;
        this.buffer = [];
        this.speechStoppedAt = null;
        this.firstAudioSeen = false;
    }

    timer(fn, ms) {
        const t = this.ctx.setTimer(() => { this.timers.delete(t); fn(); }, ms);
        this.timers.add(t);
        return t;
    }

    send(obj) {
        if (this.ws && this.ready) this.ws.send(JSON.stringify(obj));
    }

    start() {
        const v = this.ctx.cfg.voiceLive;
        const url = `${v.endpoint.replace(/^http/, 'ws')}/voice-live/realtime?api-version=${encodeURIComponent(v.apiVersion)}&model=${encodeURIComponent(v.model)}`;
        this.ws = this.ctx.openSocket(url, { 'api-key': v.key });
        this.ws.on('open', () => {
            this.ready = true;
            this.send({
                type: 'session.update',
                session: {
                    instructions: instructions(this.ctx.cfg),
                    modalities: ['text', 'audio'],
                    input_audio_sampling_rate: 24000,
                    turn_detection: { type: 'azure_semantic_vad', silence_duration_ms: 500 },
                    input_audio_noise_reduction: { type: 'azure_deep_noise_suppression' },
                    input_audio_transcription: { model: 'azure-speech', language: 'pt-PT' },
                    voice: { name: v.voice, type: 'azure-standard' },
                    tools: TOOLS,
                    tool_choice: 'auto',
                },
            });
            this.send({ type: 'response.create' });
            for (const b of this.buffer.splice(0)) this.audio(b);
        });
        this.ws.on('message', (data) => this.onEvent(data));
        this.ws.on('error', (e) => this.ctx.log(`voicelive socket: ${e?.message || e}`));
        this.ws.on('close', () => { if (!this.ended) this.finishNow('voicelive_closed'); });
        const budget = this.ctx.budgetSeconds;
        this.timer(() => this.finishNow('limit'), budget * 1000);
        this.lastActivity = this.ctx.now();
        this.silenceCheck();
    }

    // t43 a2 LOW-5: a silent line ends like in the cascade (no speech either way for N seconds).
    silenceCheck() {
        const limitMs = this.ctx.cfg.silenceHangupSeconds * 1000;
        this.timer(() => {
            if (this.ended) return;
            if (!this.ctx.player.speaking && this.ctx.now() - this.lastActivity >= limitMs) {
                this.finishNow('silence');
                return;
            }
            this.silenceCheck();
        }, Math.min(5000, limitMs));
    }

    audio(pcm) {
        if (this.ended || !pcm.length) return;
        if (!this.ready) {
            if (this.buffer.length < 50) this.buffer.push(pcm); // ≈1 s while the session opens
            return;
        }
        this.send({ type: 'input_audio_buffer.append', audio: pcm.toString('base64') });
    }

    async onEvent(data) {
        let ev;
        try { ev = JSON.parse(String(data)); } catch { return; }
        switch (ev.type) {
            case 'input_audio_buffer.speech_started':
                this.lastActivity = this.ctx.now();
                // Barge-in: the caller talks over Mida.
                if (this.ctx.player.speaking) {
                    this.ctx.player.stop();
                    this.send({ type: 'response.cancel' });
                    this.ctx.metric({ kind: 'barge_in' });
                }
                break;
            case 'input_audio_buffer.speech_stopped':
                this.speechStoppedAt = this.ctx.now();
                this.lastActivity = this.speechStoppedAt;
                this.firstAudioSeen = false;
                break;
            case 'response.audio.delta':
                this.lastActivity = this.ctx.now();
                if (typeof ev.delta === 'string' && !this.ended) {
                    const first = !this.firstAudioSeen && this.speechStoppedAt !== null;
                    this.firstAudioSeen = true;
                    const stoppedAt = this.speechStoppedAt;
                    this.ctx.player.play(Buffer.from(ev.delta, 'base64'), {
                        onFirstAudio: first ? () => this.ctx.metric({ kind: 'turn', first_audio_ms: this.ctx.now() - stoppedAt }) : null,
                    });
                }
                break;
            case 'response.function_call_arguments.done':
                await this.tool(ev.call_id, ev.name, ev.arguments);
                break;
            case 'error':
                this.ctx.log(`voicelive error: ${String(ev.error?.code ?? ev.error?.message ?? 'unknown').slice(0, 120)}`);
                break;
            default:
                break;
        }
    }

    async tool(callId, name, rawArgs) {
        let args = {};
        try { args = JSON.parse(rawArgs || '{}'); } catch { /* empty args */ }
        let output;
        // Once the call is ending (PIN refused, goodbye) no tool runs any more (t44 a1 LOW-1).
        if (this.ending || this.ended) return;
        if (name === 'verificar_codigo') {
            if (this.verified) {
                output = { ok: true };
            } else if (pinMatches(String(args.codigo ?? ''), this.ctx.pin)) {
                this.verified = true;
                output = { ok: true };
                this.ctx.metric({ kind: 'pin', ok: true });
            } else {
                this.pinTries++;
                this.ctx.metric({ kind: 'pin', ok: false });
                const locked = this.ctx.guard.pinFailed(this.ctx.number);
                if (locked || this.pinTries >= this.ctx.cfg.pinTries) {
                    this.ending = true;
                    output = { ok: false, instrucao: 'Diga que o código não está certo e que vai terminar a chamada.' };
                    this.timer(() => this.finishNow('pin'), 6000);
                } else {
                    output = { ok: false, instrucao: 'Peça para repetir o código, algarismo a algarismo.' };
                }
            }
        } else if (name === 'perguntar_plataforma') {
            if (!this.verified) {
                output = { erro: 'O código de acesso ainda não foi verificado. Peça o código primeiro.' };
            } else {
                const t0 = this.ctx.now();
                try {
                    const { reply } = await this.ctx.platform.turn({ account: this.ctx.number, text: String(args.pergunta ?? '').slice(0, 2000), callId: this.ctx.callId });
                    output = { resposta: toSpeech(reply) };
                    this.ctx.metric({ kind: 'platform', platform_ms: this.ctx.now() - t0 });
                } catch (e) {
                    output = { erro: 'A plataforma não respondeu. Peça desculpa e sugira tentar de novo.' };
                    this.ctx.metric({ kind: 'platform', error: String(e?.message || e).slice(0, 120) });
                }
            }
        } else if (name === 'terminar_chamada') {
            this.ending = true;
            output = { ok: true, instrucao: 'Despeça-se numa frase curta.' };
            this.timer(() => this.finishNow('goodbye'), 4000);
        } else {
            output = { erro: 'ferramenta desconhecida' };
        }
        if (this.ended) return;
        this.send({ type: 'conversation.item.create', item: { type: 'function_call_output', call_id: callId, output: JSON.stringify(output) } });
        this.send({ type: 'response.create' });
    }

    finishNow(reason) {
        if (this.ended) return;
        this.ended = true;
        this.ctx.metric({ kind: 'end', reason });
        this.close();
        this.ctx.hangUp();
    }

    close() {
        this.ended = true;
        for (const t of this.timers) this.ctx.clearTimer(t);
        this.timers.clear();
        try { this.ws?.close(); } catch { /* best effort */ }
    }
}
