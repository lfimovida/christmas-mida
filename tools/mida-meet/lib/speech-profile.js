// Shared by live recognition and controlled file experiments. No test-script phrases here.
export const SPEECH_PROFILE = Object.freeze({
    provider: 'azure_speech', model: 'standard-continuous-provider-managed', sdkVersion: '1.51.0',
    locale: 'pt-PT', sampleRate: 16000, bitsPerSample: 16, channels: 1, segmentationSilenceMs: 700,
    profanity: 'Raw', phrases: Object.freeze(['Mida', 'Mida,', 'LF', 'L&F', 'Real Vida', 'apólice', 'Vida Habitação', 'Vida Pleno']),
});
export function configureRecognition(sdk, { key, region, language = SPEECH_PROFILE.locale }) {
    const cfg = sdk.SpeechConfig.fromSubscription(key, region);
    cfg.speechRecognitionLanguage = language;
    cfg.setProperty(sdk.PropertyId.Speech_SegmentationSilenceTimeoutMs, String(SPEECH_PROFILE.segmentationSilenceMs));
    cfg.setProfanity(sdk.ProfanityOption.Raw);
    return cfg;
}
export function addRecognitionPhrases(sdk, recognizer) {
    const grammar = sdk.PhraseListGrammar.fromRecognizer(recognizer);
    SPEECH_PROFILE.phrases.forEach(phrase => grammar.addPhrase(phrase));
}
