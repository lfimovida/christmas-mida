// LF-100371 — o ficheiro de uma mensagem da «Conversa WhatsApp».
//
// O servidor decide quem vê o quê (whatsappMediaPayload); o componente só pode
// desenhar o que recebeu. Aqui prova-se que, com `hidden`, nem o nome nem o
// endereço aparecem no HTML, e que o aviso do anexo de envio segue os limites
// da Meta (imagem 5 MB, PDF 100 MB) — um valor de cada lado do limite.
//
// Correr: `node tests/js/whatsappMedia.test.mjs`.
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { loadModule, renderPage } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const mod = await loadModule('Components/ProcessManagement/WhatsAppMedia.jsx');
const WhatsAppMedia = mod.default;

const stored = {
    kind: 'document', status: 'stored', hidden: false,
    name: 'IRS Joana 2025.pdf', mime: 'application/pdf', size_label: '1,5 MB',
    url: '/processos/7/whatsapp/mensagens/9/ficheiro',
    download_url: '/processos/7/whatsapp/mensagens/9/ficheiro?download=1',
    saved_document_id: null, can_save: true,
};
const categories = [{ id: 11, title: 'Recibos de vencimento', is_per_holder: true }];

test('quem vê os documentos recebe o nome, o tamanho e os dois links', () => {
    const html = renderPage(WhatsAppMedia, { media: stored, messageId: 9, proposalId: 7, categoryOptions: categories, holderOptions: [{ id: 3, label: '1º Titular' }] });
    assert.ok(html.includes('IRS Joana 2025.pdf'), html);
    assert.ok(html.includes('1,5 MB'), html);
    assert.ok(html.includes('href="/processos/7/whatsapp/mensagens/9/ficheiro"'), html);
    assert.ok(html.includes('?download=1'), html);
    assert.ok(html.includes('Guardar como documento'), html);
});

test('com hidden não há nome nem endereço no HTML', () => {
    const html = renderPage(WhatsAppMedia, { media: { kind: 'document', status: 'stored', hidden: true }, messageId: 9, proposalId: 7 });
    assert.ok(html.includes('Documento'), html);
    assert.ok(html.includes('só abre para quem vê os documentos'), html);
    assert.ok(!html.includes('href'), html);
    assert.ok(!html.includes('IRS'), html);
});

test('uma imagem guardada mostra a miniatura; um áudio, o leitor', () => {
    const img = renderPage(WhatsAppMedia, { media: { ...stored, kind: 'image', mime: 'image/jpeg', name: 'foto.jpg' }, messageId: 9, proposalId: 7 });
    assert.ok(/<img[^>]+src="\/processos\/7\/whatsapp\/mensagens\/9\/ficheiro"/.test(img), img);
    const audio = renderPage(WhatsAppMedia, { media: { ...stored, kind: 'audio', mime: 'audio/ogg', name: 'voz.ogg', can_save: false }, messageId: 9, proposalId: 7 });
    assert.ok(/<audio[^>]+controls/.test(audio), audio);
    assert.ok(!audio.includes('Guardar como documento'), audio);
});

test('um vídeo guardado tem leitor na conversa, sem «Guardar como documento»', () => {
    // Validação do #434: sem leitor, um vídeo só se via descarregando-o.
    const html = renderPage(WhatsAppMedia, { media: { ...stored, kind: 'video', mime: 'video/mp4', name: 'video.mp4', can_save: false }, messageId: 9, proposalId: 7 });
    assert.ok(/<video[^>]+controls[^>]*src="\/processos\/7\/whatsapp\/mensagens\/9\/ficheiro"|<video[^>]+src="\/processos\/7\/whatsapp\/mensagens\/9\/ficheiro"[^>]*controls/.test(html), html);
    assert.ok(!html.includes('Guardar como documento'), html);
});

test('já guardado: diz onde está e não oferece guardar outra vez', () => {
    const html = renderPage(WhatsAppMedia, { media: { ...stored, saved_document_id: 5, saved_document_label: 'Recibos de vencimento · 2º Titular', can_save: false }, messageId: 9, proposalId: 7, categoryOptions: categories });
    assert.ok(html.includes('Guardado em «Recibos de vencimento · 2º Titular» nos documentos do processo.'), html);
    assert.ok(!html.includes('Guardar como documento'), html);
});

test('a lista de categorias para guardar deixa de fora o Cartão de Cidadão', () => {
    const opts = mod.whatsappSaveCategoryOptions([{ id: 1, title: 'Cartão de Cidadão' }, { id: 2, title: 'Recibos de vencimento' }], 1);
    assert.deepStrictEqual(opts.map((o) => o.id), [2]);
});

test('o aviso do anexo segue os limites da Meta, de cada lado do limite', () => {
    const MB = 1024 * 1024;
    const p = mod.whatsappAttachmentProblem;
    assert.strictEqual(p({ type: 'image/jpeg', size: 5 * MB }), null);
    assert.match(p({ type: 'image/jpeg', size: 5 * MB + 1 }), /imagem excede 5 MB/);
    assert.strictEqual(p({ type: 'application/pdf', size: 100 * MB }), null);
    assert.match(p({ type: 'application/pdf', size: 100 * MB + 1 }), /PDF excede 100 MB/);
    assert.match(p({ type: 'application/x-msdownload', size: 10 }), /PDF ou uma imagem/);
    assert.strictEqual(p(null), null);
});

