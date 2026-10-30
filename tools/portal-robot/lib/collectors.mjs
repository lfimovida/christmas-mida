// LF-1560 — one collector per document, following the Phase A map
// (/root/Shared/lf1560-mapa-portais.md). Each returns a list of parts
// ({ buf } or { status, note }); most documents have one part, the
// caderneta predial has one per property.
//
// Rules every collector follows:
//  - it navigates straight to the document's URL, never through menus;
//  - the only clicks are the ones the map names for that document;
//  - anything it does not recognise is `unexpected_screen` (stop, no
//    exploring); issuing something new needs ctx.allowIssue.
import { appears, capturePdf, open, settle, stop, waitFraw } from './session.mjs';

const notAvailable = (note) => [{ status: 'not_available', note }];

/** Index of the row to use: the requested year, else the most recent. */
function pickYear(years, wanted) {
    let best = -1;
    years.forEach((y, i) => {
        if (!Number.isFinite(y)) return;
        if (wanted) {
            if (y === wanted && best < 0) best = i;
        } else if (best < 0 || y > years[best]) {
            best = i;
        }
    });
    return best;
}

// AT 1 — IRS proof of filing: table#documentos, «Comprovativo» opens a popup with the PDF.
async function atIrs(ctx) {
    const { page, hosts, timeouts } = ctx;
    await open(ctx, `${hosts.irs}/comprovativo/obterComprovativoForm`);
    const table = page.locator('table#documentos');
    if (!(await appears(table, timeouts.element))) throw stop('unexpected_screen', 'no_documents_table');

    const rows = table.locator('tr').filter({ has: page.getByRole('button', { name: 'Comprovativo' }) });
    const n = await rows.count();
    if (n === 0) return notAvailable('no_filings');
    const years = [];
    for (let i = 0; i < n; i++) {
        const cell = rows.nth(i).locator('td').nth(1);
        years.push(parseInt(((await cell.textContent().catch(() => '')) || '').trim(), 10));
    }
    const idx = pickYear(years, ctx.year);
    if (idx < 0) return notAvailable('year_not_found');

    const button = rows.nth(idx).getByRole('button', { name: 'Comprovativo' });
    const pdf = await capturePdf(ctx, () => button.click(), {
        match: (u) => u.origin === hosts.irs && u.pathname.endsWith('/comprovativo/obterComprovativo'),
    });
    return [{ buf: pdf.buf }];
}

// AT 2 — IRS tax assessment: search, «Ver detalhe» modal, link with target=_blank.
async function atLiquidacao(ctx) {
    const { page, hosts, timeouts } = ctx;
    await open(ctx, `${hosts.irs}/app/consulta`);
    const search = page.locator('#pesquisarBtn');
    if (!(await appears(search, timeouts.element))) throw stop('unexpected_screen', 'no_search_button');

    const searched = page
        .waitForResponse((r) => new URL(r.url()).pathname.endsWith('/app/consulta/pesquisa'), { timeout: timeouts.element })
        .catch(() => null);
    await search.click();
    await searched;
    await settle(ctx);

    const details = page.getByRole('button', { name: 'Ver detalhe' });
    if (!(await appears(details.first(), timeouts.element))) return notAvailable('no_declarations');
    const n = await details.count();
    const years = [];
    for (let i = 0; i < n; i++) {
        let year = NaN;
        try {
            year = parseInt(JSON.parse((await details.nth(i).getAttribute('data-detail')) || '{}').ano, 10);
        } catch {
            /* no usable data-detail: the row is skipped */
        }
        years.push(year);
    }
    let idx = pickYear(years, ctx.year);
    if (idx < 0 && !ctx.year) idx = 0;
    if (idx < 0) return notAvailable('year_not_found');

    await details.nth(idx).click();
    const link = page.locator('a[title="Obter demonstração de liquidação de IRS"]').filter({ visible: true }).first();
    if (!(await appears(link, timeouts.element))) return notAvailable('no_assessment');

    const pdf = await capturePdf(ctx, () => link.click(), {
        match: (u) => u.origin === hosts.irs && u.pathname.endsWith('/app/consulta/liquidacao'),
    });
    return [{ buf: pdf.buf }];
}

