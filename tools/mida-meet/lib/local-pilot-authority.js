// Local Windows operator authority, not an HTTP claim or a production policy.
// No decision is issued by startup. Only a signed, separately approved decision can grant join/capture.
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { localRoot } from './local-env.js';
import { config } from './config.js';
import { mediaUrlAllowed } from './http.js';

export const pilotDecisionFile = path.join(localRoot, '.local-validation/pilot-control/decision.json');
const hash = value => crypto.createHash('sha256').update(value).digest('hex');
const uuid = value => typeof value === 'string' && /^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/.test(value);
const text = value => typeof value === 'string' && value.trim().length > 0 && value.length <= 300;
const deny = () => { throw Object.assign(Error('pilot authority evidence incomplete'), { status:423, code:'provider_pre_capture_unverified' }); };
export function signDecision(record, key) {
    if (typeof key !== 'string' || Buffer.from(key,'base64').length !== 32) throw Error('pilot authority key unavailable');
    const payload=JSON.stringify(record);
    return {payload,signature:crypto.createHmac('sha256',Buffer.from(key,'base64')).update(payload).digest('hex')};
}
export function readDecision(file, key) {
    try {
        if (fs.statSync(file).size > 128*1024) return null;
        const envelope=JSON.parse(fs.readFileSync(file,'utf8'));
        if(typeof envelope.payload!=='string' || !/^[a-f0-9]{64}$/.test(envelope.signature || ''))return null;
        const expected=signDecision(JSON.parse(envelope.payload),key);
        // Signature is over the exact serialized record, not a permissive canonicalization.
        if(expected.payload!==envelope.payload || !crypto.timingSafeEqual(Buffer.from(expected.signature,'hex'),Buffer.from(envelope.signature,'hex')))return null;
        return JSON.parse(envelope.payload);
    } catch { return null; }
}
export function validateDecision(d, ctx, meta, now=Date.now()) {
    if(!d || d.schema!=='lf-local-pilot-authority-v1' || d.revoked===true || !uuid(d.uuid) || !uuid(d.generation)
        || d.uuid!==ctx.uuid || d.generation!==ctx.generation || meta?.uuid!==ctx.uuid || meta?.generation!==ctx.generation
        || meta.platform!=='zoom' || d.meetingUrlHash!==hash(meta.meetingUrl) || !text(d.operatorSid) || !d.operatorSid.startsWith('S-1-')
        || !text(d.approvalReference) || !text(d.authorityId) || d.procedure!=='host-assisted-locked-solo-v1'
        || d.externalCallsApproved!==true || d.syntheticContentOnly!==true || d.informationReady!==true
        || !Number.isFinite(Date.parse(d.issuedAt)) || Date.parse(d.issuedAt)>now
        || !Number.isFinite(Date.parse(d.expiresAt)) || Date.parse(d.expiresAt)<=now
        || Date.parse(d.expiresAt)-Date.parse(d.issuedAt)>30*60*1000)deny();
    if(ctx.operation==='join') {
        if(now-Date.parse(d.issuedAt)>5*60*1000)deny();
        return {verified:true,operation:'join',uuid:d.uuid,generation:d.generation,expiresAt:d.expiresAt};
    }
    // The five-minute creation window applies to issuing a NEW join permit.
    // An already bound bot may wait for the host until the original decision
    // expires. This never renews the decision or authorizes capture.
    if(ctx.operation==='awaiting'){
        if(!ctx.botId || ctx.botId!==d.botId || meta.botId!==d.botId)deny();
        return {verified:true,operation:'awaiting',uuid:d.uuid,generation:d.generation,expiresAt:d.expiresAt};
    }
    if(!['capture','lease'].includes(ctx.operation) || !ctx.botId || d.botId!==ctx.botId || meta.botId!==ctx.botId)deny();
    const e=d.hostEvidence;
    if(!e || e.authenticatedZoomAccount!==true || e.onlyHostAndMida!==true || e.meetingLocked!==true
        || e.noticeAndConsentConfirmed!==true || !/^[a-f0-9]{64}$/.test(e.zoomAccountHash||'')
        || !/^[a-f0-9]{64}$/.test(e.evidenceHash||'') || !Number.isFinite(Date.parse(e.observedAt))
        || Date.parse(e.observedAt)>now || (ctx.operation==='capture' && now-Date.parse(e.observedAt)>60*1000)
        || !Number.isInteger(d.captureSeconds) || d.captureSeconds<1 || d.captureSeconds>300)deny();
    return {verified:true,operation:ctx.operation,uuid:d.uuid,generation:d.generation,botId:d.botId,expiresAt:d.expiresAt,
        evidenceHash:e.evidenceHash,authorityId:d.authorityId,policyVersion:'lf-private-fictional-pilot-host-assisted-v1',
        noticeVersion:'mida-meeting-information-v1',participantIds:[],zoomConfUserIds:[],admissionsControlled:true,postProcessingAllowed:true,
        hostAttestation:{procedure:d.procedure,authenticatedZoomAccount:true,onlyHostAndMida:true,meetingLocked:true,
            zoomAccountHash:e.zoomAccountHash,evidenceHash:e.evidenceHash},captureSeconds:d.captureSeconds};
}