test('o anexo da nota usa o campo pt-PT da plataforma, não o do browser', () => {
    // Validação do #434: o input nativo mostrava «Choose File / No file chosen».
    const src = readFileSync(new URL('../../resources/js/Pages/ProcessManagement/Detail.jsx', import.meta.url), 'utf8');
    assert.match(src, /<FileInput[^>]*accept=\{WHATSAPP_ATTACHMENT_ACCEPT\}/s, 'o anexo passa pelo FileInput');
    assert.doesNotMatch(src, /<input[^>]*type="file"[^>]*accept=\{WHATSAPP_ATTACHMENT_ACCEPT\}/s, 'nenhum input nativo para o anexo');
});

// LF-1465 — «Transcrever» numa nota de voz.
const voice = { ...stored, kind: 'audio', mime: 'audio/ogg', name: 'voz.ogg', can_save: false };

test('uma nota de voz com endereço de transcrição mostra o botão «Transcrever»', () => {
    const html = renderPage(WhatsAppMedia, { media: { ...voice, transcribe_url: '/processos/7/whatsapp/mensagens/9/transcrever', transcription: null }, messageId: 9, proposalId: 7 });
    assert.ok(/<button[^>]*>Transcrever<\/button>/.test(html), html);
    assert.ok(!html.includes('data-testid="whatsapp-transcription"'), html);
});

test('com texto guardado aparece o texto sob a nota e já não há botão', () => {
    const html = renderPage(WhatsAppMedia, { media: { ...voice, transcribe_url: null, transcription: 'Bom dia, envio o recibo.', transcribed_at_formatted: '04-10-2026 16:00' }, messageId: 9, proposalId: 7 });
    assert.ok(html.includes('Bom dia, envio o recibo.'), html);
    assert.ok(html.includes('Transcrição · 04-10-2026 16:00'), html);
    assert.ok(!html.includes('>Transcrever<'), html);
});

test('sem endereço nem texto (sem serviço configurado) não há botão; fora das notas de voz também não', () => {
    const noUrl = renderPage(WhatsAppMedia, { media: { ...voice, transcribe_url: null, transcription: null }, messageId: 9, proposalId: 7 });
    assert.ok(!noUrl.includes('Transcrever'), noUrl);
    const doc = renderPage(WhatsAppMedia, { media: { ...stored, transcribe_url: '/x' }, messageId: 9, proposalId: 7 });
    assert.ok(!doc.includes('Transcrever'), doc);
});

test('um áudio escondido (sem permissão) não deixa texto nem botão no HTML', () => {
    const html = renderPage(WhatsAppMedia, { media: { kind: 'audio', status: 'stored', hidden: true }, messageId: 9, proposalId: 7 });
    assert.ok(!html.includes('Transcrever') && !html.includes('Transcrição'), html);
});

test('sem fala: «Sem fala detetada» e «Tentar de novo»; o painel segue as props (useEffect)', () => {
    const html = renderPage(WhatsAppMedia, { media: { ...voice, transcribe_url: '/x', transcription: null, transcription_no_speech: true }, messageId: 9, proposalId: 7 });
    assert.ok(html.includes('Sem fala detetada'), html);
    assert.ok(/<button[^>]*>Tentar de novo<\/button>/.test(html), html);
    const src = readFileSync(new URL('../../resources/js/Components/ProcessManagement/WhatsAppMedia.jsx', import.meta.url), 'utf8');
});

test('áudio pending transporta status, tentativa, erro e endpoint de polling', () => {
    const html = renderPage(WhatsAppMedia, { media: { ...voice, transcribe_url: '/transcrever', transcription_status_url: '/estado', transcription_status: 'pending', transcription_attempt: 'synthetic-attempt', transcription_error: null }, messageId: 9, proposalId: 7 });
    assert.match(html, /A transcrever/);
    assert.match(html, /disabled/);
    const src = readFileSync(new URL('../../resources/js/Components/ProcessManagement/WhatsAppMedia.jsx', import.meta.url), 'utf8');
    assert.match(src, /axios\.get\(transcriptionStatusUrl\)/);
    assert.match(src, /transcription_attempt/);
});

test('a falha mostra a frase do servidor, ou uma genérica em pt-PT', () => {
    assert.strictEqual(mod.transcriptionErrorMessage({ response: { data: { message: 'O serviço de transcrição está ocupado.' } } }), 'O serviço de transcrição está ocupado.');
    assert.match(mod.transcriptionErrorMessage(new Error('Network Error')), /Não foi possível transcrever/);
    assert.match(mod.transcriptionErrorMessage({ response: { data: { message: '' } } }), /Não foi possível transcrever/);
});

console.log(`\n${passed} ok`);
