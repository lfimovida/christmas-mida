import test from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import {signDecision,readDecision,validateDecision} from '../lib/local-pilot-authority.js';
import {CaptureControl} from '../lib/capture-control.js';
import {mediaUrls} from '../lib/recall.js';

const hash=s=>crypto.createHash('sha256').update(s).digest('hex');
const uuid=crypto.randomUUID(),generation=crypto.randomUUID(),now=Date.now();
const meta={uuid,generation,platform:'zoom',sid:uuid.replaceAll('-',''),meetingUrl:'https://zoom.us/j/000000000',botId:'synthetic-bot'};
const ctx={operation:'capture',uuid,generation,botId:meta.botId};
const decision=()=>({schema:'lf-local-pilot-authority-v1',uuid,generation,botId:meta.botId,meetingUrlHash:hash(meta.meetingUrl),
    operatorSid:'S-1-5-21-synthetic',approvalReference:'synthetic LF approval',authorityId:'synthetic-authority',
    procedure:'host-assisted-locked-solo-v1',externalCallsApproved:true,syntheticContentOnly:true,informationReady:true,
    issuedAt:new Date(now-1000).toISOString(),expiresAt:new Date(now+10*60*1000).toISOString(),captureSeconds:120,
    hostEvidence:{authenticatedZoomAccount:true,onlyHostAndMida:true,meetingLocked:true,noticeAndConsentConfirmed:true,
        zoomAccountHash:hash('synthetic zoom identity'),evidenceHash:hash('synthetic operator evidence'),observedAt:new Date(now).toISOString()}});
test('absent, revoked, expired or mismatched local authority stays 423',()=>{
    for(const d of [null,{...decision(),revoked:true},{...decision(),externalCallsApproved:false},
        {...decision(),generation:crypto.randomUUID()},{...decision(),meetingUrlHash:hash('other')},
        {...decision(),expiresAt:new Date(now-1).toISOString()},{...decision(),informationReady:false}]){
        assert.throws(()=>validateDecision(d,ctx,meta,now),e=>e.status===423&&e.code==='provider_pre_capture_unverified');
    }
});
test('join approves no capture and fresh assisted evidence is required separately',()=>{
    const d=decision();delete d.hostEvidence;
    assert.equal(validateDecision(d,{...ctx,operation:'join'},meta,now).verified,true);
    assert.throws(()=>validateDecision(d,ctx,meta,now));
    for(const patch of [{meetingLocked:false},{onlyHostAndMida:false},{authenticatedZoomAccount:false},
        {observedAt:new Date(now-61000).toISOString()}]){
        const invalid=decision();Object.assign(invalid.hostEvidence,patch);assert.throws(()=>validateDecision(invalid,ctx,meta,now));
    }
    const proof=validateDecision(decision(),ctx,meta,now);
    assert.deepEqual(proof.participantIds,[]);assert.equal(proof.hostAttestation.meetingLocked,true);
});
test('creation window cannot expire an already bound unrecorded admission or authorize capture',()=>{
    const d=decision();delete d.hostEvidence;
    const later=now+6*60*1000;
    assert.throws(()=>validateDecision(d,{...ctx,operation:'join'},meta,later));
    assert.equal(validateDecision(d,{...ctx,operation:'awaiting'},meta,later).verified,true);
    assert.throws(()=>validateDecision(d,ctx,meta,later));
    assert.throws(()=>validateDecision(d,{...ctx,operation:'awaiting',botId:'foreign'},meta,later));
    assert.throws(()=>validateDecision({...d,revoked:true},{...ctx,operation:'awaiting'},meta,later));
    assert.throws(()=>validateDecision(d,{...ctx,operation:'awaiting'},meta,Date.parse(d.expiresAt)+1));
});
test('the approved five-minute pilot is bounded and does not renew the authority window',()=>{
    assert.equal(validateDecision({...decision(),captureSeconds:300},ctx,meta,now).captureSeconds,300);
    assert.throws(()=>validateDecision({...decision(),captureSeconds:301},ctx,meta,now));
    assert.throws(()=>validateDecision({...decision(),captureSeconds:300},ctx,meta,Date.parse(decision().expiresAt)+1));
});
test('authority signature rejects changed evidence, wrong keys and corrupt input',()=>{
    const dir=fs.mkdtempSync(path.join(os.tmpdir(),'mida-authority-')),file=path.join(dir,'decision.json');
    const key=crypto.randomBytes(32).toString('base64');
    try{
        const signed=signDecision(decision(),key);fs.writeFileSync(file,JSON.stringify(signed));
        assert.equal(readDecision(file,key).uuid,uuid);
        assert.equal(readDecision(file,crypto.randomBytes(32).toString('base64')),null);
        signed.payload=signed.payload.replace('"meetingLocked":true','"meetingLocked":false');
        fs.writeFileSync(file,JSON.stringify(signed));assert.equal(readDecision(file,key),null);
        fs.writeFileSync(file,'{corrupt');assert.equal(readDecision(file,key),null);
    }finally{fs.unlinkSync(file);fs.rmdirSync(dir);}
});
async function assisted(){
    const m={...meta};let starts=0;
    const c=new CaptureControl({meta:m,save:()=>{},now:()=>now,verify:async args=>validateDecision(decision(),args,m,now),
        recordingConfig:()=>({audio_mixed_mp3:{}}),provider:{startRecording:async()=>{starts++;},
            getBot:async()=>({id:m.botId,metadata:{app:'mida-meet',sid:m.sid,generation},status_changes:[{code:'in_call_not_recording'}]}),
            stopRecording:async()=>{},leaveCall:async()=>{}}});
    await c.prepareJoin();c.observe('in_call_not_recording');await c.start({generation,request_id:'synthetic-start'});c.observe('in_call_recording');
    assert.equal(starts,1);return c;
}
test('assisted pilot binds only real observed authenticated host IDs; second identity blocks',async()=>{
    const c=await assisted();
    const p={is_host:true,extra_data:{zoom:{guest:false,conf_user_id:'provider-synthetic-host'}}};
    assert.equal(c.participant('provider-session-host',p),true);
    assert.deepEqual(c.grant.participantIds,['provider-session-host']);
    assert.equal(c.participant('other-session',{...p}),false);assert.equal(c.snapshot().state,'blocked');c.dispose();
});
test('guest, unknown and non-host participants cannot qualify for the assisted pilot',async()=>{
    for(const participant of [null,{is_host:false,extra_data:{zoom:{guest:false,conf_user_id:'other'}}},
        {is_host:true,extra_data:{zoom:{guest:true,conf_user_id:'guest'}}}]){
        const c=await assisted();assert.equal(c.participant('observed',participant),false);assert.equal(c.snapshot().state,'blocked');c.dispose();
    }
});
test('normal duration stop retains only the already approved post-processing grant',async()=>{
    const c=await assisted();
    await c.stop({generation,request_id:'duration-stop',reason:'pilot_duration_limit'});
    assert.equal(c.allowLive(),false);assert.equal(c.allowProcessing(),true);c.dispose();
});
test('controlled media rejects ambiguous formats and multiple recordings',()=>{
    const recording={media_shortcuts:{audio_mixed:{data:{download_url:'https://media.synthetic.test/a'}}}};
    assert.equal(mediaUrls({recordings:[recording]},{controlled:true}).audio,null);
    recording.media_shortcuts.audio_mixed.format='mp3';
    assert.equal(mediaUrls({recordings:[recording]},{controlled:true}).audio,'https://media.synthetic.test/a');
    assert.equal(mediaUrls({recordings:[recording,recording]},{controlled:true}).audio,null);
});
