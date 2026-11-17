// LF-1560 — a local MOCK of the AT and SS Direta authenticated areas, built
// from the Phase A map's selectors, flows and PDF delivery styles. One
// node:http server per portal origin (127.0.0.1, random ports), sharing one
// scenario state. No network to the real portals, ever.
import http from 'node:http';

/** A tiny but well-formed PDF with `pages` pages. */
export function makePdf(label, pages = 1) {
    const objs = [];
    const kids = [];
    objs.push('<< /Type /Catalog /Pages 2 0 R >>');
    objs.push(null); // pages, filled below
    for (let i = 0; i < pages; i++) {
        const pageNo = 3 + i * 2;
        kids.push(`${pageNo} 0 R`);
        objs.push(`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents ${pageNo + 1} 0 R >>`);
        const stream = `BT /F1 12 Tf 20 100 Td (${label} ${i + 1}) Tj ET`;
        objs.push(`<< /Length ${stream.length} >>\nstream\n${stream}\nendstream`);
    }
    objs[1] = `<< /Type /Pages /Kids [${kids.join(' ')}] /Count ${pages} >>`;
    let out = '%PDF-1.4\n';
    const offsets = [];
    objs.forEach((o, i) => {
        offsets.push(out.length);
        out += `${i + 1} 0 obj\n${o}\nendobj\n`;
    });
    const xref = out.length;
    out += `xref\n0 ${objs.length + 1}\n0000000000 65535 f \n`;
    for (const off of offsets) out += `${String(off).padStart(10, '0')} 00000 n \n`;
    out += `trailer\n<< /Size ${objs.length + 1} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`;
    return Buffer.from(out, 'latin1');
}

export function defaultScenario() {
    return {
        nif: '999999990', // the logged-in taxpayer
        // How the AT certificate form shows the NIF. 'text' is the real portal
        // (05/11/2026: «<strong>Nº Contribuinte: </strong> NIF <br>», no field);
        // 'input' is the hidden field the first map assumed.
        atNifMarkup: 'text',
        // > 0: the NIF line is filled in by a script this long after load (the robot must wait for it)
        atNifDelayMs: 0,
        // the issue page as the robot may get it: 'hidden' = «Obter» present but not shown,
        // 'missing' = no «Obter» at all, the certificate already on «Consultar Certidões»
        issueObter: 'shown',
        listedIssued: null,
        atLoggedIn: true,
        ssLoggedIn: true,
        // AT
        irsYears: [2023, 2024],
        irsNoTable: false, // unexpected screen on the comprovativos page
        dadosPessoaisDetourOnce: false,
        domicilioActive: true,
        domicilioListed: true, // false: no Domicílio row at all
        certListBroken: false, // the results page without a table
        predialNegativaRefused: false,
        properties: [{ predioId: 111 }, { predioId: 222 }],
        cadernetasBeforeSessionEnds: null, // n: the AT session ends right after the n-th caderneta
        // SS
        ssDeclarationExpired: false,
        ssBlockerMs: 400,
    };
}

/**
 * The login fields at fixed positions (1280×800 viewport), so the streaming
 * tests can click them with normalised coordinates like a person would.
 */
export const LOGIN_FIELDS = `<input id="username" name="username" autocomplete="off" style="position:absolute;left:100px;top:100px;width:300px;height:30px">
  <input id="password" name="password" type="password" style="position:absolute;left:100px;top:160px;width:300px;height:30px">
  <button id="submitBtn" style="position:absolute;left:100px;top:220px;width:120px;height:30px">Autenticar</button>`;
export const LOGIN_POINTS = Object.freeze({ username: [250, 115], password: [250, 175], submit: [160, 235] });

// a page that keeps changing, so a screencast keeps sending frames while it is shown
const ANIMATE = "setInterval(() => { const t = document.getElementById('tick'); if (t) t.textContent = String(Date.now()); }, 30)";

