// LF-100263 — falha ruidosamente se o build não deixou o manifesto onde o Laravel o lê.
// `vite build` sai a 0 mesmo com o manifesto no sítio errado e a app dá 500 em todas as páginas.
import { existsSync } from 'node:fs';
import { join } from 'node:path';

const dir = process.argv[2] ?? 'public/build';
const file = join(dir, 'manifest.json');
if (!existsSync(file)) {
    console.error(`ERRO: ${file} não existe após o build; o @vite do Laravel vai dar 500 (ViteManifestNotFoundException). Verifica build.manifest em vite.config.js.`);
    process.exit(1);
}
console.log(`ok: ${file}`);