/**
 * AT 3/4 — an ACTIVE certificate of `tipo` already on «Consultar Certidões».
 * Returns null when there is none (or the list is not there): the caller
 * decides whether a new one may be issued.
 */
async function atActiveCertificate(ctx, tipo) {
    const { page, hosts, timeouts } = ctx;
    await open(
        ctx,
        `${hosts.www}/pt/consultaCertidoes.action?tipoCertidao=&estado=&dataInicial=&dataFinal=&continuarButton=Continuar`,
    );
    const links = page.locator(`a[href*="consultaCertidao.action"][href*="tipoCertidao=${tipo}"]`);
    if (!(await appears(links.first(), Math.min(timeouts.element, 5000)))) return null;
    const n = await links.count();
    for (let i = 0; i < n; i++) {
        const href = (await links.nth(i).getAttribute('href')) || '';
        // the tipo must be exactly this one (tipoCertidao=O, not tipoCertidao=O2…)
        if (!new RegExp(`[?&]tipoCertidao=${tipo}(&|$)`).test(href)) continue;
        const row = links.nth(i).locator('xpath=ancestor::tr[1]');
        // the ESTADO cell reads «Activa» (A); compared cell by cell, never logged
        const cells = await row.locator('td').allTextContents().catch(() => []);
        if (!cells.some((c) => /^a(c)?tiva$/i.test(c.trim()))) continue;
        const link = links.nth(i);
        const pdf = await capturePdf(ctx, () => link.click(), {
            match: (u) => u.origin === hosts.www && u.pathname.endsWith('/consultaCertidao.action'),
        });
        return [{ buf: pdf.buf, note: 'existing_certificate' }];
    }
    return null;
}

/** AT 3/5/6 — issue a certificate: form → emissaoCertidao → POST target=_blank, PDF inline. */
async function atIssueCertificate(ctx, tipo) {
    const { page, hosts, timeouts } = ctx;
    await open(ctx, `${hosts.www}/emissaoCertidaoForm.action`);
    const select = page.locator('select#tipoCertidao');
    if (!(await appears(select, timeouts.element))) throw stop('unexpected_screen', 'no_certificate_form');
    if ((await select.locator(`option[value="${tipo}"]`).count()) === 0) throw stop('unexpected_screen', 'type_not_offered');

    await select.selectOption(tipo);
    ctx.log('issue', { doc: ctx.doc, step: 'confirm' });
    await Promise.all([
        page.waitForURL((u) => !u.pathname.endsWith('/emissaoCertidaoForm.action'), { timeout: timeouts.nav }).catch(() => {}),
        page.locator('#confirmarBtn').click(),
    ]);
    await page.waitForLoadState('load', { timeout: timeouts.nav }).catch(() => {});
    await settle(ctx);
    if (!new URL(page.url()).pathname.endsWith('/emissaoCertidao.action')) {
        // e.g. a refusal or a message the map has not seen (debt, Predial Negativa with property)
        throw stop('unexpected_screen', 'after_confirm');
    }
    const obter = page.locator('form[name="doc"] [name="obterBtn"]');
    if (!(await appears(obter, timeouts.element))) throw stop('unexpected_screen', 'no_obter_button');

    const pdf = await capturePdf(ctx, () => obter.click(), {
        match: (u) => u.origin === hosts.www && u.pathname.endsWith('/consultaCertidao.action'),
    });
    return [{ buf: pdf.buf, note: 'issued' }];
}

function atCertificate(tipo, { reuseActive }) {
    return async (ctx) => {
        if (reuseActive) {
            const existing = await atActiveCertificate(ctx, tipo);
            if (existing) return existing;
        }
        if (!ctx.allowIssue) return notAvailable(reuseActive ? 'no_active_certificate' : 'issue_not_allowed');
        return atIssueCertificate(ctx, tipo);
    };
}

