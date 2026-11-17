// node --test test/  — invitation parsing and decisions (no IMAP, no Recall).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { simpleParser } from 'mailparser';
import { planFromMail, joinPlan } from '../lib/invites.js';
import { parseIcs, findJoinLink, zonedToUtc } from '../lib/ics.js';

const NOW = Date.parse('2026-10-08T09:00:00Z');
const LIST = ['*@lfimovida.pt', 'global@outsmartis.com'];

function mime({ from, subject, ics, body = 'Convite', method = 'REQUEST', date = 'Thu, 08 Oct 2026 08:55:00 +0000', auth = 'mail.lfimovida.pt; dkim=pass; spf=pass; dmarc=pass' }) {
    const parts = [
        `From: ${from}`, `To: mida@lfimovida.pt`, `Subject: ${subject}`, `Date: ${date}`, `Message-ID: <${Math.random()}@test>`,
        `Authentication-Results: ${auth}`, 'MIME-Version: 1.0', 'Content-Type: multipart/mixed; boundary="B"', '',
        '--B', 'Content-Type: text/plain; charset=utf-8', '', body, '',
    ];
    if (ics) parts.push('--B', `Content-Type: text/calendar; charset=utf-8; method=${method}`, 'Content-Transfer-Encoding: 8bit', '', ics, '');
    parts.push('--B--', '');
    return simpleParser(Buffer.from(parts.join('\r\n')));
}

const ZOOM_ICS = `BEGIN:VCALENDAR\r\nPRODID:-//zoom.us//iCalendar Event//EN\r\nVERSION:2.0\r\nMETHOD:REQUEST\r\nBEGIN:VTIMEZONE\r\nTZID:Europe/Lisbon\r\nEND:VTIMEZONE\r\nBEGIN:VEVENT\r\nUID:zoom-123@zoom.us\r\nSEQUENCE:0\r\nDTSTART;TZID=Europe/Lisbon:20261008T150000\r\nDTEND;TZID=Europe/Lisbon:20261008T160000\r\nSUMMARY:Reunião comercial outubro\r\nORGANIZER;CN=André:mailto:andre@lfimovida.pt\r\nLOCATION:https://us02web.zoom.us/j/81234567890?pwd=abcDEF123\r\nDESCRIPTION:Entrar na reunião Zoom\\nhttps://us02web.zoom.us/j/81234567890?pwd=\r\n abcDEF123\\n\r\nEND:VEVENT\r\nEND:VCALENDAR`;

const MEET_ICS = `BEGIN:VCALENDAR\r\nPRODID:-//Google Inc//Google Calendar 70.9054//EN\r\nVERSION:2.0\r\nMETHOD:REQUEST\r\nBEGIN:VEVENT\r\nDTSTART:20261009T100000Z\r\nDTEND:20261009T103000Z\r\nORGANIZER;CN=Global:mailto:global@outsmartis.com\r\nUID:abcdef123@google.com\r\nATTENDEE;CUTYPE=INDIVIDUAL;ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;CN=mida@lfimovida.pt:mailto:mida@lfimovida.pt\r\nX-GOOGLE-CONFERENCE:https://meet.google.com/abc-defg-hij\r\nSEQUENCE:0\r\nSTATUS:CONFIRMED\r\nSUMMARY:Ponto de situação Mida\r\nEND:VEVENT\r\nEND:VCALENDAR`;

