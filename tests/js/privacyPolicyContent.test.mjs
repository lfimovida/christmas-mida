// LF-100017 (André 17/11): a Política de Privacidade diz a verdade sobre o que
// a plataforma faz. Este teste fixa as decisões; a revisão semanal (lf-security)
// compara a lista de prestadores com a configuração e abre um card se divergir.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const src = readFileSync(new URL('../../resources/js/Pages/PrivacyPolicy.jsx', import.meta.url), 'utf8');

test('não pede aceitação: usar o site não é consentimento', () => {
    assert.doesNotMatch(src, /aceita as práticas descritas/);
    assert.doesNotMatch(src, /não deve utilizar os nossos serviços/);
});

test('contacto de dados = geral@lfimovida.pt (sem DPO nomeado)', () => {
    assert.match(src, /pedidos e questões sobre os seus dados pessoais são tratados através do endereço/);
    assert.match(src, /mailto:geral@lfimovida\.pt/);
});

test('lista cada subcontratante em uso', () => {
    for (const name of ['Outsmartis', 'Hetzner', 'Microsoft', 'Azure OpenAI', 'Mistral AI', 'Recall.ai', 'Meta', 'WhatsApp', 'Google', 'OneSignal', 'Bunny.net', 'correio eletrónico']) {
        assert.ok(src.includes(name), `prestador em falta: ${name}`);
    }
});

test('secção sobre a Mida: sem decisões automatizadas', () => {
    assert.match(src, /Inteligência Artificial<\/h2>/);
    assert.match(src, /Nenhuma decisão com efeitos jurídicos/);
});

test('conservação: 10 anos fiscal e 7 anos branqueamento', () => {
    assert.match(src, /10 anos para documentos contabilísticos e fiscais/);
    assert.match(src, /7 anos para os dados exigidos pela lei de prevenção do branqueamento de capitais/);
    assert.doesNotMatch(src, /geralmente 7 anos/);
});

test('não promete o que não existe (formação, aviso por e-mail)', () => {
    assert.doesNotMatch(src, /Formação regular da equipa/);
    assert.doesNotMatch(src, /através do nosso site ou por e-mail/);
});

test('secções numeradas em sequência', () => {
    const nums = [...src.matchAll(/text-primary mb-4">(\d+)\. /g)].map((m) => Number(m[1]));
    assert.deepEqual(nums, nums.map((_, i) => i + 1));
});

// LF-100017 decisão O (24/11): Azure OpenAI na Suécia; Mistral (UE) é o alternativo; a Fireworks (EUA) sai.
test('a IA da Mida corre na UE: Azure na Suécia e Mistral como alternativo', () => {
    assert.match(src, /Azure OpenAI e Azure Speech, num centro de dados na Suécia/);
    assert.match(src, /Mistral AI<\/strong> \(França, União Europeia\)/);
    assert.ok(!src.includes('Fireworks'), 'a Fireworks AI já não é subcontratante');
    assert.ok(!src.includes('pode ocorrer fora da União Europeia'), 'a frase antiga sobre IA fora da UE saiu');
});

// t42 a1 LOWs (24/11): decisão humana só onde há efeito; treino só o que está confirmado; GlitchTip; AO90.
test('secção 7 diz onde decide uma pessoa e o que a Mida faz sozinha', () => {
    assert.match(src, /nessas decisões, a Mida prepara e é uma pessoa da nossa equipa que decide/);
    assert.match(src, /atas de reuniões ou respostas a pedidos de apoio/);
    assert.ok(!src.includes('é sempre uma pessoa da nossa equipa que decide e envia'));
});
test('a promessa de não treinar só onde está confirmada; GlitchTip listado; grafia AO90', () => {
    assert.match(src, /A Microsoft \(Azure OpenAI\), o nosso fornecedor principal, não usa os dados/);
    assert.ok(!src.includes('que não usam os seus dados para treinar'));
    assert.match(src, /GlitchTip/);
    for (const old of ['electrónico', 'actividades', 'Protecção', 'adopção', 'detecção', 'rectificação', 'correcção', 'inexactos']) {
        assert.ok(!src.includes(old), `grafia antiga: ${old}`);
    }
});
