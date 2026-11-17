// Portable pilot ingress controller. Public modes require separate human approval.
// Test providers run only in a guarded child, never in the actual worker launcher.
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import net from 'node:net';
import http from 'node:http';
import https from 'node:https';
import { spawn, fork } from 'node:child_process';
import WebSocket from 'ws';
import assert from 'node:assert/strict';
import { pilotRoot, ingressRoot, reviewHost, allowedPublicHost, verifiedBinary, childEnvironment, proxySource, runtimeFor } from '../lib/pilot-ingress.js';

const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
const activeFile = path.join(ingressRoot, 'active.json');
const runtimeFile = path.join(ingressRoot, 'runtime.json');
const stopFile = path.join(ingressRoot, 'stop.request');
const lock = path.join(ingressRoot, 'controller.lock');
let stage = 'arguments';
const report = value => console.log(JSON.stringify(value));
const save = (file,value) => fs.writeFileSync(file,JSON.stringify(value,null,2));
async function free(port) {
    await new Promise((resolve,reject) => {
        const s=net.createServer(); s.once('error',()=>reject(Error('port occupied')));
        s.listen(port,'127.0.0.1',()=>s.close(resolve));
    });
}
async function command(file,args) {
    const child=spawn(file,args,{cwd:pilotRoot,env:childEnvironment(),windowsHide:true,stdio:['ignore','pipe','ignore']});
    let text=''; child.stdout.on('data',chunk=>{text+=chunk;if(text.length>1024*1024)child.kill();});
    return await new Promise((resolve,reject)=>{
        const timer=setTimeout(()=>{child.kill();reject(Error('command timeout'));},10000);
        child.once('error',()=>{clearTimeout(timer);reject(Error('command failed'));});
        child.once('close',code=>{clearTimeout(timer);code===0?resolve(text):reject(Error('command failed'));});
    });
}
function request(origin,pathname,{method='GET',headers={},body,host}={}) {
    const url=new URL(pathname,origin);
    assert.equal(url.origin,origin); // Never follow redirects or arbitrary destinations.
    return new Promise((resolve,reject)=>{
        const transport=url.protocol==='https:'?https:http;
        const req=transport.request(url,{method,headers:{...(host?{host}:{}),'content-type':'application/json',...headers},rejectUnauthorized:true},res=>{
            let text=''; const authorized=res.socket.encrypted?res.socket.authorized:null;
            res.on('data',chunk=>{text+=chunk;if(text.length>2*1024*1024)req.destroy();});
            res.on('end',()=>resolve({status:res.statusCode,headers:res.headers,text,authorized}));
        });
        req.setTimeout(15000,()=>req.destroy(Error('request timeout')));req.once('error',()=>reject(Error('request failed')));req.end(body);
    });
}
function websocket(origin,pathname,headers={},host) {
    return new Promise((resolve,reject)=>{
        const ws=new WebSocket(origin.replace(/^http/,'ws')+pathname,{headers:{...(host?{host}:{}),...headers},handshakeTimeout:15000,rejectUnauthorized:true});
        const timer=setTimeout(()=>{ws.terminate();reject(Error('WS timeout'));},16000);
        ws.on('error',()=>{});
        ws.once('unexpected-response',(_req,res)=>{clearTimeout(timer);res.resume();ws.terminate();resolve(res.statusCode);});
        ws.once('open',()=>{clearTimeout(timer);ws.terminate();resolve(101);});
    });
}
function signature(secret,body='',{id=`msg_${crypto.randomUUID()}`,timestamp=Math.floor(Date.now()/1000)}={}) {
    return {'webhook-id':id,'webhook-timestamp':String(timestamp),'webhook-signature':'v1,'+
        crypto.createHmac('sha256',Buffer.from(secret.slice(6),'base64')).update(`${id}.${timestamp}.`).update(body).digest('base64')};
}
async function confirmPublicClosed(origin,descriptor) {
    let last=[];
    for(let attempt=0;attempt<4;attempt++){
        last=[];
        const closedStatus=status=>[404,410,502,503,504,530].includes(status);
        for(const [name,pathname,options]of [
            ['static',`/static/avatar.js?closure=${crypto.randomUUID()}`,{headers:{'cache-control':'no-cache'}}],
            ['webhook','/webhook/recall',{method:'POST',body:'{}'}],
        ]){
            try{const res=await request(origin,pathname,options);last.push({test:name,status:res.status,closed:closedStatus(res.status)});}
            catch{last.push({test:name,status:null,closed:true});}
        }
        try{
            const suffix=descriptor?`?sid=${descriptor.sid}&generation=${descriptor.generation}`:'';
            const status=await websocket(origin,'/ws/recall'+suffix,descriptor?signature(descriptor.webhookSecret):{});
            last.push({test:'websocket',status,closed:closedStatus(status)});
        }catch{last.push({test:'websocket',status:null,closed:true});}
        if(last.every(item=>item.closed))return {result:'PASS',tests:last};
        await sleep(1000);
    }
    return {result:'FAIL',tests:last};
}
async function probe(origin,host,d,fixture) {
    const groups=[], opts=origin.startsWith('http:')?{host}:{};
    const get=(p,extra={})=>request(origin,p,{...opts,...extra});
    const post=(p,body,headers={})=>get(p,{method:'POST',headers,body});
    stage='probe-private-routes';
    for(const p of ['/','/iniciar-sessao','/admin/definicoes-gerais','/api/meetings','/api/kb/reload','/healthz','/up','/.env','/storage/private','/assets/manifest.json'])assert.equal((await get(p)).status,404);
    for(const method of ['GET','HEAD','OPTIONS','PUT','DELETE'])assert.equal((await get('/webhook/recall',{method})).status,404);
    assert.equal((await post('/api/meetings','{}',{authorization:`Bearer ${d.workerToken}`})).status,404);
    if(opts.host)assert.equal((await get('/static/avatar.js',{host:'not-approved.example.invalid'})).status,404);
    groups.push('private_routes_hosts_methods_denied');
    stage='probe-assets';
    for(const p of ['/static/avatar.js','/assets/mida.glb','/assets/mida-fallback.png','/vendor/three/build/three.module.js','/vendor/three/build/three.core.js','/vendor/three/examples/jsm/loaders/GLTFLoader.js','/vendor/three/examples/jsm/utils/BufferGeometryUtils.js','/vendor/three/examples/jsm/utils/SkeletonUtils.js'])assert.equal((await get(p)).status,200);
    assert.equal((await get(`/avatar?s=${d.sid}&t=${d.avatarToken}`)).status,200);
    assert.equal((await get(`/avatar?s=${d.sid}&t=invalid`)).status,403);
    groups.push('synthetic_avatar_assets_and_token');
    stage='probe-signed-webhook';
    const suffix=`?sid=${d.sid}&generation=${d.generation}`, webhook='/webhook/recall'+suffix;
    const body=JSON.stringify({event:'fixture.noop',data:{bot:{id:d.botId}}},null,2), signed=signature(d.webhookSecret,body);
    assert.equal((await post(webhook,body,signed)).status,200);
    assert.equal((await post(webhook,body,signed)).status,200); // idempotent acknowledgement; no second dispatch
    assert.equal((await post(webhook,body+' ',signed)).status,401);
    assert.equal((await post(webhook,body)).status,401);
    assert.equal((await post(webhook,body,signature(d.webhookSecret,body,{timestamp:Math.floor(Date.now()/1000)-301}))).status,401);
    assert.equal((await post(webhook.replace(d.generation,crypto.randomUUID()),body,signature(d.webhookSecret,body))).status,400);
    const foreign=body.replace(d.botId,'foreign-fixture-bot');
    assert.equal((await post(webhook,foreign,signature(d.webhookSecret,foreign))).status,400);
    groups.push('raw_body_hmac_expiry_replay_generation_bot');
    stage='probe-callbacks';
    for(const type of ['events','state','minutes']){
        const p=`/api/mida-meet/${d.uuid}/${type}?generation=${d.generation}`;
        const b=JSON.stringify({uuid:d.uuid,generation:d.generation,fixture:true});
        const headers={authorization:`Bearer ${d.callbackToken}`,'x-mida-meet-delivery':crypto.randomUUID()};
        assert.equal((await post(p,b,headers)).status,200);assert.equal((await post(p,b,headers)).status,409);
        assert.equal((await post(p,b)).status,401);assert.equal((await post(p.replace(d.generation,crypto.randomUUID()),b,headers)).status,409);
        assert.equal((await get(p)).status,404);
    }
    groups.push('synthetic_callbacks_bearer_generation_idempotency');
    stage='probe-websocket';
    const wsHeaders=signature(d.webhookSecret);
    stage='probe-websocket-avatar-valid';
    assert.equal(await websocket(origin,`/ws/avatar?s=${d.sid}&t=${d.avatarToken}`,{},opts.host),101);
    stage='probe-websocket-avatar-invalid';
    assert.equal(await websocket(origin,`/ws/avatar?s=${d.sid}&t=invalid`,{},opts.host),401);
    stage='probe-websocket-recall-valid';
    assert.equal(await websocket(origin,'/ws/recall'+suffix,wsHeaders,opts.host),101);
    stage='probe-websocket-recall-replay';
    assert.equal(await websocket(origin,'/ws/recall'+suffix,wsHeaders,opts.host),401);
    stage='probe-websocket-recall-unsigned';
    assert.equal(await websocket(origin,'/ws/recall'+suffix,{},opts.host),401);
    stage='probe-websocket-recall-generation';
    assert.equal(await websocket(origin,('/ws/recall'+suffix).replace(d.generation,crypto.randomUUID()),signature(d.webhookSecret),opts.host),401);
    groups.push('websocket_avatar_hmac_replay_generation');
    stage='probe-private-worker';
    const workerOrigin='http://127.0.0.1:8442';
    assert.equal((await request(workerOrigin,'/api/meetings',{method:'POST',body:'{}'})).status,401);
    const controlled={uuid:crypto.randomUUID(),generation:crypto.randomUUID(),title:'Synthetic ingress hold',platform:'zoom',
        join_url:'https://zoom.us/j/000000000',variant:'web_gpu',language:'pt-PT',callback_url:`https://${host}/api/mida-meet/${d.uuid}`,
        callback_token:'synthetic-callback-not-real',options:{},capture_mode:'controlled'};
    const held=await request(workerOrigin,'/api/meetings',{method:'POST',headers:{authorization:`Bearer ${d.workerToken}`},body:JSON.stringify(controlled)});
    assert.equal(held.status,423);assert.equal(JSON.parse(held.text).error_code,'provider_pre_capture_unverified');
    const stats=await new Promise((resolve,reject)=>{
        const timer=setTimeout(()=>reject(Error('stats timeout')),3000);
        const listener=m=>{if(m?.type==='stats'){clearTimeout(timer);fixture.off('message',listener);resolve(m);}};
        fixture.on('message',listener);fixture.send({type:'stats'});
    });
    // Two probes (local/public) each dispatch one unique noop. HTTP replay is acked without processing twice.
    assert.equal(stats.dispatches,origin.startsWith('https:')?2:1);
    assert.equal(stats.callbacks,origin.startsWith('https:')?6:3);
    assert.equal(stats.starts,0);assert.equal(stats.creates,1);
    groups.push('private_bearer_423_no_capture_no_real_providers');
    if(origin.startsWith('https:')){assert.equal((await get('/')).authorized,true);groups.push('public_https_certificate_validation');}
    return groups;
}