const TEAMS_ICS = `BEGIN:VCALENDAR\r\nMETHOD:REQUEST\r\nPRODID:Microsoft Exchange Server 2010\r\nVERSION:2.0\r\nBEGIN:VTIMEZONE\r\nTZID:GMT Standard Time\r\nEND:VTIMEZONE\r\nBEGIN:VEVENT\r\nORGANIZER;CN=Ricardo:mailto:ricardo@lfimovida.pt\r\nDESCRIPTION;LANGUAGE=pt-PT:Reunião do Microsoft Teams\\nAderir no computador\\, aplicação móvel ou dispositivo de sala\\n<https://teams.microsoft.com/l/meetup-join/19%3ameeting_ZjE1%40thread.v2/0?context=%7b%22Tid%22%3a%22abc%22%7d>\\nID da Reunião: 123\r\nUID:040000008200E00074C5B7101A82E0080000000012345\r\nSUMMARY;LANGUAGE=pt-PT:Revisão de processos\r\nDTSTART;TZID=GMT Standard Time:20261008T143000\r\nDTEND;TZID=GMT Standard Time:20261008T150000\r\nSEQUENCE:0\r\nLOCATION;LANGUAGE=pt-PT:Reunião do Microsoft Teams\r\nEND:VEVENT\r\nEND:VCALENDAR`;

test('zoom ics: Lisbon TZID → UTC (WEST = UTC+1), folded link', async () => {
    const [a] = planFromMail(await mime({ from: 'andre@lfimovida.pt', subject: 'Convite: comercial', ics: ZOOM_ICS }), {}, NOW, LIST);
    assert.equal(a.type, 'schedule');
    assert.equal(a.invite.platform, 'zoom');
    assert.equal(a.invite.url, 'https://us02web.zoom.us/j/81234567890?pwd=abcDEF123');
    assert.equal(a.invite.start, '2026-10-08T14:00:00.000Z');
    assert.deepEqual(joinPlan(a.invite, NOW), { create: true, joinAt: '2026-10-08T13:58:00.000Z' });
});

test('google meet ics: UTC start, link from X-GOOGLE-CONFERENCE, organizer global@outsmartis.com', async () => {
    const [a] = planFromMail(await mime({ from: 'Google Calendar <calendar-notification@google.com>', subject: 'Invitation', ics: MEET_ICS }), {}, NOW, LIST);
    assert.equal(a.type, 'schedule');
    assert.equal(a.invite.url, 'https://meet.google.com/abc-defg-hij');
    assert.equal(a.invite.start, '2026-10-09T10:00:00.000Z');
});

test('teams ics: Windows TZID "GMT Standard Time" = Lisbon, link in DESCRIPTION', async () => {
    const [a] = planFromMail(await mime({ from: 'ricardo@lfimovida.pt', subject: 'Revisão', ics: TEAMS_ICS }), {}, NOW, LIST);
    assert.equal(a.type, 'schedule');
    assert.equal(a.invite.platform, 'teams');
    assert.match(a.invite.url, /^https:\/\/teams\.microsoft\.com\/l\/meetup-join\/19%3ameeting_ZjE1%40thread\.v2\/0\?context=%7b%22Tid%22%3a%22abc%22%7d$/);
    assert.equal(a.invite.start, '2026-10-08T13:30:00.000Z');
});

test('CANCEL of a known invite → cancel; of an unknown one → ignore', async () => {
    const cancelIcs = ZOOM_ICS.replace('METHOD:REQUEST', 'METHOD:CANCEL').replace('SEQUENCE:0', 'SEQUENCE:1');
    const known = { 'zoom-123@zoom.us': { sequence: 0, status: 'scheduled', sid: 'x' } };
    assert.equal(planFromMail(await mime({ from: 'andre@lfimovida.pt', subject: 'Cancelado', ics: cancelIcs, method: 'CANCEL' }), known, NOW, LIST)[0].type, 'cancel');
    assert.equal(planFromMail(await mime({ from: 'andre@lfimovida.pt', subject: 'Cancelado', ics: cancelIcs, method: 'CANCEL' }), {}, NOW, LIST)[0].type, 'ignore');
});

