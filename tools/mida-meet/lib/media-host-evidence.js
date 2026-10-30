// Offline observations only. This module cannot approve or configure a host.
// Never log download URLs: they carry file access credentials in their query.
import crypto from 'node:crypto';
import net from 'node:net';
import { mediaUrlAllowed } from './http.js';

const kinds = new Set(['bot','recording','audio_mixed','transcript']);
const dnsName = name => name.length <= 253 && name.includes('.') && name.split('.').every(label =>
    /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/.test(label));

export function mediaHostObservations(source, kind) {
    if (typeof source !== 'string' || Buffer.byteLength(source) > 4*1024*1024 || !kinds.has(kind)) throw Error('INVALID_METADATA');
    let payload;
    try { payload=JSON.parse(source); } catch { throw Error('INVALID_METADATA'); }
    if (!payload || typeof payload !== 'object' || Array.isArray(payload)) throw Error('INVALID_METADATA');
    const report = { schema:'mida-media-host-observations', version:1, kind,
        inputSha256:crypto.createHash('sha256').update(source).digest('hex'),
        authority:'UNVERIFIED_INPUT', region:'NOT_VERIFIED', approval:'REQUIRED', networkAccess:false,
        observations:[], issues:[], ignoredRawAudio:0, dns:'NOT_TESTED', tls:'NOT_TESTED', redirects:'NOT_TESTED' };
    const seen = new Map();
    function observe(value,purpose,field) {
        if(value == null || value === '') { report.issues.push({field,reason:'URL_MISSING'});return; }
        if(typeof value !== 'string') { report.issues.push({field,reason:'URL_INVALID'});return; }
        let url;
        try { url=new URL(value); } catch { report.issues.push({field,reason:'URL_INVALID'});return; }
        const host=url.hostname.toLowerCase();
        if(!mediaUrlAllowed(value) || net.isIP(host.replace(/^\[|\]$/g,'')) || !dnsName(host)) {
            report.issues.push({field,reason:'URL_POLICY_REJECTED'});return;
        }
        const key=`${purpose}:${host}`;
        if(!seen.has(key)) {
            const row={purpose,hostname:host,fields:[]};seen.set(key,row);report.observations.push(row);
        }
        seen.get(key).fields.push(field);
    }
    function audio(artifact,field) {
        if(!artifact || typeof artifact !== 'object') { report.issues.push({field,reason:'AUDIO_MISSING'});return; }
        if(artifact.format==='raw') { report.ignoredRawAudio++;return; }
        const purpose=artifact.format==='mp3'?'audio_mp3':'audio_format_unverified';
        if(purpose!=='audio_mp3')report.issues.push({field,reason:'MP3_FORMAT_NOT_CONFIRMED'});
        observe(artifact.data?.download_url,purpose,`${field}.data.download_url`);
    }
    function recording(item,field) {
        const ms=item?.media_shortcuts;
        if(!ms || typeof ms !== 'object') { report.issues.push({field,reason:'MEDIA_SHORTCUTS_MISSING'});return; }
        audio(ms.audio_mixed,`${field}.media_shortcuts.audio_mixed`);
        observe(ms.transcript?.data?.download_url,'transcript',`${field}.media_shortcuts.transcript.data.download_url`);
        // No video, raw audio, participant events, chat, thumbnails, telemetry,
        // provider_data_download_url or arbitrary recursive URL discovery.
    }
    if(kind==='bot') {
        if(!Array.isArray(payload.recordings))throw Error('INVALID_METADATA');
        payload.recordings.forEach((item,index)=>recording(item,`recordings[${index}]`));
    }else if(kind==='recording')recording(payload,'recording');
    else {
        const items=Array.isArray(payload.results)?payload.results:[payload];
        items.forEach((item,index)=>{
            const field=Array.isArray(payload.results)?`results[${index}]`:'artifact';
            if(kind==='audio_mixed')audio(item,field);
            else observe(item?.data?.download_url,'transcript',`${field}.data.download_url`);
        });
    }
    report.observations.sort((a,b)=>`${a.purpose}:${a.hostname}`.localeCompare(`${b.purpose}:${b.hostname}`));
    return report;
}
