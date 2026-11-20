// LF-100390 — cascade engine: Azure STT pt-PT → Mida platform turn (doorway, read-only) → Azure TTS.
// The call goes: greeting → spoken PIN → open conversation. LF-101089: a client call goes
// greeting → last 4 NIF digits (checked by the platform) → open conversation (card-only, or general). Mida stops talking when the caller
// talks over her (barge-in), and the call ends on «adeus», on silence, or at the time budget.
import { toSpeech, pinMatches, spokenDigits } from '../spoken.js';

export const LINES = {
    askPin: 'Para continuar, diga o seu código de acesso.',
    pinOk: 'Obrigada. Em que posso ajudar?',
    pinRetry: 'Não percebi o código. Pode repetir, algarismo a algarismo?',
    pinFail: 'O código não está certo. Vou terminar a chamada. Até breve.',
    wait: 'Um momento, estou a ver.',
    error: 'Desculpe, não consegui obter a resposta. Pode tentar de novo?',
    bye: 'Até breve.',
    nearLimit: 'Estamos quase no limite de tempo desta chamada.',
    limit: 'Chegámos ao limite de tempo desta chamada. Até breve.',
    silence: 'Como não ouço ninguém, vou terminar a chamada. Até breve.',
    // LF-101089 — a call from a number outside the staff allowlist (a possible client).
    askNif: 'Para sua segurança, diga os últimos quatro algarismos do seu NIF.',
    nifRetry: 'Não consegui confirmar. Pode repetir os últimos quatro algarismos do NIF, um a um?',
    nifFail: 'Não consegui confirmar a sua identidade. Posso responder a perguntas gerais; sobre o seu processo, fale com o seu consultor.',
    help: 'Em que posso ajudar?',
};

const GOODBYE = /\b(adeus|até logo|até breve|desligar|terminar a chamada|pode desligar)\b/i;

/** Split a reply into sentences so the first one is spoken while the rest is synthesised. */
export function sentences(text) {
    const parts = String(text).match(/[^.!?]+[.!?]+(\s|$)|[^.!?]+$/g) ?? [];
    const out = [];
    for (const p of parts.map((s) => s.trim()).filter(Boolean)) {
        // Very short pieces («Sim.») ride with the next one: fewer TTS round trips.
        if (out.length && out[out.length - 1].length < 25) out[out.length - 1] += ` ${p}`;
        else out.push(p);
    }
    return out;
}

export class CascadeCall {
    /**
     * ctx: { cfg, callId, number, player, speech, platform, hangUp(), budgetSeconds, log(msg), metric(row),
     *        setTimer, clearTimer, now }
     */
    constructor(ctx) {
        this.ctx = ctx;
        this.state = 'greeting';
        this.pinTries = 0;
        this.busy = false;
        this.pending = [];
        this.ended = false;
        this.timers = new Set();
        this.lastHeard = ctx.now();
        this.rec = null;
        this.turnSeq = 0;
        this.barged = false;
    }

    timer(fn, ms) {
        const t = this.ctx.setTimer(() => { this.timers.delete(t); fn(); }, ms);
        this.timers.add(t);
        return t;
    }

    start() {
        const { cfg, speech } = this.ctx;
        this.rec = speech.recognizer({
            onPartial: (t) => this.onPartial(t),
            onFinal: (t) => this.onFinal(t),
            onError: (e) => this.ctx.log(`stt: ${e.message}`),
        });
        const budget = this.ctx.budgetSeconds;
        if (budget > 20) this.timer(() => this.say(LINES.nearLimit), (budget - 15) * 1000);
        this.timer(() => this.finish(LINES.limit, 'limit'), budget * 1000);
        this.silenceCheck();
        if (this.ctx.kind === 'client') {
            // LF-101089: the greeting says nothing about a process. Every client caller hears the
            // same steps, known number or not (the platform answers the check the same way).
            if (this.ctx.client?.canVerify) {
                this.state = 'nif';
                this.say(`${cfg.greeting} ${LINES.askNif}`);
            } else {
                this.state = 'open';
                this.say(`${cfg.greeting} ${LINES.help}`);
            }
            return;
        }
        this.state = 'pin';
        this.say(`${cfg.greeting} ${LINES.askPin}`);
    }

    silenceCheck() {
        const limitMs = this.ctx.cfg.silenceHangupSeconds * 1000;
        this.timer(() => {
            if (this.ended) return;
            if (!this.busy && !this.ctx.player.speaking && this.ctx.now() - this.lastHeard >= limitMs) {
                this.finish(LINES.silence, 'silence');
                return;
            }
            this.silenceCheck();
        }, Math.min(5000, limitMs));
    }

    /** Caller audio from ACS. */
    audio(pcm) {
        if (!this.ended && pcm.length) this.rec?.push(pcm);
    }

    onPartial(text) {
        this.lastHeard = this.ctx.now();
        // Barge-in: a few real characters while Mida speaks = the caller wants the floor.
        if (text.replace(/\W/g, '').length >= 3 && this.ctx.player.speaking) {
            if (this.ctx.player.stop()) {
                // t43 a2 MED-2: the WHOLE reply stops, not only the sentence that was playing.
                this.barged = true;
                this.ctx.metric({ kind: 'barge_in' });
            }
        }
    }

    onFinal(text) {
        if (this.ended) return;
        this.lastHeard = this.ctx.now();
        const heardAt = this.ctx.now();
        if (this.state === 'pin') return this.checkPin(text);
        if (this.state === 'nif') return this.checkNif(text);
        if (this.state !== 'open') return;
        if (GOODBYE.test(text)) return this.finish(LINES.bye, 'goodbye');
        this.pending.push({ text, heardAt });
        this.drain();
    }