export function localPilotAuthority(deps, {file=pilotDecisionFile,key=process.env.MIDA_PILOT_AUTHORITY_KEY,now=()=>Date.now()}={}) {
    if(Buffer.from(key||'','base64').length!==32 || config.recall.base!=='https://eu-central-1.recall.ai/api/v1'
        || config.dataDir!==path.join(localRoot,'.local-validation/pilot-worker') || config.allowHttp || config.allowUnsignedRecall)throw Error('local pilot authority isolation invalid');
    let worker;
    const applied=new Map();
    const mediaApplied=new Map();
    const current = ctx => {
        const meta=worker?.meetings.get(ctx.uuid.replaceAll('-',''))?.meta;
        const decision=readDecision(file,key);
        const proof=validateDecision(decision,ctx,meta,now());
        return {decision,meta,proof};
    };
    return {...deps,
        verifyCaptureAuthority:async ctx => {
            const {proof,meta}=current(ctx);
            if(ctx.operation==='capture') {
                const bot=await deps.recall.getBot(ctx.botId);
                if(bot?.id!==ctx.botId || bot.metadata?.app!=='mida-meet' || bot.metadata?.sid!==meta.sid
                    || bot.metadata?.generation!==ctx.generation || bot.status_changes?.at(-1)?.code!=='in_call_not_recording')deny();
                // Recheck durable authority after provider I/O (revocation/start race).
                current(ctx);
            }
            return proof;
        },
        attachWorker(value) {
            worker=value;
            const timer=setInterval(()=>{
                for(const meeting of worker.meetings.values()) {
                    const control=meeting.captureControl;
                    if(!control)continue;
                    if(!control.grant){
                        if(meeting.meta.botId && ['joining','awaiting_authorization'].includes(control.snapshot().state)){
                            try{current({operation:'awaiting',uuid:meeting.meta.uuid,generation:meeting.meta.generation,botId:meeting.meta.botId});}
                            catch{control.fail('pilot_join_window_expired_or_revoked');}
                        }
                        continue;
                    }
                    try {
                        const ctx={operation:'lease',uuid:meeting.meta.uuid,generation:meeting.meta.generation,botId:meeting.meta.botId};
                        const {decision}=current(ctx);
                        const hosts=decision.mediaApproval?.hosts;
                        // Explicit operator approval, never hosts learned automatically from a URL.
                        if(Array.isArray(hosts) && hosts.length>0 && hosts.length<=8
                            && /^[a-f0-9]{64}$/.test(decision.mediaApproval.evidenceHash||'')
                            && hosts.every(h=>typeof h==='string' && /^[a-z0-9.-]+\.[a-z]{2,}$/.test(h) && mediaUrlAllowed(`https://${h}/`)
                                && !/(?:^|\.)(?:test|invalid|localhost|example)$/.test(h))){
                            config.mediaHosts=[...new Set(hosts)];
                            const approval=hash(JSON.stringify(decision.mediaApproval));
                            if(mediaApplied.get(meeting.meta.generation)!==approval){
                                mediaApplied.set(meeting.meta.generation,approval);
                                if(meeting.meta.recordingRecovery?.status==='pending'){
                                    meeting.meta.recordingRecovery.nextAttemptAt=new Date(now()).toISOString();meeting.save();
                                }
                            }
                        }
                        if(!applied.has(meeting.meta.generation)) {
                            const timeout=setTimeout(()=>{
                                if(['starting','capturing'].includes(control.snapshot().state))control.stop({generation:meeting.meta.generation,request_id:'pilot-duration-limit',reason:'pilot_duration_limit'})
                                    .then(()=>deps.recall.leaveCall(meeting.meta.botId))
                                    .catch(()=>control.fail('pilot_duration_stop_unconfirmed'));
                            },decision.captureSeconds*1000);
                            timeout.unref();applied.set(meeting.meta.generation,timeout);
                        }
                    } catch { control.fail('pilot_authority_revoked_or_unavailable'); }
                }
            },1000);
            timer.unref();
            const close=worker.close.bind(worker);
            worker.close=async()=>{clearInterval(timer);for(const t of applied.values())clearTimeout(t);await close();};
        },
    };
}
