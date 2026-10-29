import test from 'node:test';
import assert from 'node:assert/strict';
import { buildRecordingConfig, buildCreateBotPayload, mediaUrls } from '../lib/recall.js';

test('controlled recording configuration requests raw audio and persisted MP3, never video', () => {
    const config = buildRecordingConfig({ sid: 'sid', generation: 'generation' });
    assert.deepEqual(config.audio_mixed_raw, {});
    assert.deepEqual(config.audio_mixed_mp3, {});
    for (const key of ['video_mixed_mp4', 'video_mixed_flv', 'video_separate_mp4', 'video_separate_png', 'video_separate_h264']) assert.equal(config[key], null, `${key} must explicitly disable provider output`);
    assert.equal(buildCreateBotPayload({ meetingUrl: 'https://zoom.us/j/1', sid: 'sid', avatarUrl: 'https://example.test/avatar', gpu: false }).recording_config, null);
});

test('Recall media shortcut exposes audio while preserving legacy video', () => {
    const urls = mediaUrls({ recordings: [{ media_shortcuts: {
        audio_mixed: { data: { download_url: 'https://media.test/audio.mp3' } },
        video_mixed: { data: { download_url: 'https://media.test/video.mp4' } },
    } }] });
    assert.equal(urls.audio, 'https://media.test/audio.mp3');
    assert.equal(urls.video, 'https://media.test/video.mp4');
});

test('a raw mixed audio shortcut is never mislabeled as the MP3 artifact', () => {
    assert.equal(mediaUrls({ recordings: [{ media_shortcuts: { audio_mixed: { format: 'raw', data: { download_url: 'https://media.test/raw' } } } }] }).audio, null);
});
