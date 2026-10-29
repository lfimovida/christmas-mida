import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { allowedPublicHost, proxySource, childEnvironment, runtimeFor, reviewHost } from '../lib/pilot-ingress.js';

test('exact Quick Tunnel hosts only; generated proxy keeps loopback and the existing restrictive surface',()=>{
    for(const host of ['*.trycloudflare.com','trycloudflare.com','api.trycloudflare.com.evil.invalid','https://a.trycloudflare.com',
        'mida-meet.outsmartis.dev','a.trycloudflare.com:443','a.trycloudflare.com/path','a.trycloudflare.com\nheader']){
        assert.equal(allowedPublicHost(host),false);assert.throws(()=>proxySource(host));
    }
    const source=proxySource(reviewHost);
    assert.ok(source.includes('bind 127.0.0.1'));assert.ok(source.includes(`host ${reviewHost}`));
    assert.equal(source.includes('mida-pilot.example.invalid'),false);
    assert.equal(source.includes('handle_path /api/*'),false);assert.equal(source.includes('respond 404'),true);
    const runtime=runtimeFor(reviewHost,true);
    assert.equal(runtime.PUBLIC_URL,runtime.MIDA_MEET_CALLBACK_ORIGIN);
    assert.equal(runtime.PUBLIC_URL,runtime.MIDA_MEET_CALLBACK_ORIGINS);
    assert.equal(runtime.MIDA_MEET_MEDIA_HOSTS,undefined); // No invented download hosts.
});
test('child processes receive no provider/DB/tunnel secrets, global home, proxy or NODE_OPTIONS',()=>{
    const old={};const values={RECALL_API_KEY:'fixture-secret',DB_PASSWORD:'fixture-secret',WEBHOOK_SECRET:'fixture-secret',
        TUNNEL_TOKEN:'unrelated-tunnel',TUNNEL_URL:'https://unsafe.invalid',HTTP_PROXY:'http://unsafe.invalid',
        NODE_OPTIONS:'--trace-warnings',USERPROFILE:'C:\\unrelated-profile'};
    try{
        for(const [key,value]of Object.entries(values)){old[key]=process.env[key];process.env[key]=value;}
        const env=childEnvironment();
        for(const name of Object.keys(values).filter(name=>name!=='USERPROFILE'))assert.equal(env[name],undefined);
        assert.notEqual(env.USERPROFILE,values.USERPROFILE);assert.match(env.USERPROFILE,/pilot-ingress/);
    }finally{for(const key of Object.keys(values)){if(old[key]===undefined)delete process.env[key];else process.env[key]=old[key];}}
});
test('public controller modes refuse missing explicit approval before starting tools or sockets',()=>{
    for(const mode of ['start','publish-test','pilot']){
        const result=spawnSync(process.execPath,['scripts/pilot-ingress.mjs',mode],{encoding:'utf8',windowsHide:true,timeout:5000});
        assert.equal(result.status,1);const report=JSON.parse(result.stdout.trim());
        assert.equal(report.stage,'arguments');assert.equal(report.publicApprovalRequired,true);
    }
});
