// Server-rendered admin pages (behind HTTP basic auth).
import fs from 'node:fs';
import * as store from './store.js';
import { bestTranscript, transcriptText } from './report.js';

const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

const STATUS_PT = {
    created: 'a criar', ready: 'agendada', joining_call: 'a entrar', in_waiting_room: 'sala de espera',
    in_call_not_recording: 'na chamada (sem gravar)', in_call_recording: 'na chamada (a gravar)',
    recording_permission_allowed: 'gravação autorizada', recording_permission_denied: 'gravação recusada',
    call_ended: 'chamada terminada', scheduled: 'agendada', cancelled: 'cancelada', done: 'terminada', fatal: 'erro', error: 'erro',
};

const layout = (title, body) => `<!doctype html><html lang="pt-PT"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>${esc(title)}</title><style>
:root{--bg:#f6f5f2;--card:#fff;--ink:#1d1d1f;--mute:#6b6b70;--line:#e3e1dc;--acc:#0f5c4d;--warn:#a33}
@media (prefers-color-scheme:dark){:root{--bg:#121314;--card:#1c1d1f;--ink:#ececec;--mute:#9a9aa0;--line:#2c2d30;--acc:#5cc2a8;--warn:#f08080}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 system-ui,-apple-system,Segoe UI,sans-serif}
main{max-width:960px;margin:0 auto;padding:24px 16px 64px}h1{font-size:22px;margin:0 0 4px}h2{font-size:17px;margin:28px 0 8px}
.sub{color:var(--mute);margin:0 0 20px}.card{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:16px;margin:12px 0}
input[type=url],input[type=text],input[type=datetime-local]{width:100%;padding:10px;border:1px solid var(--line);border-radius:8px;background:var(--bg);color:var(--ink);font:inherit}
button,.btn{display:inline-block;padding:8px 14px;border-radius:8px;border:1px solid var(--acc);background:var(--acc);color:#fff;font:inherit;cursor:pointer;text-decoration:none}
button.ghost,.btn.ghost{background:transparent;color:var(--acc)}button.warn{background:var(--warn);border-color:var(--warn)}
form.inline{display:inline}.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:10px}
table{width:100%;border-collapse:collapse}td,th{text-align:left;padding:8px 6px;border-bottom:1px solid var(--line);vertical-align:top}
th{color:var(--mute);font-weight:500;font-size:13px}.pill{font-size:12px;padding:2px 8px;border-radius:99px;border:1px solid var(--line);white-space:nowrap}
pre{white-space:pre-wrap;background:var(--bg);border:1px solid var(--line);border-radius:8px;padding:12px;font-size:13px;max-height:520px;overflow:auto}
a{color:var(--acc)}label{font-size:14px}.mute{color:var(--mute);font-size:13px}ul{margin:4px 0 0;padding-left:20px}
</style></head><body><main>${body}</main>
<script>if(document.querySelector('[data-autorefresh]'))setInterval(()=>{const a=document.activeElement;if(a&&a.tagName==='INPUT')return;if([...document.querySelectorAll('input[type=text],input[type=url]')].some(i=>i.value))return;location.reload()},15000);</script></body></html>`;

export function homePage(meetings, settings, kbCount, inv = { enabled: false }) {
    const rows = meetings.sort((a, b) => (b.createdAt || '').localeCompare(a.createdAt || '')).map((m) => `<tr>
<td><a href="/meetings/${m.sid}">${esc(new Date(m.createdAt).toLocaleString('pt-PT', { timeZone: 'Europe/Lisbon' }))}</a></td>
<td style="word-break:break-all">${esc(m.meetingUrl)}</td>
<td><span class="pill">${esc(STATUS_PT[m.status] || m.status || '?')}</span></td>
<td>${m.reportAt ? '<a href="/meetings/' + m.sid + '">ata</a>' : '<span class="mute">—</span>'}</td></tr>`).join('');
    const live = meetings.some((m) => !['done', 'fatal', 'error'].includes(m.status));
    return layout('Mida nas reuniões', `<h1>Mida nas reuniões</h1><p class="sub">Protótipo LF-100505 · a Mida entra na reunião, grava, transcreve, responde quando lhe dizem «Mida, …» e escreve a ata.</p>
<div class="card"><form method="post" action="/meetings">
<label for="u">Link da reunião (Zoom, Google Meet ou Teams)</label>
<input id="u" type="url" name="meetingUrl" required placeholder="https://us02web.zoom.us/j/...">
<div class="row"><label><input type="checkbox" name="gpu" value="1" checked> Avatar 3D (máquina com GPU, ~1,50 $/h; sem isto mostra o retrato 2D)</label></div>
<div class="row"><label><input type="checkbox" name="proactive" value="1" ${settings.proactiveDefault ? 'checked' : ''}> Sugestões no chat quando for mesmo pertinente</label></div>
<div class="row"><button type="submit">Enviar a Mida</button><span class="mute">Base de conhecimento: ${kbCount} excertos (produtos Real Vida + manual geral).</span></div>
</form></div>
${invitesSection(inv)}
<h2>Reuniões</h2>${rows ? `<div class="card"><table><tr><th>Criada</th><th>Reunião</th><th>Estado</th><th>Ata</th></tr>${rows}</table></div>` : '<p class="mute">Ainda nenhuma.</p>'}
<div class="card"><form method="post" action="/settings" class="row"><label><input type="checkbox" name="proactiveDefault" value="1" ${settings.proactiveDefault ? 'checked' : ''}> Sugestões pertinentes no chat ligadas por omissão</label><button class="ghost" type="submit">Guardar</button></form></div>
${live ? '<span data-autorefresh></span>' : ''}`);
}

