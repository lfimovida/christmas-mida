import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { mediaHostObservations } from '../lib/media-host-evidence.js';

const secret='synthetic-signed-query-must-not-appear';
const audio=(host='audio.synthetic.test',format='mp3')=>({format,data:{download_url:`https://${host}/private/object.mp3?signature=${secret}`}});
const transcript=(host='text.synthetic.test')=>({data:{download_url:`https://${host}/private/transcript?signature=${secret}`}});
test('bot observations include only MP3/transcript hosts and never content, paths, signatures or configuration',()=>{
    const source=JSON.stringify({meeting_url:'https://zoom.us/j/private',participants:[{email:'private@synthetic.test'}],recordings:[{media_shortcuts:{
        audio_mixed:audio(),transcript:transcript(),video_mixed:{data:{download_url:'https://video.synthetic.test/private'}},
        participant_events:{data:{download_url:'https://events.synthetic.test/private'}},}}]});
    const result=mediaHostObservations(source,'bot'),text=JSON.stringify(result);
    assert.deepEqual(result.observations.map(row=>row.hostname),['audio.synthetic.test','text.synthetic.test']);
    for(const value of [secret,'private@synthetic.test','zoom.us','video.synthetic.test','events.synthetic.test','/private/','MIDA_MEET_MEDIA_HOSTS'])assert.ok(!text.includes(value));
    assert.equal(result.approval,'REQUIRED');assert.equal(result.region,'NOT_VERIFIED');assert.equal(result.networkAccess,false);
});
test('recording and dedicated artifact/list metadata work without assuming a common host or approving raw audio',()=>{
    const record={media_shortcuts:{audio_mixed:audio(),transcript:transcript('audio.synthetic.test')}};
    assert.equal(mediaHostObservations(JSON.stringify(record),'recording').observations.length,2);
    const result=mediaHostObservations(JSON.stringify({results:[audio(),audio(),audio('raw.synthetic.test','raw'),audio('other.synthetic.test')]}),'audio_mixed');
    assert.equal(result.observations.length,2);assert.equal(result.ignoredRawAudio,1);
    assert.equal(result.observations[0].fields.length,2);
    assert.equal(mediaHostObservations(JSON.stringify(transcript()),'transcript').observations[0].purpose,'transcript');
});
test('ambiguous audio format stays unverified; missing output does not fabricate a host',()=>{
    const ambiguous=audio();delete ambiguous.format;
    const result=mediaHostObservations(JSON.stringify(ambiguous),'audio_mixed');
    assert.equal(result.observations[0].purpose,'audio_format_unverified');
    assert.equal(result.issues[0].reason,'MP3_FORMAT_NOT_CONFIRMED');
    assert.equal(mediaHostObservations('{"recordings":[]}','bot').observations.length,0);
});
test('insecure URLs are rejected without echoing the URL or parser errors',()=>{
    for(const url of ['http://media.synthetic.test/file','https://user:password@media.synthetic.test/file','https://media.synthetic.test:444/file',
        'https://media.synthetic.test/file#fragment','https://127.0.0.1/file','https://[::ffff:127.0.0.1]/file',
        'https://metadata.internal/file','https://localhost/file','https://*.synthetic.test/file',`not-a-url-${secret}`]){
        const result=mediaHostObservations(JSON.stringify({data:{download_url:url}}),'transcript');
        assert.equal(result.observations.length,0);assert.equal(result.issues.length,1);
        assert.ok(!JSON.stringify(result).includes(secret));assert.ok(!JSON.stringify(result).includes(url));
    }
});
test('CLI sanitizes valid and corrupt inputs with no raw file content in output',()=>{
    const dir=fs.mkdtempSync(path.join(os.tmpdir(),'mida-media-hosts-'));
    const file=path.join(dir,'metadata.json');
    try{
        for(const [source,status]of [[JSON.stringify(transcript()),0],[`{"signed-secret":"${secret}`,1]]){
            fs.writeFileSync(file,source);
            const result=spawnSync(process.execPath,['--import','./test-support/offline-guard.mjs','scripts/inspect-media-hosts.mjs','--kind','transcript','--input',file],
                {encoding:'utf8',windowsHide:true,timeout:5000});
            assert.equal(result.status,status);assert.ok(!(result.stdout+result.stderr).includes(secret));
        }
    }finally{if(fs.existsSync(file))fs.unlinkSync(file);fs.rmdirSync(dir);}
});