    checkPin(text) {
        // t43 a2 LOW-3: «Olá?» over the greeting has no digits: ask again, no try spent (3 at most).
        if (spokenDigits(text) === '') {
            this.noDigits = (this.noDigits ?? 0) + 1;
            if (this.noDigits > 3) this.finish(LINES.pinFail, 'pin_no_digits');
            else this.say(LINES.askPin);
            return;
        }
        if (pinMatches(text, this.ctx.pin)) {
            this.state = 'open';
            this.ctx.metric({ kind: 'pin', ok: true });
            this.say(LINES.pinOk);
            return;
        }
        this.pinTries++;
        this.ctx.metric({ kind: 'pin', ok: false });
        const locked = this.ctx.guard.pinFailed(this.ctx.number);
        if (locked || this.pinTries >= this.ctx.cfg.pinTries) this.finish(LINES.pinFail, 'pin');
        else this.say(LINES.pinRetry);
    }

    /** LF-101089: the last 4 NIF digits go to the platform, which alone knows the holder. */
    async checkNif(text) {
        if (this.verifying) return;
        const digits = spokenDigits(text);
        if (digits === '') {
            this.noDigits = (this.noDigits ?? 0) + 1;
            if (this.noDigits > 3) return this.openGeneric();
            return this.say(LINES.askNif);
        }
        this.verifying = true;
        try {
            const v = await this.ctx.platform.verify({ account: this.ctx.number, callRef: this.ctx.client.callRef, digits });
            if (this.ended) return;
            this.ctx.metric({ kind: 'nif', ok: v.verified === true });
            if (v.verified === true) {
                this.state = 'open';
                this.say(LINES.pinOk);
            } else if (v.tries_left > 0 && !v.locked) {
                this.say(LINES.nifRetry);
            } else {
                this.openGeneric();
            }
        } catch (e) {
            this.ctx.log(`verify: ${String(e?.message || e).slice(0, 120)}`);
            if (!this.ended) this.openGeneric();
        } finally {
            this.verifying = false;
        }
    }

    /** Not verified: the call goes on with general answers only (the platform enforces it). */
    openGeneric() {
        this.state = 'open';
        this.say(LINES.nifFail);
    }

    async drain() {
        if (this.busy || this.ended || !this.pending.length) return;
        this.busy = true;
        // Phrases said while the previous turn ran go together as one question.
        const batch = this.pending.splice(0);
        this.barged = false; // a new turn: its reply may play
        const text = batch.map((b) => b.text).join(' ');
        const heardAt = batch[batch.length - 1].heardAt;
        const seq = ++this.turnSeq;
        let waited = false;
        const waitTimer = this.timer(() => { waited = true; this.say(LINES.wait); }, 2500);
        const row = { kind: 'turn', seq };
        try {
            const t0 = this.ctx.now();
            const { reply } = this.ctx.kind === 'client'
                ? await this.ctx.platform.clientTurn({ account: this.ctx.number, callRef: this.ctx.client.callRef, text })
                : await this.ctx.platform.turn({ account: this.ctx.number, text, callId: this.ctx.callId });
            row.platform_ms = this.ctx.now() - t0;
            this.ctx.clearTimer(waitTimer);
            this.timers.delete(waitTimer);
            if (this.ended) return;
            row.filler = waited;
            await this.speakReply(toSpeech(reply), () => { row.first_audio_ms = this.ctx.now() - heardAt; });
        } catch (e) {
            this.ctx.clearTimer(waitTimer);
            this.timers.delete(waitTimer);
            row.error = String(e?.message || e).slice(0, 120);
            if (!this.ended) await this.say(LINES.error);
        } finally {
            this.ctx.metric(row);
            this.busy = false;
            if (!this.ended && this.pending.length) this.drain();
        }
    }

    /** Synthesis of sentence n+1 runs while sentence n plays. */
    async speakReply(text, onFirstAudio) {
        const parts = sentences(text);
        if (!parts.length) return;
        let next = this.ctx.speech.synth(parts[0]);
        let first = true;
        for (let i = 0; i < parts.length; i++) {
            const pcm = await next;
            if (this.ended || this.pending.length || this.barged) return; // the caller already moved on
            next = i + 1 < parts.length ? this.ctx.speech.synth(parts[i + 1]) : null;
            await this.ctx.player.play(pcm, { onFirstAudio: first ? onFirstAudio : null });
            first = false;
        }
    }

    async say(text) {
        try {
            const pcm = await this.ctx.speech.synth(text);
            if (!this.ended) await this.ctx.player.play(pcm);
        } catch (e) {
            this.ctx.log(`tts: ${e.message}`);
        }
    }

    /** Say a last line, wait for it to play out, hang up. */
    async finish(line, reason) {
        if (this.ended) return;
        this.ended = true;
        this.ctx.metric({ kind: 'end', reason });
        for (const t of this.timers) this.ctx.clearTimer(t);
        this.timers.clear();
        this.ctx.player.stop();
        try {
            const pcm = await this.ctx.speech.synth(line);
            await this.ctx.player.play(pcm);
            await new Promise((r) => this.ctx.setTimer(r, Math.ceil((pcm.length / 2 / this.ctx.cfg.sampleRate) * 1000) + 300));
        } catch { /* hang up anyway */ }
        this.ctx.hangUp();
    }

    /** ACS ended the call (caller hung up) or the socket closed. */
    close() {
        this.ended = true;
        for (const t of this.timers) this.ctx.clearTimer(t);
        this.timers.clear();
        try { this.rec?.close(); } catch { /* best effort */ }
    }
}