export function meetingPage(m) {
    const report = store.readJson(m.sid, 'report.json');
    const { lines, source, counts } = bestTranscript(m.sid, m);
    // LF-101018: latency rows (kind 'timing') are for measuring, not for this list.
    const decisions = store.readJsonl(m.sid, 'decisions.jsonl').filter((d) => d.kind !== 'timing').slice(-60).reverse();
    const hasRec = m.recording && fs.existsSync(store.file(m.sid, m.recording));
    const active = !['done', 'fatal', 'error', 'call_ended'].includes(m.status);
    const li = (xs) => (xs?.length ? `<ul>${xs.map((x) => `<li>${esc(x)}</li>`).join('')}</ul>` : '<p class="mute">(nenhuma)</p>');
    const tasks = report?.tarefas?.length
        ? `<table><tr><th>Tarefa</th><th>Responsável</th><th>Prazo</th></tr>${report.tarefas.map((t) => `<tr><td>${esc(t.tarefa)}</td><td>${esc(t.responsavel || '—')}</td><td>${esc(t.prazo || '—')}</td></tr>`).join('')}</table>`
        : '<p class="mute">(nenhuma)</p>';
    const reportHtml = report ? `<div class="card"><h2 style="margin-top:0">${esc(report.titulo)}</h2>
<p class="mute">Gerada ${esc(new Date(report.generatedAt).toLocaleString('pt-PT', { timeZone: 'Europe/Lisbon' }))} · ${esc(report.trigger || '')} · fonte: ${esc(report.source)} · ${report.lines} linhas</p>
<h3>Participantes</h3>${li(report.participantes)}<h3>Resumo</h3><p>${esc(report.resumo)}</p><h3>Decisões</h3>${li(report.decisoes)}
<h3>Tarefas</h3>${tasks}<h3>Questões em aberto</h3>${li(report.questoes_em_aberto)}
<div class="row"><a class="btn ghost" href="/meetings/${m.sid}/ata.md">Descarregar ata (.md)</a></div></div>` : `<p class="mute">Ainda sem ata${m.reportStatus ? ' (' + esc(m.reportStatus) + ')' : ''}.</p>`;

    return layout('Reunião · Mida', `<p><a href="/">← Reuniões</a></p><h1>Reunião</h1>
<p class="sub" style="word-break:break-all">${esc(m.meetingUrl)}<br>Estado: <b>${esc(STATUS_PT[m.status] || m.status)}</b>${m.subCode ? ' (' + esc(m.subCode) + ')' : ''} · bot ${esc(m.botId || '—')} · ${m.gpu ? 'avatar 3D' : 'retrato 2D'} · Mida ${m.muted ? '<b>em silêncio</b>' : 'pode falar'} · sugestões no chat ${m.proactive ? 'ligadas' : 'desligadas'}</p>
${m.error ? `<div class="card" style="border-color:var(--warn)"><b>Erro:</b> <pre>${esc(m.error)}</pre></div>` : ''}
<div class="card"><div class="row">
<form class="inline" method="post" action="/meetings/${m.sid}/report"><button>Gerar ata agora</button></form>
<form class="inline" method="post" action="/meetings/${m.sid}/mute"><button class="ghost">${m.muted ? 'Deixar falar' : 'Silenciar'}</button></form>
<form class="inline" method="post" action="/meetings/${m.sid}/proactive"><button class="ghost">${m.proactive ? 'Desligar sugestões' : 'Ligar sugestões'}</button></form>
${active && m.botId ? `<form class="inline" method="post" action="/meetings/${m.sid}/leave" onsubmit="return confirm('Tirar a Mida da reunião?')"><button class="warn">Tirar da reunião</button></form>` : ''}
${hasRec ? `<a class="btn ghost" href="/meetings/${m.sid}/recording">Gravação (.mp4)</a>` : ''}
</div>
<form method="post" action="/meetings/${m.sid}/say" class="row"><input type="text" name="text" placeholder="Fazer a Mida dizer… (teste)" style="flex:1;min-width:200px"><button class="ghost">Dizer</button></form>
<form method="post" action="/meetings/${m.sid}/simulate" class="row"><input type="text" name="speaker" placeholder="Orador" style="width:140px"><input type="text" name="text" placeholder="Simular frase dita (ex.: Mida, o que cobre o seguro de saúde?)" style="flex:1;min-width:200px"><button class="ghost">Simular</button></form>
</div>
<h2>Ata</h2>${reportHtml}
<h2>Transcrição <span class="mute">(${esc(source)} · live ${counts.live}, Recall ${counts.recallRealtime}/${counts.recallFinal}, Mida ${counts.mida})</span></h2>
<div class="row" style="margin:0 0 6px"><a href="/meetings/${m.sid}/transcript.txt">Descarregar transcrição (.txt)</a></div>
<pre>${esc(transcriptText(lines)) || '(vazia)'}</pre>
<h2>Decisões da Mida <span class="mute">(últimas 60)</span></h2>
<pre>${esc(decisions.map((d) => `${d.at.slice(11, 19)} ${d.kind.padEnd(15)} ${d.speaker ? d.speaker + ' · ' : ''}${d.reason || ''}${d.text ? ' · «' + d.text + '»' : ''}${d.message ? ' · ' + d.message : ''}`).join('\n')) || '(nenhuma)'}</pre>
${active ? '<span data-autorefresh></span>' : ''}`);
}

