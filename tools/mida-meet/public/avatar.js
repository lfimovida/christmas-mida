// Mida's camera in the meeting (Recall Output Media renders this page at 1280x720 and streams its
// audio + video into the call). The server sends finished TTS audio plus Azure viseme timings; the
// mouth follows audio.currentTime. WebGL missing (or ?mode=2d) → static portrait with a pulse.
const q = new URLSearchParams(location.search);
const STATE_PT = { idle: 'Em espera', listening: 'A ouvir…', thinking: 'A pensar…', speaking: 'A falar' };
const stateEl = document.getElementById('state');
const captionEl = document.getElementById('caption');
const captureEl = document.getElementById('rec');
let ws = null;
let muted = false;
let current = null; // { id, audio, visemes, url }
let avatar = null; // 3D controller, or null in 2D mode

const send = (obj) => ws && ws.readyState === 1 && ws.send(JSON.stringify(obj));
const report = (text) => { console.log('[mida]', text); send({ type: 'log', text }); };

function setCapture(capture) {
    const active = capture?.state === 'capturing' && capture.provider_confirmed === true;
    const labels = { requested: 'Captação não autorizada', joining: 'Captação não autorizada',
        awaiting_authorization: 'A aguardar autorização de captação', authorized: 'Captação ainda não iniciada',
        starting: 'Início da captação por confirmar', stopping: 'Paragem da captação por confirmar',
        stopped: 'Captação parada', closed: 'Reunião encerrada', blocked: 'Captação bloqueada; estado do fornecedor por confirmar' };
    captureEl.textContent = active ? 'Gravação e transcrição ativas' : labels[capture?.state] || 'Estado da captação por confirmar';
    captureEl.classList.toggle('active', active);
}

function setState(s) {
    stateEl.textContent = muted ? 'Em silêncio' : STATE_PT[s] || s;
    stateEl.classList.toggle('muted', muted);
    document.body.classList.toggle('speaking', s === 'speaking');
    avatar?.setState(s);
}

function stopSpeech() {
    return finishSpeech('interrupted');
}

function finishSpeech(outcome) {
    const c = current;
    if (!c) return false;
    current = null;
    c.audio.pause();
    URL.revokeObjectURL(c.url);
    avatar?.viseme(0);
    send({ type: 'ended', id: c.id, outcome });
    setState('idle');
    return true;
}

async function speak(msg) {
    stopSpeech();
    if (muted) {
        send({ type: 'ended', id: msg.id, outcome: 'refused' });
        return;
    }
    const bytes = Uint8Array.from(atob(msg.audio), (ch) => ch.charCodeAt(0));
    const url = URL.createObjectURL(new Blob([bytes], { type: 'audio/mpeg' }));
    const audio = new Audio(url);
    current = { id: msg.id, audio, visemes: msg.visemes || [], url, vi: 0 };
    captionEl.textContent = msg.text;
    audio.onended = () => { if (current?.audio === audio) finishSpeech('completed'); };
    audio.onerror = () => { report('audio error'); if (current?.audio === audio) finishSpeech('failed'); };
    setState('speaking');
    try {
        await audio.play();
        if (current?.audio === audio) {
            report(`speaking #${msg.id} (${msg.visemes?.length || 0} visemes)`);
        }
    } catch (e) {
        if (current?.audio !== audio) return;
        report('audio.play() refused: ' + e.message);
        finishSpeech('refused');
    }
}

// Drive visemes from the playing audio's clock.
function tickVisemes() {
    const c = current;
    if (c && avatar) {
        const ms = c.audio.currentTime * 1000;
        while (c.vi < c.visemes.length && c.visemes[c.vi][0] <= ms) {
            avatar.viseme(c.visemes[c.vi][1]);
            c.vi++;
        }
    }
    requestAnimationFrame(tickVisemes);
}

function connect() {
    const proto = location.protocol === 'https:' ? 'wss' : 'ws';
    const socket = new WebSocket(`${proto}://${location.host}/ws/avatar?s=${encodeURIComponent(q.get('s') || '')}&t=${encodeURIComponent(q.get('t') || '')}`);
    ws = socket;
    socket.onopen = () => { if (ws !== socket) return; send({ type: 'ready' }); report(avatar ? 'ready (3D)' : 'ready (2D)'); };
    socket.onmessage = (ev) => {
        if (ws !== socket) return;
        const msg = JSON.parse(ev.data);
        if (msg.type === 'hello') { muted = !!msg.muted; setCapture(msg.capture); setState('idle'); }
        if (msg.type === 'capture') setCapture(msg.capture);
        if (msg.type === 'speak') speak(msg);
        if (msg.type === 'stop') { stopSpeech(); }
        if (msg.type === 'state') {
            setCapture(msg.capture);
            muted = !!msg.muted;
            if (muted) stopSpeech();
            if (!current) setState(msg.state);
        }
    };
    socket.onclose = (event) => {
        if (ws !== socket) return;
        stopSpeech();
        setCapture(null);
        const reason = String(event?.reason || '').toLowerCase();
        if (event?.code === 1000 && reason.includes('meeting ended')) return;
        setTimeout(connect, 1500);
    };
}

