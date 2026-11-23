// LF-100390 — Azure Speech for the cascade engine: continuous pt-PT recognition over the
// caller's 16 kHz PCM, and TTS straight to raw 16 kHz PCM (what ACS plays, no decoding).
// Same SDK and pinned version as tools/mida-meet.
import sdk from 'microsoft-cognitiveservices-speech-sdk';

const escapeXml = (s) => s.replace(/[<>&'"]/g, (c) => ({ '<': '&lt;', '>': '&gt;', '&': '&amp;', "'": '&apos;', '"': '&quot;' }[c]));

export function createAzureSpeech({ key, region, language = 'pt-PT', voice = 'pt-PT-RaquelNeural', sampleRate = 16000 }) {
    if (sampleRate !== 16000) throw new Error('cascade speech runs at 16 kHz');

    function recognizer({ onPartial, onFinal, onError }) {
        const format = sdk.AudioStreamFormat.getWaveFormatPCM(16000, 16, 1);
        const stream = sdk.AudioInputStream.createPushStream(format);
        const cfg = sdk.SpeechConfig.fromSubscription(key, region);
        cfg.speechRecognitionLanguage = language;
        // Phone turns are short: end a phrase after 600 ms of silence (default ~1 s+) for latency.
        cfg.setProperty(sdk.PropertyId.Speech_SegmentationSilenceTimeoutMs, '600');
        const rec = new sdk.SpeechRecognizer(cfg, sdk.AudioConfig.fromStreamInput(stream));
        rec.recognizing = (_s, e) => { if (e.result?.text) onPartial?.(e.result.text); };
        rec.recognized = (_s, e) => {
            if (e.result?.reason === sdk.ResultReason.RecognizedSpeech && e.result.text) onFinal?.(e.result.text);
        };
        rec.canceled = (_s, e) => { if (e?.reason === sdk.CancellationReason.Error) onError?.(new Error('STT canceled')); };
        rec.startContinuousRecognitionAsync(() => {}, () => onError?.(new Error('STT start failed')));
        return {
            push: (buf) => stream.write(buf.buffer.slice(buf.byteOffset, buf.byteOffset + buf.byteLength)),
            close: () => {
                try { stream.close(); } catch { /* already closed */ }
                rec.stopContinuousRecognitionAsync(() => rec.close(), () => rec.close());
            },
        };
    }

    /** text → Buffer of raw 16 kHz 16-bit mono PCM. */
    function synth(text, { timeoutMs = 15000 } = {}) {
        return new Promise((resolve, reject) => {
            const cfg = sdk.SpeechConfig.fromSubscription(key, region);
            cfg.speechSynthesisOutputFormat = sdk.SpeechSynthesisOutputFormat.Raw16Khz16BitMonoPcm;
            const synth = new sdk.SpeechSynthesizer(cfg, null);
            let done = false;
            const finish = (err, pcm) => {
                if (done) return;
                done = true;
                clearTimeout(timer);
                try { synth.close(); } catch { /* best effort */ }
                if (err) reject(err); else resolve(pcm);
            };
            const timer = setTimeout(() => finish(new Error('TTS timeout')), timeoutMs);
            const ssml = `<speak version="1.0" xmlns="http://www.w3.org/2001/10/synthesis" xml:lang="${language}"><voice name="${voice}">${escapeXml(text)}</voice></speak>`;
            synth.speakSsmlAsync(ssml, (r) => {
                if (r?.reason === sdk.ResultReason.SynthesizingAudioCompleted) finish(null, Buffer.from(r.audioData));
                else finish(new Error('TTS failed'));
            }, () => finish(new Error('TTS error')));
        });
    }

    return { recognizer, synth };
}
