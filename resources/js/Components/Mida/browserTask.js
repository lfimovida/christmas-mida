// LF-1676 fase 1 — a ponte entre o widget da Mida e a extensão do Chrome
// (tools/mida-browser-extension), e o ciclo de passos de uma corrida.
// A página fala com a extensão por window.postMessage (só a própria origem);
// o servidor decide cada passo (POST /web-api/mida/browser-runs/{id}/step).

const EXTENSION = "mida-extension";
const PLATFORM = "mida-platform";

let seq = 0;

/** Um pedido à extensão; resolve com {ok, result?, error?} (timeout = erro). */
export function sendToExtension(type, payload = {}, { timeoutMs = 30000, win = window } = {}) {
    const id = `mida-${Date.now()}-${++seq}`;
    return new Promise((resolve) => {
        let timer = null;
        const onMessage = (event) => {
            const data = event.data;
            if (event.source !== win || event.origin !== win.location.origin) return;
            if (!data || data.source !== EXTENSION || data.id !== id) return;
            win.removeEventListener("message", onMessage);
            clearTimeout(timer);
            resolve({ ok: data.ok === true, result: data.result ?? null, error: data.ok === true ? null : String(data.error || "extension_error") });
        };
        win.addEventListener("message", onMessage);
        timer = setTimeout(() => {
            win.removeEventListener("message", onMessage);
            resolve({ ok: false, result: null, error: type === "hello" ? "extension_missing" : "extension_timeout" });
        }, timeoutMs);
        win.postMessage({ source: PLATFORM, id, type, payload }, win.location.origin);
    });
}

/** O que vai ao servidor depois de cada pedido à extensão (nunca bytes de ficheiros). */
export function observationFrom(response) {
    if (!response?.ok) return { error: String(response?.error || "extension_error").slice(0, 60) };
    const r = response.result || {};
    const snap = r.snapshot || r;
    const obs = {
        url: typeof snap.url === "string" ? snap.url : null,
        title: typeof snap.title === "string" ? snap.title.slice(0, 500) : null,
        text: typeof snap.text === "string" ? snap.text.slice(0, 20000) : null,
        // LF-100716: a extensão diz se correu na web inteira; sem isso o servidor aplica as regras da lista.
        web: snap.web === true,
        links: Array.isArray(snap.links) ? snap.links.slice(0, 300).map((l) => ({ n: l.n, text: String(l.text ?? "").slice(0, 120), href: typeof l.href === "string" ? l.href.slice(0, 2048) : null, kind: l.kind === "postback" ? "postback" : "href", ...(l.kind === "postback" && typeof l.target === "string" ? { target: l.target.slice(0, 200) } : {}) })) : [],
    };
    // LF-100715: the fields Mida may type into (label and kind, never a value) and whether the page asks for a login.
    obs.fields = Array.isArray(snap.fields) ? snap.fields.slice(0, 30).map((f) => ({ f: f.f, label: String(f.label ?? "").slice(0, 80), type: String(f.type ?? "text").slice(0, 20) })) : [];
    obs.login = snap.login === true;
    if (r.download && typeof r.download === "object") {
        obs.download = { filename: String(r.download.filename ?? "").slice(0, 200), size: Number(r.download.size) || 0, state: String(r.download.state ?? "") };
    }
    return obs;
}

/**
 * Conduz uma corrida até ao fim. `post(runId, path, body)` chama o servidor;
 * `send(type, payload)` a extensão; `onStatus(text)` mostra o passo;
 * `stopped()` diz se a pessoa carregou em «Parar» no widget.
 * `confirmOpen(url)` (LF-100716, t44 MED-2): numa corrida na web inteira a
 * pessoa vê «A Mida quer abrir: <URL completo>» e carrega em «Abrir»; resolve
 * true/false. Nada abre antes, e o URL aberto é exatamente o mostrado. Sem
 * confirmOpen, uma corrida na web inteira não abre (falha fechada). As corridas
 * de lista não mudam.
 * Resolve com a ação final do servidor ({type: 'done'|'stop', message, documents?}).
 */