test('updated time (higher SEQUENCE) → reschedule; same version again → ignore; older → ignore', async () => {
    const known = { 'zoom-123@zoom.us': { sequence: 0, status: 'scheduled', sid: 'x', start: '2026-10-08T14:00:00.000Z', url: 'https://us02web.zoom.us/j/81234567890?pwd=abcDEF123' } };
    const moved = ZOOM_ICS.replace('SEQUENCE:0', 'SEQUENCE:2').replace('T150000', 'T170000').replace('T160000', 'T180000');
    const [a] = planFromMail(await mime({ from: 'andre@lfimovida.pt', subject: 'Atualizado', ics: moved }), known, NOW, LIST);
    assert.equal(a.type, 'schedule');
    assert.equal(a.invite.reschedule, true);
    assert.equal(a.invite.start, '2026-10-08T16:00:00.000Z');
    assert.equal(planFromMail(await mime({ from: 'andre@lfimovida.pt', subject: 'x', ics: ZOOM_ICS }), known, NOW, LIST)[0].type, 'ignore');
    const k2 = { 'zoom-123@zoom.us': { ...known['zoom-123@zoom.us'], sequence: 3 } };
    assert.match(planFromMail(await mime({ from: 'andre@lfimovida.pt', subject: 'x', ics: moved }), k2, NOW, LIST)[0].reason, /antiga/);
});

test('organizer and sender outside the allowlist → ignored', async () => {
    const ics = ZOOM_ICS.replace('andre@lfimovida.pt', 'someone@gmail.com');
    const [a] = planFromMail(await mime({ from: 'someone@gmail.com', subject: 'Reunião', ics }), {}, NOW, LIST);
    assert.equal(a.type, 'ignore');
    assert.match(a.reason, /allowlist/);
});

test('forged LF sender (DMARC fail) → ignored', async () => {
    const [a] = planFromMail(await mime({ from: 'andre@lfimovida.pt', subject: 'x', ics: ZOOM_ICS, auth: 'mail.lfimovida.pt; dkim=none; spf=fail; dmarc=fail' }), {}, NOW, LIST);
    assert.equal(a.type, 'ignore');
});

test('meeting already over → no bot', async () => {
    const [a] = planFromMail(await mime({ from: 'andre@lfimovida.pt', subject: 'x', ics: ZOOM_ICS }), {}, Date.parse('2026-10-08T16:00:00Z'), LIST);
    assert.equal(a.type, 'ignore');
    assert.match(a.reason, /terminou/);
});

test('bare link: fresh email → join now; old email → ignore', async () => {
    const body = 'Mida, entra aqui: https://meet.google.com/xyz-abcd-efg obrigado';
    const fresh = planFromMail(await mime({ from: 'andre@lfimovida.pt', subject: 'entra', body }), {}, NOW, LIST)[0];
    assert.equal(fresh.type, 'schedule');
    assert.deepEqual(joinPlan(fresh.invite, NOW), { create: true, joinAt: null });
    assert.equal(planFromMail(await mime({ from: 'andre@lfimovida.pt', subject: 'entra', body }), {}, NOW + 3600000, LIST)[0].type, 'ignore');
});

test('joinPlan: 5 min ahead waits, ongoing joins now, far ahead schedules', () => {
    const at = (min) => ({ start: new Date(NOW + min * 60000).toISOString() });
    assert.deepEqual(joinPlan(at(7), NOW), { create: false });
    assert.deepEqual(joinPlan(at(-10), NOW), { create: true, joinAt: null });
    assert.equal(joinPlan(at(60), NOW).joinAt, new Date(NOW + 58 * 60000).toISOString());
});

test('ics helpers: DST and link patterns', () => {
    assert.equal(zonedToUtc(2026, 1, 15, 10, 0, 0, 'Europe/Lisbon').toISOString(), '2026-01-15T10:00:00.000Z');
    assert.equal(zonedToUtc(2026, 7, 15, 10, 0, 0, 'Europe/Lisbon').toISOString(), '2026-07-15T09:00:00.000Z');
    assert.equal(findJoinLink('x https://lfimovida.webex.com/meet/andre. y').url, 'https://lfimovida.webex.com/meet/andre');
    assert.equal(findJoinLink('nada aqui https://lfimovida.pt'), null);
    assert.equal(parseIcs(MEET_ICS).events[0].organizer.email, 'global@outsmartis.com');
});