async function init3d() {
    const THREE = await import('three');
    const { GLTFLoader } = await import('three/addons/loaders/GLTFLoader.js');
    const stage = document.getElementById('stage');
    const renderer = new THREE.WebGLRenderer({ antialias: true, alpha: true });
    renderer.setPixelRatio(1);
    renderer.setSize(innerWidth, innerHeight);
    renderer.outputColorSpace = THREE.SRGBColorSpace;
    stage.appendChild(renderer.domElement);
    const scene = new THREE.Scene();
    // Same framing as MidaAvatarScene's bust: head at the origin, 30° camera 0.62 m out, a bit wider for 16:9.
    const camera = new THREE.PerspectiveCamera(30, innerWidth / innerHeight, 0.05, 50);
    camera.position.set(0, -0.05, 0.78);
    camera.lookAt(0, -0.05, 0);
    scene.add(new THREE.AmbientLight(0xffffff, 0.35));
    const key = new THREE.DirectionalLight(0xfff1d6, 1.6); key.position.set(0.6, 0.8, 1); scene.add(key);
    const fill = new THREE.DirectionalLight(0xe8f0ff, 0.6); fill.position.set(-0.7, 0.2, 0.9); scene.add(fill);
    const rim = new THREE.DirectionalLight(0xbcd8ff, 0.9); rim.position.set(-0.8, 0.3, -0.6); scene.add(rim);

    const gltf = await new GLTFLoader().loadAsync('/assets/mida.glb');
    const model = gltf.scene;
    scene.add(model);
    const meshes = [];
    model.traverse((o) => { if (o.isMesh && o.morphTargetDictionary) meshes.push(o); });
    const setMorph = (name, w) => meshes.forEach((m) => { const i = m.morphTargetDictionary[name]; if (i !== undefined) m.morphTargetInfluences[i] = w; });
    const getMorph = (name) => { for (const m of meshes) { const i = m.morphTargetDictionary[name]; if (i !== undefined) return m.morphTargetInfluences[i]; } return 0; };
    // Microsoft viseme id → morph whose name ends in _NN (MPFB export, e.g. aa_02), like MidaModel.jsx.
    const visemeName = {};
    meshes.forEach((m) => Object.keys(m.morphTargetDictionary).forEach((n) => { const r = /_(\d{2})$/.exec(n); if (r) visemeName[+r[1]] = n; }));
    const hasBlink = meshes.some((m) => m.morphTargetDictionary.eyeBlinkLeft !== undefined);

    const mixer = new THREE.AnimationMixer(model);
    const actions = Object.fromEntries(gltf.animations.map((c) => [c.name, mixer.clipAction(c)]));
    let active = null;
    const play = (name) => {
        const next = actions[name] || actions.idle;
        if (!next || next === active) return;
        next.reset().setLoop(THREE.LoopRepeat, Infinity).fadeIn(0.4).play();
        active?.fadeOut(0.4);
        active = next;
    };
    play('idle');

    let lipTarget = null, lipWeight = 0;
    let blinkAt = performance.now() + 3000;
    const clock = new THREE.Clock();
    renderer.setAnimationLoop(() => {
        const dt = clock.getDelta();
        mixer.update(dt);
        Object.values(visemeName).forEach((n) => {
            const target = n === lipTarget ? lipWeight : 0;
            setMorph(n, THREE.MathUtils.lerp(getMorph(n), target, n === lipTarget ? 0.5 : 0.3));
        });
        const now = performance.now();
        if (hasBlink && now >= blinkAt) {
            const e = now - blinkAt, w = e < 75 ? e / 75 : e < 150 ? 1 - (e - 75) / 75 : 0;
            setMorph('eyeBlinkLeft', w); setMorph('eyeBlinkRight', w);
            if (e >= 150) blinkAt = now + 2500 + Math.random() * 3500;
        }
        renderer.render(scene, camera);
    });
    addEventListener('resize', () => {
        renderer.setSize(innerWidth, innerHeight);
        camera.aspect = innerWidth / innerHeight;
        camera.updateProjectionMatrix();
    });
    return {
        viseme: (id) => { lipTarget = id === 0 ? null : visemeName[id] || null; lipWeight = id === 0 ? 0 : 0.85; },
        setState: (s) => play(s === 'speaking' ? 'speaking' : s === 'thinking' ? 'thinking' : s === 'listening' ? 'listening' : 'idle'),
        visemeCount: Object.keys(visemeName).length,
        // Debug/validation: strongest mouth (viseme) morph weight right now.
        mouth: () => Math.max(0, ...Object.values(visemeName).map(getMorph)),
    };
}

function webglAvailable() {
    try {
        const c = document.createElement('canvas');
        return !!(c.getContext('webgl2') || c.getContext('webgl'));
    } catch { return false; }
}

(async () => {
    if (q.get('mode') !== '2d' && webglAvailable()) {
        try {
            avatar = await init3d();
            window.__mida = { mode: '3d', visemes: avatar.visemeCount, mouth: avatar.mouth };
        } catch (e) {
            console.error(e);
            avatar = null;
        }
    }
    if (!avatar) {
        document.getElementById('portrait').style.display = 'flex';
        window.__mida = { mode: '2d' };
    }
    requestAnimationFrame(tickVisemes);
    connect();
})();