async function pilotProbe(origin,host) {
    const local=origin.startsWith('http:');
    const get=(p,extra={})=>request(origin,p,{...(local?{host}:{}),...extra});
    for(const p of ['/','/iniciar-sessao','/admin/definicoes-gerais','/api/meetings','/api/kb/reload','/healthz','/up','/.env','/storage/private'])assert.equal((await get(p)).status,404);
    for(const method of ['GET','PUT','DELETE','OPTIONS'])assert.equal((await get('/webhook/recall',{method})).status,404);
    assert.equal((await get('/static/avatar.js')).status,200);
    assert.equal((await get('/assets/mida-fallback.png')).status,200);
    assert.equal((await get('/webhook/recall',{method:'POST',body:'{}'})).status,401);
    assert.equal(await websocket(origin,'/ws/avatar?s=invalid&t=invalid',{},local?host:undefined),401);
    assert.equal(await websocket(origin,'/ws/recall',{},local?host:undefined),401);
    if(local)assert.equal((await get('/static/avatar.js',{host:'unapproved.invalid'})).status,404);
    else assert.equal((await get('/')).authorized,true);
    return ['private_routes_methods_host_denied','avatar_asset_available','unsigned_webhook_denied','unauthorized_websockets_denied',local?'loopback_proxy':'public_tls_verified'];
}

