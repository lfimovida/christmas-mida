// Provision local keys/assets only. No provider access or authority grant.
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { localRoot } from '../lib/local-env.js';
import { inventoryAssets } from '../lib/assets.js';
try {
    const target=path.join(localRoot,'.local-validation/pilot-assets');
    fs.mkdirSync(target,{recursive:true});
    for(const name of ['mida.glb','mida-fallback.png']){
        const bytes=fs.readFileSync(path.join(localRoot,'public/mida/avatar',name));
        const dest=path.join(target,name);
        if(fs.existsSync(dest) && !fs.readFileSync(dest).equals(bytes))throw Error();
        if(!fs.existsSync(dest))fs.writeFileSync(dest,bytes,{flag:'wx'});
    }
    const manifest=inventoryAssets(target,path.join(localRoot,'tools/mida-meet/node_modules/three'));
    const file=path.join(target,'manifest.json');
    if(fs.existsSync(file) && JSON.stringify(JSON.parse(fs.readFileSync(file,'utf8')))!==JSON.stringify(manifest))throw Error();
    if(!fs.existsSync(file))fs.writeFileSync(file,JSON.stringify(manifest,null,2),{flag:'wx'});
    console.log(JSON.stringify({assets:'VERIFIED_LOCAL_REPOSITORY_ASSETS',files:manifest.assets.map(a=>({path:a.path,sha256:a.sha256})),providersCalled:false}));
}catch{console.error('PILOT_ASSETS_BLOCKED');process.exitCode=1;}
