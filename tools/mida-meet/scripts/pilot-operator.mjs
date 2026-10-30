// Operator-only pilot actions; stdin carries private inputs, never command-line URLs.
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import tls from 'node:tls';
import { spawnSync } from 'node:child_process';
import { localPlatformConfig,localWorkerConfig,applyLocalPilotEnvironment,localRoot } from '../lib/local-env.js';

const root=path.join(localRoot,'.local-validation/pilot-control');
const sessionFile=path.join(root,'session.json');
const digest=v=>crypto.createHash('sha256').update(v).digest('hex');
let stage='arguments';
try {
    const [action,...extra]=process.argv.slice(2);
    if(extra.length || !['prepare','retry-prepare','status','approve-join','launch','attest','start','stop','revoke','media'].includes(action))throw Error();
    const input=['prepare','approve-join','attest'].includes(action)?JSON.parse(fs.readFileSync(0,'utf8')):{};
    const platform=localPlatformConfig();
    for(const name of ['APP_ENV','APP_KEY','DB_CONNECTION','DB_HOST','DB_PORT','DB_DATABASE','DB_USERNAME','DB_PASSWORD','LARAVEL_CONFIG_CACHE'])if(platform.report[name]!=='CONFIGURED')throw Error();
    const key=process.env.MIDA_PILOT_AUTHORITY_KEY;
    if(action==='media')applyLocalPilotEnvironment(localWorkerConfig(),process.env,{pendingMedia:true});
    const {pilotDecisionFile,readDecision,signDecision,validateDecision}=await import('../lib/local-pilot-authority.js');
    fs.mkdirSync(root,{recursive:true});
    const write=(file,value)=>{
        const tmp=file+'.new';fs.writeFileSync(tmp,JSON.stringify(value,null,2),{mode:0o600});fs.renameSync(tmp,file);
    };
    const audit=(event,decision)=>fs.appendFileSync(path.join(root,'audit.jsonl'),JSON.stringify(signDecision({event,at:new Date().toISOString(),
        uuid:decision.uuid,generation:decision.generation,authorityId:decision.authorityId,operatorSid:process.env.MIDA_PILOT_OPERATOR_SID,
        decisionHash:digest(JSON.stringify(decision))},key))+'\n',{mode:0o600});
    const save=(event,d)=>{write(pilotDecisionFile,signDecision(d,key));audit(event,d);};
    const db=(mode,payload)=>{
        const child=spawnSync(process.env.MIDA_LOCAL_PHP||'php',[path.join(localRoot,'tools/mida-meet/local-pilot/platform-db.php'),mode],
            {cwd:localRoot,env:{...process.env,...platform.values},input:JSON.stringify(payload),encoding:'utf8',windowsHide:true,timeout:60000,maxBuffer:1024*1024});
        if(child.status!==0){
            const diagnostic=(child.stderr||'').split(/\r?\n/).filter(line=>/^PILOT_BLOCKED: [a-zA-Z0-9_-]+$|^DB_DIAGNOSTIC: [A-Z0-9]+-\d+$|^[A-Za-z\\]+ at [a-zA-Z0-9_.-]+:\d+$/.test(line));
            console.error(JSON.stringify({dbStage:diagnostic,exitStatus:child.status}));throw Error('isolated DB operation failed');
        }
        return JSON.parse(child.stdout.trim());
    };
    const request=async(endpoint,body)=>{
        const res=await fetch('http://127.0.0.1:8442'+endpoint,{method:body?'POST':'GET',redirect:'manual',
            headers:{authorization:`Bearer ${platform.values.MIDA_MEET_WORKER_TOKEN}`,'content-type':'application/json'},
            body:body?JSON.stringify(body):undefined,signal:AbortSignal.timeout(45000)});
        if(!res.ok){console.error(JSON.stringify({httpStatus:res.status,stage}));throw Error();}
        return res.json();
    };
    stage=action;
    if(action==='prepare'){
        if(fs.existsSync(sessionFile))throw Error('session already exists');
        const session=db('--draft',input);write(sessionFile,session);
        console.log(JSON.stringify({...session,botCreated:false,ui:`http://127.0.0.1:8440/mida/reunioes/${session.uuid}`}));
    }else{
        const session=JSON.parse(fs.readFileSync(sessionFile,'utf8'));
        let d=readDecision(pilotDecisionFile,key);
        const endpoint=`/api/meetings/${session.uuid}`;
        if(action==='retry-prepare'){
            const state=await request(endpoint+`?generation=${session.generation}`);
            if(state.bot_id!==d?.botId || !['done','call_ended','cancelled'].includes(state.recall_status))throw Error('previous bot not confirmed ended');
            const history=path.join(root,'history');fs.mkdirSync(history,{recursive:true});
            fs.copyFileSync(sessionFile,path.join(history,session.uuid+'.session.json'),fs.constants.COPYFILE_EXCL);
            fs.copyFileSync(pilotDecisionFile,path.join(history,session.uuid+'.decision.json'),fs.constants.COPYFILE_EXCL);
            const next=db('--clone-draft',session);write(sessionFile,next);
            audit('retry-draft-prepared-no-authority',next);
            console.log(JSON.stringify({uuid:next.uuid,generation:next.generation,botCreated:false,joinApproved:false,
                ui:`http://127.0.0.1:8440/mida/reunioes/${next.uuid}`}));
        }else if(action==='status'){
            let state;try{state=await request(endpoint+`?generation=${session.generation}`);}catch{}
            const bound=d?.uuid===session.uuid&&d?.generation===session.generation;
            const data=path.join(localRoot,'.local-validation/pilot-worker/meetings',session.uuid.replaceAll('-',''));
            const lines=name=>{try{return fs.readFileSync(path.join(data,name),'utf8').split('\n').filter(Boolean).length;}catch{return 0;}};
            console.log(JSON.stringify({uuid:session.uuid,generation:session.generation,joinApproved:bound&&!d.revoked&&Date.parse(d.expiresAt)>Date.now(),
                captureAttested:bound&&!!d?.hostEvidence,expiresAt:bound?d.expiresAt:undefined,mediaHosts:bound?d?.mediaApproval?.hosts||[]:[],
                botId:state?.bot_id,providerStatus:state?.recall_status,capture:state?.capture,
                sttActive:state?.stt,participantCount:Array.isArray(state?.participants)?state.participants.length:undefined,
                minutesStatus:state?.minutes_status,
                captureLimitSeconds:bound?d.captureSeconds:undefined,
                liveTranscriptLines:lines('live.jsonl'),recallTranscriptLines:lines('recall.jsonl'),
                minutesReady:fs.existsSync(path.join(data,'report.json')),recordingReady:fs.existsSync(path.join(data,'recording.mp3')),
                ui:`http://127.0.0.1:8440/mida/reunioes/${session.uuid}`}));
        }
        else if(action==='approve-join'){
            if(d && d.uuid===session.uuid && d.generation===session.generation)throw Error('decision already exists');
            if(input.externalCallsApproved!==true || input.noticeAcknowledged!==true || input.procedureApproved!==true
                || typeof input.approvalReference!=='string' || input.approvalReference.trim().length<3)throw Error();
            const context=db('--pilot-notice',{...session,noticeAcknowledged:true});
            const issued=Date.now();
            const captureSeconds=input.captureSeconds ?? 300;
            if(!Number.isInteger(captureSeconds)||captureSeconds<1||captureSeconds>300)throw Error();
            const priorMedia=d?.mediaApproval;
            d={schema:'lf-local-pilot-authority-v1',...context,authorityId:crypto.randomUUID(),operatorSid:process.env.MIDA_PILOT_OPERATOR_SID,
                approvalReference:input.approvalReference,procedure:'host-assisted-locked-solo-v1',externalCallsApproved:true,
                syntheticContentOnly:true,issuedAt:new Date(issued).toISOString(),expiresAt:new Date(issued+30*60*1000).toISOString(),
                captureSeconds,revoked:false};
            if(priorMedia?.source==='authenticated-bound-recall-eu-metadata'
                && Date.parse(priorMedia.verifiedAt)<=issued && issued-Date.parse(priorMedia.verifiedAt)<30*60*1000){
                d.mediaApproval=priorMedia;
            }
            save('join-approved',d);console.log('JOIN_APPROVED: one bot, initially unrecorded; capture still held.');
        }else if(action==='revoke'){
            if(!d)throw Error();d.revoked=true;save('revoked',d);console.log('REVOKED: durable decision; live worker checks every second.');
        }else if(action==='launch'){
            if(!d)throw Error();
            stage='launch-db-read';
            // No provider side effect until the locally signed approval matches the DB generation and URL.
            const context=db('--pilot-context',session);
            if(d.uuid!==context.uuid || d.generation!==context.generation || d.meetingUrlHash!==context.meetingUrlHash
                || !context.informationReady || d.revoked || Date.now()-Date.parse(d.issuedAt)>5*60*1000)throw Error();
            stage='launch-db-context';
            const launch=db('--pilot-context',{...session,includeLaunchContext:true});
            stage='launch-authority';
            const duration=Date.parse(d.expiresAt)-Date.parse(d.issuedAt);
            if(duration>30*60*1000 && duration<=30*60*1000+1000){
                // Earlier local writer read the clock twice. Only shorten the
                // signed decision to the approved duration; never renew it.
                d.expiresAt=new Date(Date.parse(d.issuedAt)+30*60*1000).toISOString();save('expiry-rounded-down',d);
            }
            validateDecision(d,{operation:'join',...session},{uuid:session.uuid,generation:session.generation,platform:'zoom',meetingUrl:launch.payload.join_url});
            stage='launch-worker';
            const result=await request('/api/meetings',launch.payload);
            if(!result.bot_id)throw Error('bot creation requires reconciliation; do not repeat blindly');
            d.botId=result.bot_id;save('bot-created-unrecorded',d);
            console.log(JSON.stringify({botCreated:true,botId:d.botId,captureHeld:true,ui:`http://127.0.0.1:8440/mida/reunioes/${session.uuid}`}));
        }else if(action==='attest'){
            if(!d || !d.botId || typeof input.zoomAccount!=='string' || !input.zoomAccount.trim()
                || typeof input.evidenceReference!=='string' || !input.evidenceReference.trim()
                || !['authenticatedZoomAccount','onlyHostAndMida','meetingLocked','noticeAndConsentConfirmed'].every(k=>input[k]===true))throw Error();
            const state=await request(endpoint+`?generation=${session.generation}`);
            if(state.bot_id!==d.botId || state.capture?.state!=='awaiting_authorization')throw Error();
            d.hostEvidence={authenticatedZoomAccount:true,onlyHostAndMida:true,meetingLocked:true,noticeAndConsentConfirmed:true,
                zoomAccountHash:digest(input.zoomAccount.trim().toLowerCase()),evidenceHash:digest(JSON.stringify({input,botId:d.botId,...session})),
                observedAt:new Date().toISOString()};
            save('host-evidence-recorded',d);console.log('HOST_EVIDENCE_RECORDED: capture must start within 60 seconds, with fresh provider verification.');
        }else if(action==='start'){
            console.log(JSON.stringify(await request(endpoint+'/actions',{action:'start_capture',generation:session.generation,request_id:'pilot-start-once'})));
        }else if(action==='stop'){
            console.log(JSON.stringify(await request(endpoint+'/actions',{action:'leave',generation:session.generation})));
        }else if(action==='media'){
            if(!d || !d.botId || d.revoked || Date.parse(d.expiresAt)<=Date.now())throw Error();
            const recall=await import('../lib/recall.js');
            const {validatedAddresses}=await import('../lib/http.js');
            const {mediaHostObservations}=await import('../lib/media-host-evidence.js');
            const bot=await recall.getBot(d.botId);
            if(bot.id!==d.botId || bot.metadata?.app!=='mida-meet' || bot.metadata?.sid!==d.uuid.replaceAll('-','')
                || bot.metadata?.generation!==d.generation || bot.recordings?.length!==1)throw Error();
            const recording=bot.recordings[0];
            if(recording.media_shortcuts?.audio_mixed?.format!=='mp3'){
                const items=await recall.getAudioMixed(recording.id);
                const mp3=items.results?.filter(a=>a.format==='mp3');
                if(mp3?.length===1)recording.media_shortcuts={...recording.media_shortcuts,audio_mixed:mp3[0]};
            }
            const observed=mediaHostObservations(JSON.stringify(bot),'bot');
            const hosts=[...new Set(observed.observations.filter(x=>['audio_mp3','transcript'].includes(x.purpose)).map(x=>x.hostname))];
            if(!hosts.length)throw Error('media not ready');
            for(const host of hosts){
                const addresses=await validatedAddresses(host);if(!addresses.length)throw Error();
                await new Promise((resolve,reject)=>{
                    const socket=tls.connect({host:addresses[0],port:443,servername:host,rejectUnauthorized:true},()=>{socket.end();resolve();});
                    socket.setTimeout(10000,()=>socket.destroy());socket.once('error',()=>reject(Error('media TLS failed')));
                    socket.once('close',()=>{if(!socket.authorized)reject(Error('media TLS unverified'));});
                });
            }
            // User-authorized discovery: only metadata from this bound bot, with public DNS and valid TLS.
            d.mediaApproval={hosts,evidenceHash:observed.inputSha256,verifiedAt:new Date().toISOString(),source:'authenticated-bound-recall-eu-metadata'};
            save('exact-media-hosts-verified',d);console.log(JSON.stringify({approvedMediaHosts:hosts,dns:'PUBLIC_ONLY',tls:'VERIFIED',redirects:'REMAIN_FORBIDDEN'}));
        }
    }
}catch{console.error(`PILOT_BLOCKED: ${stage}; no raw inputs or provider response disclosed.`);process.exitCode=1;}