async function main(){
    const [mode,...args]=process.argv.slice(2);
    if(!['check','test','publish-test','start','pilot','stop','status'].includes(mode))throw Error();
    const pilot=mode==='pilot';
    if(['start','publish-test','pilot'].includes(mode)){if(args.length!==1||args[0]!== (pilot?'--approve-local-pilot':'--approve-public-fixtures'))throw Error('public approval required');}
    else if(args.length)throw Error();
    if(mode==='status'){report(fs.existsSync(activeFile)?JSON.parse(fs.readFileSync(activeFile,'utf8')):{active:false});return;}
    if(mode==='stop'){
        if(!fs.existsSync(activeFile)){report({active:false});return;}
        const state=JSON.parse(fs.readFileSync(activeFile,'utf8'));
        if(!state.active){report({active:false});return;}
        if(!/^[a-f0-9-]{36}$/.test(state.sessionId))throw Error();
        fs.writeFileSync(stopFile,state.sessionId);
        for(let i=0;i<40;i++){await sleep(250);if(!JSON.parse(fs.readFileSync(activeFile,'utf8')).active){report({stopped:true});return;}}
        throw Error('shutdown not confirmed');
    }
    const caddy=verifiedBinary('caddy'),cloudflared=verifiedBinary('cloudflared');
    fs.mkdirSync(ingressRoot,{recursive:true});
    for(const dir of ['isolated-profile','isolated-profile/AppData/Roaming','isolated-profile/AppData/Local'])fs.mkdirSync(path.join(ingressRoot,dir),{recursive:true});
    stage='binary-and-proxy-validation';
    const versionCaddy=(await command(caddy,['version'])).trim();const versionCloudflared=(await command(cloudflared,['--version'])).trim();
    const checkFile=path.join(ingressRoot,'validated-review.Caddyfile');fs.writeFileSync(checkFile,proxySource(reviewHost));
    await command(caddy,['validate','--config',checkFile,'--adapter','caddyfile']);
    const adapted=JSON.parse(await command(caddy,['adapt','--config',checkFile,'--adapter','caddyfile']));
    assert.equal(adapted.admin.disabled,true);assert.equal(adapted.admin.config.persist,false);
    assert.deepEqual(adapted.apps.http.servers.srv0.listen,['127.0.0.1:8443']);
    assert.equal(adapted.apps.http.servers.srv0.logs,undefined);
    assert.ok(adapted.logging.logs.default.exclude.includes('http.log.error'));
    if(mode==='check'){report({caddy:versionCaddy,cloudflared:versionCloudflared,integrity:'PASS',proxy:'PASS',publicStarted:false});return;}
    for(const port of pilot?[8443,8445]:[8442,8443,8444,8445])await free(port);
    stage='exclusive-controller-lock';fs.mkdirSync(lock);
    const sessionId=crypto.randomUUID(),run=path.join(ingressRoot,'runs',sessionId);fs.mkdirSync(run,{recursive:true});
    let fixture,proxy,tunnel,descriptor,outcome,host=reviewHost;
    const state={schema:'mida-ingress-controller',sessionId,active:true,controllerPid:process.pid,mode,providerMode:pilot?'LOCAL_PILOT_UPSTREAMS':'OFFLINE_FIXTURES',host:null,run};
    save(activeFile,state);
    const closeChild=async(child,ipc=false)=>{
        if(!child||child.exitCode!==null||child.signalCode!==null)return;
        const done=new Promise(resolve=>child.once('close',resolve));
        if(ipc&&child.connected)child.send({type:'stop'});else child.kill();
        await Promise.race([done,sleep(5000)]);
        if(child.exitCode===null&&child.signalCode===null){child.kill();await Promise.race([done,sleep(2000)]);}
        if(child.exitCode===null&&child.signalCode===null)throw Error('child shutdown unconfirmed');
    };
    let signalled=false;const signal=()=>{signalled=true;};process.on('SIGINT',signal);process.on('SIGTERM',signal);
    try{
        if(mode!=='test'){
            stage='quick-tunnel-provisioning';
            // Explicit empty config and clean env/profile prevent reuse of global tunnels.
            tunnel=spawn(cloudflared,['tunnel','--config',path.join(pilotRoot,'tools/mida-meet/local-pilot/quick-empty.yml'),
                '--url','http://127.0.0.1:8443','--no-autoupdate','--metrics','127.0.0.1:8445','--management-diagnostics=false',
                '--loglevel','info','--output','json'],{cwd:run,env:childEnvironment(),windowsHide:true,stdio:['ignore','pipe','pipe']});
            state.tunnelPid=tunnel.pid;save(activeFile,state);
            host=await new Promise((resolve,reject)=>{
                const timer=setTimeout(()=>reject(Error('quick tunnel hostname timeout')),60000);
                let announced=false,buffer='';
                const consume=chunk=>{
                    buffer+=chunk.toString();if(buffer.length>65536)buffer=buffer.slice(-32768);
                    let nl;while((nl=buffer.indexOf('\n'))>=0){const line=buffer.slice(0,nl);buffer=buffer.slice(nl+1);
                        if(line.includes('Your quick Tunnel has been created'))announced=true;
                        const match=announced&&line.match(/https:\/\/([a-z0-9-]+\.trycloudflare\.com)/);
                        if(match&&allowedPublicHost(match[1])&&!['api.trycloudflare.com','www.trycloudflare.com'].includes(match[1])){clearTimeout(timer);resolve(match[1]);}
                    }
                };
                // Only the validated hostname escapes memory. Raw tunnel logs are discarded.
                tunnel.stdout.on('data',consume);tunnel.stderr.on('data',consume);
                tunnel.once('error',()=>{clearTimeout(timer);reject(Error('tunnel failed'));});
                tunnel.once('close',()=>{clearTimeout(timer);reject(Error('tunnel exited'));});
            });
            state.host=host;save(activeFile,state);
        }
        if(pilot){
            // The proxy is still stopped: publish the exact origin so the private
            // wrappers can start, then verify authentication before exposing them.
            save(runtimeFile,runtimeFor(host,true));
            report({stage:'private-upstreams-required',host,proxyStarted:false,workerPort:8442,callbackPort:8444});
            stage='private-upstream-authentication';
            let ready=false;
            for(let i=0;i<180&&!signalled;i++){
                try {
                    assert.equal((await request('http://127.0.0.1:8442','/api/meetings',{method:'POST',body:'{}'})).status,401);
                    assert.equal((await request('http://127.0.0.1:8444','/up')).status,200);
                    ready=true;break;
                }catch{}await sleep(1000);
            }
            if(!ready)throw Error('private upstreams unavailable or unauthenticated');
        }else{
        stage='guarded-fixture-start';
        fixture=fork(path.join(pilotRoot,'tools/mida-meet/test-support/ingress-fixtures.mjs'),[],{
            cwd:pilotRoot,env:childEnvironment({MIDA_INGRESS_FIXTURE_HOST:host,MIDA_INGRESS_RUN_DIR:run}),windowsHide:true,stdio:['ignore','ignore','ignore','ipc'],execArgv:[]});
        descriptor=await new Promise((resolve,reject)=>{
            const timer=setTimeout(()=>reject(Error('fixture startup timeout')),10000);
            fixture.on('message',message=>{if(message?.type==='ready'){clearTimeout(timer);resolve(message.descriptor);}if(message?.type==='failed'){clearTimeout(timer);report({fixtureStage:message.stage,diagnostic:message.diagnostic});reject(Error('fixture failed'));}});
            fixture.once('error',()=>{clearTimeout(timer);reject(Error('fixture failed'));});
            fixture.once('close',()=>{clearTimeout(timer);reject(Error('fixture exited'));});
        });
        state.fixturePid=fixture.pid;save(activeFile,state);
        }
        const file=path.join(run,'Caddyfile');fs.writeFileSync(file,proxySource(host));
        await command(caddy,['validate','--config',file,'--adapter','caddyfile']);
        stage='proxy-start';proxy=spawn(caddy,['run','--config',file,'--adapter','caddyfile'],{cwd:run,env:childEnvironment(),windowsHide:true,stdio:'ignore'});
        let proxyError=false;proxy.once('error',()=>{proxyError=true;});
        state.proxyPid=proxy.pid;save(activeFile,state);
        for(let i=0;i<50;i++){if(proxyError)throw Error('proxy failed');try{if((await request('http://127.0.0.1:8443','/',{host})).status===404)break;}catch{}await sleep(100);}
        const localGroups=pilot?await pilotProbe('http://127.0.0.1:8443',host):await probe('http://127.0.0.1:8443',host,descriptor,fixture);
        outcome={result:'LOCAL_PASS_PUBLIC_PENDING',sessionId,mode,localGroups,publicGroups:[],realProviders:false,realDatabase:false,host:mode==='test'?null:host};
        save(path.join(run,'result.json'),outcome);
        if(mode!=='test'){
            stage='public-dns-tls-readiness';
            let ready=false;for(let i=0;i<40&&!signalled;i++){try{const res=await request(`https://${host}`,'/');if(res.status===404&&res.authorized){ready=true;break;}}catch{}await sleep(1000);}
            if(!ready)throw Error('public TLS unavailable');
            outcome.publicGroups=pilot?await pilotProbe(`https://${host}`,host):await probe(`https://${host}`,host,descriptor,fixture);
            save(runtimeFile,runtimeFor(host,true));
        }
        outcome.result='PASS';
        save(path.join(run,'result.json'),outcome);report({result:'PASS',mode,localGroups:localGroups.length,publicGroups:outcome.publicGroups.length,host:outcome.host,realProviders:false});
        if(mode==='start'||pilot){
            stage='serving-public-fixtures';
            while(!signalled){
                if([proxy,tunnel,fixture].filter(Boolean).some(child=>child.exitCode!==null))throw Error('owned process exited');
                if(fs.existsSync(stopFile)&&fs.readFileSync(stopFile,'utf8')===sessionId)break;
                await sleep(250);
            }
        }
    }catch(error){
        save(path.join(run,'result.json'),{...outcome,result:'FAIL',failedStage:stage,host:host===reviewHost?null:host,
            expected:typeof error?.expected==='number'?error.expected:undefined,actual:typeof error?.actual==='number'?error.actual:undefined});
        report({failedStage:stage,diagnostic:error?.name,
            expected:typeof error?.expected==='number'?error.expected:undefined,actual:typeof error?.actual==='number'?error.actual:undefined});
        throw error;
    }finally{
        const previousStage=stage;
        stage='owned-process-shutdown';
        process.off('SIGINT',signal);process.off('SIGTERM',signal);
        // No real bots/media exist in this mode. Stop only children of this run.
        const shutdown=await Promise.allSettled([closeChild(tunnel),closeChild(proxy),closeChild(fixture,true)]);
        if(host!==reviewHost)save(runtimeFile,runtimeFor(host,false));
        const shutdownOk=shutdown.every(result=>result.status==='fulfilled');
        state.active=false;state.shutdownConfirmed=shutdownOk;save(activeFile,state);
        const ownedPorts=pilot?[8443,8445]:[8442,8443,8444,8445];
        for(const port of ownedPorts)await free(port);
        const publicClosed=host!==reviewHost?await confirmPublicClosed(`https://${host}`,descriptor):{result:'NOT_APPLICABLE'};
        save(path.join(run,'shutdown.json'),{result:shutdownOk&&publicClosed.result!=='FAIL'?'PASS':'FAIL',portsFree:ownedPorts,publicClosed});
        fs.rmdirSync(lock);report({shutdown:shutdownOk?'PASS':'FAIL',portsFree:ownedPorts});
        if(host!==reviewHost)report({publicClosed});
        if(!shutdownOk)throw Error('shutdown incomplete');
        if(publicClosed.result==='FAIL')throw Error('public shutdown not confirmed');
        stage=previousStage;
    }
}
main().catch(()=>{report({result:'FAIL',stage,publicApprovalRequired:stage==='arguments'});process.exitCode=1;});
