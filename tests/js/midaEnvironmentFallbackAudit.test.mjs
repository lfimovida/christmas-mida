import test from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import React from 'react';
import { act, find, render } from './reactHarness.mjs';

const root = fileURLToPath(new URL('../..', import.meta.url));

async function loadScene() {
    const dir = join(root, 'node_modules', '.cache', 'lf-js-tests'); mkdirSync(dir, { recursive: true });
    const outfile = join(dir, `mida-scene-${Date.now()}.mjs`);
    const stubs = new Map([
        ['@react-three/fiber', `import React from 'react'; const C=React.createContext(null); export const Canvas=({children})=>React.createElement('canvas',null,React.createElement(C.Provider,{value:{gl:{},scene:{},camera:{position:{set(){}},lookAt(){},updateProjectionMatrix(){}},invalidate(){}}},children)); export const useThree=()=>React.useContext(C);`],
        ['@react-three/drei', `import React from 'react'; export const useGLTF={clear(){}}; export const Html=({children})=>React.createElement('html-message',null,children); export const ContactShadows=(p)=>React.createElement('contact-shadows',p);`],
        ['three', `export const ACESFilmicToneMapping=1,SRGBColorSpace='srgb'; export const MathUtils={degToRad:x=>x*Math.PI/180,lerp:(a,b,t)=>a+(b-a)*t}; export class PMREMGenerator{fromScene(){return{texture:{},dispose(){globalThis.__midaDisposed++}}} dispose(){}}`],
        ['three/examples/jsm/environments/RoomEnvironment.js', 'export class RoomEnvironment {}'],
    ]);
    const plugin = { name: 'mida-stubs', setup(b) {
        b.onResolve({ filter: /.*/ }, ({ path }) => stubs.has(path) ? ({ path, namespace: 'mida-stub' }) : (path.includes('MidaModel') || path.includes('MidaEnvironment') ? ({ path, namespace: 'mida-local-stub' }) : undefined));
        b.onLoad({ filter: /.*/, namespace: 'mida-stub' }, ({ path }) => ({ contents: stubs.get(path), loader: 'js' }));
        b.onLoad({ filter: /.*/, namespace: 'mida-local-stub' }, ({ path }) => ({ contents: path.includes('MidaEnvironment') ? `import React from 'react'; export default ({url})=>{globalThis.__midaLoads[url]=(globalThis.__midaLoads[url]||0)+1;if(url.startsWith('fail:'))throw new Error(url);return React.createElement('mida-environment',{url});}` : `import React from 'react'; export default ({variant})=>React.createElement('mida-model',{variant});`, loader: 'js' }));
    } };
    await build({ entryPoints: [join(root, 'resources/js/Components/Mida/Avatar/MidaAvatarScene.jsx')], outfile, bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', external: ['react', 'react/jsx-runtime'], logLevel: 'silent', plugins: [plugin] });
    return import(pathToFileURL(outfile).href);
}

test('failed office falls back without losing avatar and recovers on a new URL', async () => {
    globalThis.__midaLoads = {}; globalThis.__midaDisposed = 0;
    const { default: Scene } = await loadScene();
    function Wrapper() {
        const [url, setUrl] = React.useState('fail:corrupt');
        const [visible, setVisible] = React.useState(true);
        globalThis.__midaSetUrl = setUrl;
        globalThis.__midaSetVisible = setVisible;
        return visible ? React.createElement(Scene, { variant: 'full', assetUrls: { environment: url }, sceneConfig: {} }) : null;
    }
    const tree = render(React.createElement(Wrapper));
    assert.ok(find(tree, 'mida-model')); assert.ok(find(tree, 'contact-shadows')); assert.ok(find(tree, 'html-message'));
    assert.ok(globalThis.__midaLoads['fail:corrupt'] <= 2);
    act(() => globalThis.__midaSetUrl('ok:office.glb'));
    assert.ok(find(tree, 'mida-environment')); assert.equal(globalThis.__midaLoads['ok:office.glb'], 1); assert.ok(globalThis.__midaLoads['fail:corrupt'] <= 2);
    for (const failure of ['missing', 'inaccessible']) {
        const url = `fail:${failure}`;
        act(() => globalThis.__midaSetUrl(url));
        assert.ok(find(tree, 'mida-model'));
        assert.ok(find(tree, 'contact-shadows'));
        assert.ok(find(tree, 'html-message'));
        assert.ok(globalThis.__midaLoads[url] > 0 && globalThis.__midaLoads[url] <= 2);
    }
    for (let i = 0; i < 3; i++) {
        const disposed = globalThis.__midaDisposed;
        act(() => globalThis.__midaSetVisible(false));
        assert.equal(find(tree, 'canvas'), null);
        assert.equal(globalThis.__midaDisposed, disposed + 1, 'PMREM target disposed on close');
        act(() => { globalThis.__midaSetUrl(`ok:office-${i}.glb`); globalThis.__midaSetVisible(true); });
        assert.ok(find(tree, 'mida-model'));
        assert.ok(find(tree, 'mida-environment'));
    }
    act(() => globalThis.__midaSetVisible(false));
});