const INV_PT = { pending: 'à espera da hora', scheduled: 'bot agendado', joining: 'a entrar', cancelled: 'cancelada', expired: 'expirou', error: 'erro' };
const lisbon = (iso) => (iso ? new Date(iso).toLocaleString('pt-PT', { timeZone: 'Europe/Lisbon', dateStyle: 'short', timeStyle: 'short' }) : '—');

function invitesSection(inv) {
    if (!inv.enabled) return '<h2>Convites</h2><p class="mute">Caixa de convites não configurada.</p>';
    const st = inv.state, imap = st.imap || {};
    const list = Object.values(st.invites || {}).sort((a, b) => (b.start || '').localeCompare(a.start || '')).slice(0, 30);
    const rows = list.map((i) => {
        const m = i.sid ? inv.meetings[i.sid] : null;
        const status = m && !['scheduled', 'created'].includes(m.status) ? (STATUS_PT[m.status] || m.status) : (INV_PT[i.status] || i.status);
        const canCancel = ['pending', 'scheduled', 'joining'].includes(i.status) && !(m && ['done', 'fatal', 'cancelled'].includes(m.status));
        return `<tr><td>${esc(i.subject)}<br><span class="mute">${esc(i.organizer)}</span></td><td>${esc(lisbon(i.start))}</td>
<td style="word-break:break-all"><span class="pill">${esc(i.platform)}</span> <a href="${esc(i.url)}" rel="noreferrer">link</a>${i.sid ? ` · <a href="/meetings/${esc(i.sid)}">reunião</a>` : ''}</td>
<td><span class="pill">${esc(status)}</span>${i.error ? '<br><span class="mute">' + esc(i.error.slice(0, 120)) + '</span>' : ''}</td>
<td>${canCancel ? `<form class="inline" method="post" action="/invites/cancel" onsubmit="return confirm('Cancelar a ida da Mida a esta reunião?')"><input type="hidden" name="key" value="${esc(i.key)}"><button class="ghost">Cancelar</button></form>` : ''}</td></tr>`;
    }).join('');
    const health = imap.stopped
        ? `<span style="color:var(--warn)"><b>Parado</b>: ${esc(imap.lastError || '')}. Rever credencial e persistência antes de reativar.</span>`
        : imap.lastError ? `<span style="color:var(--warn)">Último erro: ${esc(imap.lastError)}</span>` : `OK · última leitura ${esc(lisbon(imap.lastOk))}`;
    const recent = (st.log || []).slice(-8).reverse().map((l) => `${l.at.slice(5, 16).replace('T', ' ')} ${l.kind.padEnd(12)} ${l.reason}`).join('\n');
    return `<h2>Convites</h2>
<div class="card"><p class="mute" style="margin-top:0">Host: ${esc(imap.host || '—')} · Caixa: ${health} · Próxima tentativa: ${esc(lisbon(imap.nextAttempt))}</p>
${rows ? `<table><tr><th>Reunião</th><th>Início</th><th>Link</th><th>Estado</th><th></th></tr>${rows}</table>` : '<p class="mute">Ainda nenhum convite aceite.</p>'}
${recent ? `<details><summary class="mute">Últimas decisões da caixa</summary><pre>${esc(recent)}</pre></details>` : ''}</div>`;
}
