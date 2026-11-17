// Read an explicitly selected, privately obtained JSON file. No .env, API, DNS,
// download, server startup, configuration mutation or automatic host approval.
import fs from 'node:fs';
import { mediaHostObservations } from '../lib/media-host-evidence.js';

try {
    const args=process.argv.slice(2);
    if(args.length!==4 || args[0]!=='--kind' || args[2]!=='--input')throw Error();
    if(fs.statSync(args[3]).size>4*1024*1024)throw Error();
    const result=mediaHostObservations(fs.readFileSync(args[3],'utf8'),args[1]);
    console.log(JSON.stringify(result,null,2));
}catch{
    // Parser/OS errors can echo secrets or the full input. Never relay them.
    console.error('INVALID_METADATA: expected bounded Recall metadata JSON and a supported kind.');process.exitCode=1;
}