export async function runBrowserTask(action, { post, send = sendToExtension, onStatus = () => {}, stopped = () => false, confirmOpen = async () => false, maxSteps = 40 }) {
    async function stopTask(message = "Parou o controlo do browser.") {
        await send("stop");
        const res = await post(action.run_id, "stop", {});
        return res?.action || { type: "stop", message };
    }

    const startUrl = action.start_url;
    if (action.web === true && (typeof startUrl !== "string" || (await confirmOpen(startUrl)) !== true)) {
        await post(action.run_id, "stop", {});
        return { type: "stop", message: "Não abri o site." };
    }

    const hello = await send("hello", {}, { timeoutMs: 1500 });
    if (!hello.ok) {
        return { type: "stop", message: "A extensão da Mida para o Chrome não está instalada ou ativa neste browser. Instale-a (Carregar expandida) e tente outra vez." };
    }
    onStatus(action.label ? `A abrir ${action.label}…` : "A abrir o portal da Real Vida…");
    // LF-100716 (TOConline): `allow` = os hosts com sessão que o servidor autorizou para esta pessoa (só na web inteira).
    // As corridas de lista não levam `allow` (o pedido à extensão não muda).
    const allow = (a) => (a.web === true ? { allow: Array.isArray(a.allow) ? a.allow.filter((h) => typeof h === "string") : [] } : {});
    let response = await send("start", { url: startUrl, hosts: action.hosts, allowPostback: action.allow_postback === true, web: action.web === true, ...allow(action) });
    for (let i = 0; i < maxSteps; i++) {
        if (stopped()) return stopTask();
        const res = await post(action.run_id, "step", { observation: observationFrom(response) });
        if (stopped()) return stopTask();

        const next = res?.action;
        if (!next || next.type === "done" || next.type === "stop") {
            await send("stop");
            return next || { type: "stop", message: "A tarefa terminou." };
        }
        if (next.type === "click") {
            onStatus(`A abrir «${next.label || "ligação"}»…`);
            response = await send("click", { n: next.n, allowPostback: next.allow_postback === true, hosts: next.hosts, web: next.web === true, ...allow(next) });
        } else if (next.type === "fetch") {
            onStatus(`A descarregar «${next.label || "documento"}»…`);
            response = await send("fetch", { n: next.n, allowPostback: next.allow_postback === true, hosts: next.hosts, web: next.web === true, ...allow(next) }, { timeoutMs: 90000 });
        } else if (next.type === "type") {
            // LF-100715: one field of the last snapshot; the extension never presses Enter nor submits.
            onStatus(`A escrever em «${next.label || "campo"}»…`);
            response = await send("type", { f: next.f, text: String(next.text ?? ""), hosts: next.hosts, web: next.web === true, ...allow(next) });
        } else if (next.type === "scroll") {
            onStatus("A percorrer a página…");
            response = await send("scroll", { direction: next.direction === "up" ? "up" : "down", hosts: next.hosts, web: next.web === true, ...allow(next) });
        } else if (next.type === "back") {
            onStatus("A voltar à página anterior…");
            response = await send("back", { hosts: next.hosts, web: next.web === true, ...allow(next) });
        } else {
            response = await send("snapshot");
        }
    }
    return stopTask("Cheguei ao limite de passos.");
}

/** O texto da resposta final da Mida no chat. */
/**
 * #1034 review: texto vindo de uma página (nome do ficheiro, texto da ligação)
 * não pode virar markdown ou HTML no chat. O servidor já o limpa; aqui é a
 * segunda barreira: fora os caracteres que fazem ligações, imagens ou HTML.
 */
export function plainPageText(text) {
    return String(text ?? "").replace(/[\[\]<>`\\]/g, " ").replace(/\s{2,}/g, " ").trim();
}

export function browserTaskSummary(final) {
    const lines = [String(final?.message || "Terminei.")];
    const docs = Array.isArray(final?.documents) ? final.documents : [];
    if (docs.length) {
        lines.push("", `Descarregado para o seu computador (pasta de transferências do Chrome)${final.policy_number ? `, apólice ${final.policy_number}` : ""}:`);
        // Sites públicos (LF-1676): o texto da ligação e o URL de origem de cada ficheiro.
        for (const d of docs) lines.push(`- ${d.label ? `${plainPageText(d.label)}: ` : ""}${plainPageText(d.name)}${d.source ? ` (origem: ${plainPageText(d.source)})` : ""}`);
    }
    return lines.join("\n");
}