// AT 7 — caderneta predial: the Angular list, one PDF per property.
async function atCaderneta(ctx) {
    const { page, hosts, timeouts } = ctx;
    const url = `${hosts.imoveis}/matrizesinter/web/consultar-patrimonio-predial`;
    const listed = page
        .waitForResponse((r) => new URL(r.url()).pathname.endsWith('/matrizesinter/api/patrimonio'), { timeout: timeouts.nav })
        .catch(() => null);
    await open(ctx, url);
    const listResponse = await listed;
    let properties = null;
    if (listResponse && listResponse.ok()) {
        properties = await listResponse.json().catch(() => null);
    }
    if (Array.isArray(properties) && properties.length === 0) return notAvailable('no_properties');

    const buttons = page.getByRole('button', { name: 'Caderneta', exact: true });
    if (!(await appears(buttons.first(), timeouts.element))) {
        throw stop('unexpected_screen', 'no_property_list');
    }
    const n = await buttons.count();
    ctx.log('properties', { doc: ctx.doc, count: n });

    const parts = [];
    for (let i = 0; i < n; i++) {
        if (i > 0) {
            // a clean page per property instead of closing modals by hand
            await open(ctx, url);
            if (!(await appears(buttons.first(), timeouts.element))) throw stop('unexpected_screen', 'no_property_list');
        }
        await buttons.nth(i).click();
        const getIt = page.locator('[ng-click*="obterCaderneta("]').filter({ visible: true }).first();
        if (!(await appears(getIt, timeouts.element))) {
            parts.push({ status: 'not_available', note: 'caderneta_not_offered' });
            continue;
        }
        try {
            const pdf = await capturePdf(ctx, () => getIt.click(), {
                match: (u) => u.origin === hosts.imoveis && u.pathname.startsWith('/matrizesinter/web/caderneta/'),
            });
            parts.push({ buf: pdf.buf });
        } catch (e) {
            if (e && e.name === 'StopDoc' && e.status === 'login_required') throw e;
            parts.push({ status: e && e.status ? e.status : 'error', note: e && e.note ? e.note : 'error' });
        }
    }
    return parts;
}

// SS 1 — declaração de situação contributiva (PrimeFaces, attachment download).
async function ssNaoDivida(ctx) {
    const { page, hosts, timeouts } = ctx;
    await open(ctx, `${hosts.ss}/ptss/ascd/pesquisa-entidade`);
    await waitFraw(ctx);
    const ver = page.locator('[id="ascdFormularioPesquisa:cardCidadaoRegVerDeclaracao"]');
    const nova = page.locator('[id="ascdFormularioPesquisa:obterNovaDSCBtn"]');
    const either = page.locator('[id="ascdFormularioPesquisa:cardCidadaoRegVerDeclaracao"], [id="ascdFormularioPesquisa:obterNovaDSCBtn"]');
    if (!(await appears(either.filter({ visible: true }).first(), timeouts.element))) {
        await settle(ctx); // FRAW «Sessão expirada» → login_required
        throw stop('unexpected_screen', 'no_declaration_controls');
    }

    if (!(await ver.isVisible())) {
        if (!(await nova.isVisible())) throw stop('unexpected_screen', 'no_declaration_controls');
        if (!ctx.allowIssue) return notAvailable('expired_issue_not_allowed');
        ctx.log('issue', { doc: ctx.doc, step: 'obter_nova' });
        await nova.click();
        await waitFraw(ctx);
        await settle(ctx);
        if (!(await appears(ver, timeouts.element))) throw stop('unexpected_screen', 'after_issue');
    }

    const pdf = await capturePdf(
        ctx,
        async () => {
            await ver.click();
        },
        {
            match: (u) => u.origin === hosts.ss && u.pathname.startsWith('/ptss/fraw/download/'),
        },
    );
    return [{ buf: pdf.buf }];
}

export const COLLECTORS = Object.freeze({
    at_irs: atIrs,
    at_liquidacao: atLiquidacao,
    at_nao_divida: atCertificate('N', { reuseActive: false }),
    at_domicilio: atCertificate('O', { reuseActive: true }),
    at_predial_negativa: atCertificate('20', { reuseActive: false }),
    at_caderneta: atCaderneta,
    ss_nao_divida: ssNaoDivida,
});

export const DOC_IDS = Object.freeze(Object.keys(COLLECTORS));