const html = (title, body, script = '') =>
    `<!doctype html><html lang="pt"><head><meta charset="utf-8"><title>${title}</title></head><body>${body}${script ? `<script>${script}</script>` : ''}</body></html>`;

export async function startMockPortal(initial = {}) {
    const state = { ...defaultScenario(), ...initial };
    const requests = [];
    const issued = { N: 0, O: 0, '20': 0, ss: 0 };
    const servers = {};
    const hosts = {};

    const send = (res, status, body, headers = {}) => {
        res.writeHead(status, { 'content-type': 'text/html; charset=utf-8', 'cache-control': 'no-store', ...headers });
        res.end(body);
    };
    const pdf = (res, label, disposition, pages = 1) => {
        const headers = { 'content-type': 'application/pdf' };
        if (disposition) headers['content-disposition'] = disposition;
        send(res, 200, makePdf(label, pages), headers);
    };
    const redirect = (res, location) => send(res, 302, '', { location });
    const readBody = (req) =>
        new Promise((resolve) => {
            let b = '';
            req.on('data', (c) => (b += c));
            req.on('end', () => resolve(b));
        });
    const toAtLogin = (res, path) =>
        redirect(res, `${hosts.acesso}/loginRedirectForm?path=${encodeURIComponent(path)}&partID=PFIN`);

    const handlers = {
        // ---- acesso.gov.pt: login pages (never to be touched) + logout
        async acesso(req, res, u) {
            if (/login(Redirect)?Form/.test(u.pathname)) {
                if (req.method !== 'GET') state.loginFormPosted = true;
                return send(
                    res,
                    200,
                    html(
                        'Autenticação',
                        `<div role="tablist"><a role="tab">CC / CMD</a><a role="tab">NIF</a></div>
                         <form name="loginCCForm"></form>
                         <form name="loginForm" method="post" action="/v2/login">${LOGIN_FIELDS}</form>`,
                    ),
                );
            }
            // the HUMAN's login (fatia 2: typed through the stream). Records
            // what reached the portal so a test can prove the keystrokes
            // arrived — and that nothing on our side kept them.
            if (u.pathname === '/v2/login' && req.method === 'POST') {
                state.loginFormPosted = true;
                const body = new URLSearchParams(await readBody(req));
                state.humanLogins = [...(state.humanLogins || []), { portal: 'at', username: body.get('username'), password: body.get('password') }];
                // LF-100686: what the AT shows right after this login (once)
                const after = state.atAfterLogin;
                state.atAfterLogin = null;
                if (after === 'secondFactor') return redirect(res, `${hosts.acesso}/v2/segundoFator`);
                state.atLoggedIn = true;
                if (after === 'error404') return redirect(res, `${hosts.sitfiscal}/geral/erro`);
                if (after === 'backToLogin') return redirect(res, `${hosts.sitfiscal}/geral/sessaoPerdida`);
                if (after === 'dropToHome') return redirect(res, `${hosts.sitfiscal}/geral/sessaoLargada`);
                return redirect(res, `${hosts.sitfiscal}/geral/dashboard`);
            }
            // LF-100686: a second step on acesso.gov.pt itself (a code), which the client must see and answer
            if (u.pathname === '/v2/segundoFator' && req.method === 'POST') {
                await readBody(req);
                state.atLoggedIn = true;
                return redirect(res, `${hosts.sitfiscal}/geral/dashboard`);
            }
            if (u.pathname === '/v2/segundoFator') {
                state.secondFactorServedAt = Date.now();
                return send(
                    res,
                    200,
                    html(
                        'Código de confirmação',
                        `<p id="tick">0</p><form method="post" action="/v2/segundoFator">${LOGIN_FIELDS}</form>`,
                        ANIMATE,
                    ),
                );
            }
            if (u.pathname === '/logout') {
                state.atLoggedOut = true;
                state.atLoggedIn = false;
                return redirect(res, `${hosts.www}/at/html/index.html`);
            }
            if (req.method !== 'GET') state.loginFormPosted = true;
            return send(res, 404, 'nope');
        },

        // ---- irs.portaldasfinancas.gov.pt
        async irs(req, res, u) {
            if (!state.atLoggedIn) return toAtLogin(res, u.pathname);
            if (state.dadosPessoaisDetourOnce) {
                state.dadosPessoaisDetourOnce = false;
                return redirect(res, `${hosts.sitfiscal}/pessoal/contactos/dadosPessoais`);
            }
            if (u.pathname === '/comprovativo/obterComprovativoForm') {
                if (state.irsNoTable) return send(res, 200, html('Aviso', '<p>Serviço temporariamente indisponível.</p>'));
                const rows = state.irsYears
                    .map(
                        (y, i) =>
                            `<tr><td>ID-${i}</td><td>${y}</td><td>${y + 1}-05-01</td><td><button type="button" role="button" onclick="onClickCompLink('/comprovativo/obterComprovativo?t=' + Date.now() + '&declIDPdfComp=', 'e${i}', ${9000 + y})">Comprovativo</button></td></tr>`,
                    )
                    .join('');
                return send(
                    res,
                    200,
                    html(
                        'Obter Comprovativos',
                        `<table id="documentos"><thead><tr><th>Identificação</th><th>Ano</th><th>Data Receção</th><th>Comprovativo</th></tr></thead><tbody>${rows}</tbody></table>`,
                        `function onClickCompLink(base, el, id){ window.open(base + id, '_blank'); }`,
                    ),
                );
            }
            if (u.pathname === '/comprovativo/obterComprovativo') {
                state.irsDecl = u.searchParams.get('declIDPdfComp');
                return pdf(res, 'comprovativo', `inline; filename=comprovativo_${state.irsDecl}.pdf`);
            }
            if (u.pathname === '/app/consulta') {
                return send(
                    res,
                    200,
                    html(
                        'Consultar Declaração',
                        `<select id="ano"><option>Últimos 11</option></select><button id="pesquisarBtn" type="button">Pesquisar</button>
                         <table id="lista"><tbody></tbody></table>
                         <div id="modal" style="display:none"><h3>Detalhe da declaração de IRS</h3><a id="liq" target="_blank" title="Obter demonstração de liquidação de IRS">Número de liquidação</a></div>`,
                        `document.getElementById('pesquisarBtn').onclick = async () => {
                           const list = await (await fetch('/app/consulta/pesquisa')).json();
                           document.querySelector('#lista tbody').innerHTML = list.map(d =>
                             '<tr><td>' + d.ano + '</td><td><button type="button" onclick="initModalDetail(this)" data-detail=\\'' + JSON.stringify(d) + '\\'>Ver detalhe</button></td></tr>').join('');
                         };
                         function initModalDetail(b){ const d = JSON.parse(b.dataset.detail);
                           document.getElementById('liq').href = '/app/consulta/liquidacao?anoExercicio=' + d.ano + '&anoLiquidacao=' + (d.ano + 1) + '&tipoIR=4&numLiquidacao=' + d.num;
                           document.getElementById('modal').style.display = 'block'; }`,
                    ),
                );
            }
            if (u.pathname === '/app/consulta/pesquisa') {
                const list = state.irsYears.map((ano, i) => ({ ano, refFin: 'x', lote: i, num: 5000 + i }));
                return send(res, 200, JSON.stringify(list), { 'content-type': 'application/json' });
            }
            if (u.pathname === '/app/consulta/liquidacao') {
                state.liquidacaoYear = u.searchParams.get('anoExercicio');
                return pdf(res, 'liquidacao', 'inline; filename=DemonstracaoLiquidacao.pdf', 2);
            }
            return send(res, 404, 'nope');
        },

        // ---- sitfiscal: the «Dados de Contacto» detour
        async sitfiscal(req, res, u) {
            if (!state.atLoggedIn) return toAtLogin(res, u.pathname);
            if (u.pathname === '/geral/dashboard') return send(res, 200, html('Portal das Finanças', '<p>Bem-vindo</p>'));
            // LF-100686: the AT's own error page right after the login (a moving page, so the
            // screencast keeps producing frames while it is shown), then on to the dashboard
            if (u.pathname === '/geral/erro') {
                state.errorPageServedAt = Date.now();
                return send(
                    res,
                    404,
                    html('HTTP Status 404', '<h1>HTTP Status 404 – Not Found</h1><p id="tick">0</p>', `${ANIMATE};setTimeout(() => { location.href = '/geral/dashboard'; }, ${state.atErrorMs || 1500});`),
                );
            }
            // LF-100686: the portal drops the new session and sends the client back to the login
            if (u.pathname === '/geral/sessaoPerdida') {
                state.atLoggedIn = false;
                return send(res, 200, html('Portal das Finanças', '<p id="tick">0</p>', `${ANIMATE};setTimeout(() => { location.href = '/geral/dashboard'; }, 800);`));
            }
            // LF-100686: the portal drops the new session to its public home (not to the login form)
            if (u.pathname === '/geral/sessaoLargada') {
                state.atLoggedIn = false;
                return send(res, 200, html('Portal das Finanças', '<p id="tick">0</p>', `${ANIMATE};setTimeout(() => { location.href = '${hosts.www}/at/html/index.html'; }, 800);`));
            }
            if (u.pathname === '/pessoal/contactos/dadosPessoais') {
                return send(
                    res,
                    200,
                    html('Dados de Contacto', '<p>Email CONFIRMADO</p><button id="alterar" onclick="window.alterarClicked=1">ALTERAR DADOS</button>'),
                );
            }
            return send(res, 404, 'nope');
        },

        // ---- www.portaldasfinancas.gov.pt: certificates
        async www(req, res, u) {
            if (u.pathname === '/at/html/index.html') return send(res, 200, html('Portal', '<p>Sessão terminada</p>'));
            if (!state.atLoggedIn) return toAtLogin(res, u.pathname);
            if (u.pathname === '/emissaoCertidaoForm.action') return redirect(res, '/pt/emissaoCertidaoForm.action');
            if (u.pathname === '/pt/emissaoCertidaoForm.action') {
                const opts = [['L', 'Liquidação de IRS'], ['N', 'Dívida e Não Dívida'], ['O', 'Domicílio Fiscal (Morada)'], ['20', 'Predial Negativa'], ['21', 'Predial']]
                    .map(([v, t]) => `<option value="${v}">${t}</option>`)
                    .join('');
                return send(
                    res,
                    200,
                    html(
                        'Portal das Finanças - Efectuar Pedido',
                        `<div class="blueBoxIn"><br><strong>Nº Contribuinte: </strong> <span id="nifValue">${state.atNifMarkup === 'text' && !state.atNifDelayMs ? state.nif : ''}</span> <br></div>
                         <form name="main" action="emissaoCertidaoCheck.action" method="get">${state.atNifMarkup === 'input' ? `<input type="hidden" name="nif" value="${state.nif}">` : ''}
                         <select id="tipoCertidao" name="tipoCertidao" onchange="display(this)"><option value="">--</option>${opts}</select>
                         <input id="ano" name="ano" style="display:none"><button id="confirmarBtn" type="submit">Confirmar</button></form>`,
                        'function display(){}' + (state.atNifMarkup === 'text' && state.atNifDelayMs ? `;setTimeout(function(){document.getElementById('nifValue').textContent='${state.nif}';}, ${Number(state.atNifDelayMs)});` : ''),
                    ),
                );
            }
            if (u.pathname === '/pt/emissaoCertidaoCheck.action') {
                const t = u.searchParams.get('tipoCertidao');
                if (t === '20' && state.predialNegativaRefused) {
                    return send(res, 200, html('Aviso', '<p>Não é possível emitir a certidão pedida.</p>'));
                }
                return redirect(res, `/pt/emissaoCertidao.action?tipoCertidao=${encodeURIComponent(t)}`);
            }
            if (u.pathname === '/pt/emissaoCertidao.action') {
                const t = u.searchParams.get('tipoCertidao');
                if (state.issueObter === 'missing') {
                    state.listedIssued = t;
                    return send(res, 200, html('Identificação do Sujeito Passivo', '<p>Pedido registado.</p><form name="pesquisa"></form>'));
                }
                const hide = state.issueObter === 'hidden' ? ' style="display:none"' : '';
                return send(
                    res,
                    200,
                    html(
                        'Identificação do Sujeito Passivo',
                        `<p>NIF: 999999990 Nome: CONTRIBUINTE TESTE</p>
                         <form name="doc" id="doc" action="consultaCertidao.action" method="post" target="_blank">
                           <input type="hidden" name="nif" value="${state.nif}"><input type="hidden" name="tipoCertidao" value="${t}"><input type="hidden" name="certidaoId" value=""></form>
                         <!-- the real page (05/11/2026): «Obter» belongs to form «doc» but sits outside it in the DOM -->
                         <input type="submit" form="doc" id="obterBtn" name="obterBtn" value="Obter"${hide}>`,
                    ),
                );
            }
            if (u.pathname === '/pt/consultaCertidao.action' && req.method === 'POST') {
                const body = new URLSearchParams(await readBody(req));
                const t = body.get('tipoCertidao');
                issued[t] = (issued[t] || 0) + 1;
                return pdf(res, `certidao ${t}`, null); // no Content-Disposition, like the real one
            }
            if (u.pathname === '/pt/consultaCertidao.action' && req.method === 'GET') {
                state.fetchedExisting = u.searchParams.get('tipoCertidao');
                return pdf(res, `certidao existente ${state.fetchedExisting}`, null);
            }
            if (u.pathname === '/consultaCertidoesForm.action') return redirect(res, '/pt/consultaCertidoesForm.action');
            if (u.pathname === '/pt/consultaCertidoesForm.action') {
                state.certFormSeen = true; // the list only answers after the form (hypothesis of the live run, 30/10)
                return send(
                    res,
                    200,
                    html(
                        'Consultar Certidões',
                        `<form name="consultaCertidoes" action="consultaCertidoes.action" method="get">
                           <select name="tipoCertidao"><option value="">Todas</option><option value="O">Domicílio Fiscal</option></select>
                           <select name="estado"><option value="">Todos</option><option value="A">Activa</option><option value="E">Expirada</option></select>
                           <input name="dataInicial" value=""><input name="dataFinal" value="">
                           <input type="submit" name="continuarButton" value="Continuar"></form>`,
                    ),
                );
            }
            if (u.pathname === '/pt/consultaCertidoes.action') {
                if (state.certListBroken) return send(res, 200, html('Consultar Certidões', '<p>Pedido inválido.</p>'));
                const all = [['21', 'Expirada', 'C1']];
                if (state.domicilioListed) all.push(['O', state.domicilioActive ? 'Activa' : 'Expirada', 'C2']);
                if (state.listedIssued) all.push([state.listedIssued, 'Activa', 'C3']);
                // reached without the form: an empty list
                const rows = (state.certFormSeen ? all : [])
                    .map(
                        ([t, e, id]) =>
                            `<tr><td>Tipo ${t}</td><td>${e}</td><td>2026-10-01</td><td><a href="consultaInfoCertidao.action?certidaoId=${id}">+Info</a></td><td><a target="_blank" href="consultaCertidao.action?nif=999999990&certidaoId=${id}&tipoCertidao=${t}">Obter</a></td></tr>`,
                    )
                    .join('');
                return send(
                    res,
                    200,
                    html(
                        'Consultar Certidões',
                        `<table><thead><tr><th>TIPO</th><th>ESTADO</th><th>DATA</th><th></th><th></th></tr></thead><tbody>${rows}</tbody></table>`,
                    ),
                );
            }
            return send(res, 404, 'nope');
        },

        // ---- imoveis.portaldasfinancas.gov.pt: Angular-like list
        async imoveis(req, res, u) {
            if (!state.atLoggedIn) return toAtLogin(res, u.pathname);
            if (u.pathname === '/matrizesinter/web/consultar-patrimonio-predial') {
                return send(
                    res,
                    200,
                    html(
                        'Património Predial',
                        `<h2>PATRIMÓNIO PREDIAL / CADERNETAS</h2><table><tbody id="rows"></tbody></table>
                         <div id="modal" style="display:none"><p>Obter Caderneta Predial Urbana</p>
                           <button id="cad" type="button" ng-click="$ctrl.obterCaderneta($ctrl.res.predioId)">CADERNETA</button>
                           <button type="button" ng-click="$ctrl.obterDeclaracaoVigenciaUrbano(predioId)">COMPROVATIVO</button></div>`,
                        `fetch('/matrizesinter/api/patrimonio').then(r => r.json()).then(list => {
                           document.getElementById('rows').innerHTML = list.map(p =>
                             '<tr><td>' + p.predioId + '</td><td><button type="button" ng-click="$ctrl.obterCadernetaPredial(res)" onclick="openModal(' + p.predioId + ')">Caderneta</button></td></tr>').join('');
                         });
                         function openModal(id){ document.getElementById('cad').onclick = () => window.open('/matrizesinter/web/caderneta/' + id + '?', '_blank');
                           document.getElementById('modal').style.display = 'block'; }`,
                    ),
                );
            }
            if (u.pathname === '/matrizesinter/api/patrimonio') {
                return send(res, 200, JSON.stringify(state.properties), { 'content-type': 'application/json' });
            }
            if (u.pathname.startsWith('/matrizesinter/web/caderneta/')) {
                state.cadernetasServed = (state.cadernetasServed || 0) + 1;
                if (state.cadernetasBeforeSessionEnds !== null && state.cadernetasServed >= state.cadernetasBeforeSessionEnds) {
                    state.atLoggedIn = false;
                }
                return pdf(res, 'caderneta', 'inline; filename="caderneta".pdf');
            }
            return send(res, 404, 'nope');
        },

        // ---- www.seg-social.pt: PrimeFaces-like page with a FRAW blocker
        async ss(req, res, u) {
            if (u.pathname === '/ptss/caslogout') {
                state.ssLoggedOut = true;
                state.ssLoggedIn = false;
                return send(res, 200, html('Segurança Social', '<p>Sessão terminada</p>'));
            }
            if (u.pathname === '/sso/login' && req.method === 'POST') {
                const body = new URLSearchParams(await readBody(req));
                state.humanLogins = [...(state.humanLogins || []), { portal: 'ss', username: body.get('username'), password: body.get('password') }];
                state.ssLoggedIn = true;
                return redirect(res, '/ptss/pssd/home');
            }
            if (u.pathname === '/sso/login') {
                return send(res, 200, html('Segurança Social Direta - Autenticação', `<form id="credentials" method="post" action="/sso/login">${LOGIN_FIELDS}</form>`));
            }
            if (u.pathname === '/ptss/pssd/home') {
                if (!state.ssLoggedIn) return redirect(res, '/sso/login');
                // the real home (05/11/2026) shows the NISS, never the NIF
                return send(res, 200, html('Segurança Social Direta', `<p>Visão integrada</p><p>NISS: 12345678901</p>`));
            }
            // Perfil > Dados pessoais > «Obter comprovativo de contactos»: where the real SS Direta shows the NIF
            if (u.pathname === '/ptss/id/contactos-base/dados-identificacao') {
                if (!state.ssLoggedIn) return redirect(res, '/sso/login');
                if (!u.searchParams.get('dswid')) return redirect(res, '/ptss/id/contactos-base/dados-identificacao?dswid=-1234');
                return send(res, 200, html('Dados de identificação', `<dl><dt>NISS</dt><dd>12345678901</dd><dt>NIF</dt><dd>${state.nif}</dd></dl>`));
            }
            if (u.pathname === '/ptss/ascd/pesquisa-entidade' && req.method === 'POST') {
                const body = new URLSearchParams(await readBody(req));
                if (body.get('action') === 'nova') {
                    issued.ss += 1;
                    state.ssDeclarationExpired = false;
                }
                return send(res, 200, '<partial-response/>', { 'content-type': 'text/xml' });
            }
            if (u.pathname === '/ptss/ascd/pesquisa-entidade') {
                if (!state.ssLoggedIn) {
                    return send(
                        res,
                        200,
                        html(
                            'Segurança Social Direta',
                            `<div class="ui-dialog" role="dialog"><span>Sessão expirada</span>
                             <a href="javascript:FRAW.sessionIsExpired()">OK</a><a href="javascript:FRAW.resetSessionByHuman(event)">Prolongar sessão</a></div>`,
                        ),
                    );
                }
                const expired = state.ssDeclarationExpired;
                return send(
                    res,
                    200,
                    html(
                        'Pedir declaração',
                        `<div id="frawPageBlocker" style="position:fixed;inset:0;background:#0003;display:block"></div>
                         <form id="ascdFormularioPesquisa">
                           <article id="expired" style="display:${expired ? 'block' : 'none'}"><p>A resposta ao seu último pedido já passou o prazo de validade.</p>
                             <button type="button" id="ascdFormularioPesquisa:obterNovaDSCBtn">Obter nova declaração</button></article>
                           <article id="valid" style="display:${expired ? 'none' : 'block'}"><p>Regularizada</p>
                             <button type="button" id="ascdFormularioPesquisa:cardCidadaoRegVerDeclaracao">Ver declaração</button>
                             <button type="button" id="ascdFormularioPesquisa:cardCidadaoRegVerDeclaracaoInt">Ver declaração internacional</button></article>
                         </form>`,
                        `const blocker = document.getElementById('frawPageBlocker');
                         const block = (ms) => new Promise(r => { blocker.style.display = 'block'; setTimeout(() => { blocker.style.display = 'none'; r(); }, ms); });
                         block(${state.ssBlockerMs});
                         document.getElementById('ascdFormularioPesquisa:obterNovaDSCBtn').onclick = async () => {
                           const p = fetch(location.pathname, { method: 'POST', body: new URLSearchParams({ action: 'nova' }) });
                           await block(${state.ssBlockerMs}); await p;
                           document.getElementById('expired').style.display = 'none'; document.getElementById('valid').style.display = 'block'; };
                         document.getElementById('ascdFormularioPesquisa:cardCidadaoRegVerDeclaracao').onclick = async () => {
                           await fetch(location.pathname, { method: 'POST', body: new URLSearchParams({ action: 'ver' }) });
                           location.href = '/ptss/fraw/download/77777/20261030_120000_77777.pdf?dswid=1'; };`,
                    ),
                );
            }
            if (u.pathname.startsWith('/ptss/fraw/download/')) {
                return pdf(res, 'declaracao ss', 'attachment; filename="declaracao.pdf"');
            }
            return send(res, 404, 'nope');
        },
    };

    for (const key of ['acesso', 'irs', 'sitfiscal', 'www', 'imoveis', 'ss']) {
        const server = http.createServer(async (req, res) => {
            const u = new URL(req.url, 'http://127.0.0.1');
            if (u.pathname === '/favicon.ico') return send(res, 404, '');
            requests.push({ host: key, method: req.method, path: u.pathname });
            try {
                await handlers[key](req, res, u);
            } catch (e) {
                send(res, 500, String(e));
            }
        });
        await new Promise((r) => server.listen(0, '127.0.0.1', r));
        servers[key] = server;
        hosts[key] = `http://127.0.0.1:${server.address().port}`;
    }
    hosts.ssSso = hosts.ss;

    return {
        hosts,
        state,
        requests,
        issued,
        async close() {
            await Promise.all(
                Object.values(servers).map(
                    (s) =>
                        new Promise((r) => {
                            s.close(r);
                            s.closeAllConnections(); // Chrome keeps connections alive
                        }),
                ),
            );
        },
    };
}
