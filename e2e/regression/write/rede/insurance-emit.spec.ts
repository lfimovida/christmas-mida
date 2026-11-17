import { test, expect } from '../../../fixtures/test';
import { gotoReady } from '../../../helpers/wait.helper';
import { expectNoPageErrors } from '../../../helpers/page-errors.helper';
import { fieldByTitle } from '../../../helpers/form.helper';
import { birthDateForAge, e2eEmail, e2eName, e2ePhone } from '../../../helpers/test-data.helper';

// LF-1756 — emitir uma proposta de seguro pelo assistente. Antes do #1078 o
// servidor fazia back() para «carregar-cc» com a sessão do assistente já limpa
// e o toast global (LF-1622) mostrava «A sessão da proposta expirou» em vez do
// sucesso. Agora aterra em «Rever Propostas» (ReviewProposalsAccess) com o
// toast do servidor; o Formando vê a variante «(Modo de Treino)».
// Sem limpeza: as propostas ficam na staging com o prefixo «E2E ».

const PDF = Buffer.from(
  '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n' +
    '2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n' +
    '3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\n' +
    'trailer<</Root 1 0 R>>\n%%EOF\n',
);
const pdf = (name: string) => ({ name, mimeType: 'application/pdf', buffer: PDF });
const EXPIRED = 'A sessão da proposta expirou. Por favor, recomece.';

// Primeiro dia do próximo mês (a data de início não aceita o passado).
function nextMonthStart(): string {
  const d = new Date();
  const n = new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + 1, 1));
  return n.toISOString().slice(0, 10);
}

for (const [role, success] of [
  ['consultant', 'Proposta de seguro emitida com sucesso!'],
  ['trainee', 'Proposta de seguro (Modo de Treino) emitida com sucesso!'],
] as const) {
  test.describe(`Proposta de seguro — ${role} emite pelo assistente`, () => {
    test.use({ role });
    const client = e2eName('Cliente Seguro');

    test('emite o seguro de acidentes pessoais e vê o sucesso, não «sessão expirou»', { tag: '@predeploy' }, async ({
      page,
      pageErrors,
    }) => {
      const toasts = page.getByRole('region', { name: /Notifications/ });

      // 1. Sector de negócio
      await gotoReady(page, '/proposta/sector-de-negocio');
      const sector = page.getByText('Seguros', { exact: true }).locator('xpath=preceding-sibling::input[@type="checkbox"]');
      await sector.check();
      await expect(sector).toBeChecked();
      await page.getByRole('button', { name: 'Seguinte' }).click();

      // 2. Tipo de seguro
      await page.waitForURL(/\/proposta\/seguros\/tipo-de-seguro$/);
      const type = page
        .getByText('Seguro de Acidentes Pessoais Global', { exact: true })
        .locator('xpath=preceding-sibling::input[@type="checkbox"]');
      await type.check();
      await page.getByRole('button', { name: 'Seguinte' }).click();

      // 3. O tomador é a primeira pessoa segura? Sim
      await page.waitForURL(/\/proposta\/seguros\/pergunta-tomador$/);
      await page.locator('form').getByText('Sim', { exact: true }).click();
      await page.getByRole('button', { name: 'Seguinte' }).click();

      // 4. Primeira pessoa segura
      await page.waitForURL(/\/proposta\/seguros\/primeira-pessoa-segura$/);
      const form = page.locator('form');
      await fieldByTitle(form, 'Nome completo').fill(client);
      await fieldByTitle(form, 'NIF').fill('123456789');
      await fieldByTitle(form, /^\s*N[úu]mero do C\.?C\.?\s*\*?\s*$/i).fill('12345678');
      await fieldByTitle(form, 'Validade do C.C').fill('2030-12-31');
      await fieldByTitle(form, 'Data de Nascimento').fill(birthDateForAge(35));
      await fieldByTitle(form, 'Nacionalidade').fill('Portuguesa');
      await form.getByText('Feminino', { exact: true }).click();
      await fieldByTitle(form, 'EMAIL').fill(e2eEmail('cliente-seguro'));
      await fieldByTitle(form, 'Contacto telefónico').fill(e2ePhone());
      await fieldByTitle(form, 'MORADA COMPLETA').fill('Rua de Teste 1, Lisboa');
      await fieldByTitle(form, 'Naturalidade').fill('Lisboa');
      await fieldByTitle(form, 'CÓDIGO POSTAL').fill('1000-001');
      // «Reside em Portugal?» Sim; a última pergunta Sim/Não (adicionar outra pessoa) Não.
      await form.getByText('Sim', { exact: true }).first().click();
      await fieldByTitle(form, 'ESTADO CIVIL').fill('Solteira');
      await fieldByTitle(form, 'PROFISSÃO').fill('Engenheira');
      await fieldByTitle(form, 'Peso').fill('60');
      await fieldByTitle(form, 'Altura').fill('165');
      await fieldByTitle(form, 'PROBLEMA DE SAÚDE').fill('Nenhum');
      await form.getByText('Não', { exact: true }).last().click();
      await form.getByRole('button', { name: 'Seguinte' }).click();

      // 5. Dados do seguro de acidentes pessoais
      await page.waitForURL(/\/proposta\/seguros\/seguro-de-acidentes-pessoais-step-1$/);
      await fieldByTitle(form, 'IBAN').fill('PT50000201231234567890154');
      await page.locator('form input[type=date]').first().fill(nextMonthStart());
      await form.getByText('Mensal', { exact: true }).click();
      await form.getByText('Risco extra-profissional', { exact: true }).click();
      await form.getByText('Opção S', { exact: true }).click();
      await form.getByRole('button', { name: 'Seguinte' }).click();

      // 6. CC frente + verso, e emitir
      await page.waitForURL(/\/proposta\/seguros\/carregar-cc$/);
      const side = (label: string) => form.getByText(label, { exact: true }).locator('xpath=..');
      await side('Frente do CC').locator('input[type=file]').setInputFiles(pdf('e2e-cc-frente.pdf'));
      await expect(side('Frente do CC').getByText('e2e-cc-frente.pdf')).toBeVisible();
      await side('Verso do CC').locator('input[type=file]').setInputFiles(pdf('e2e-cc-verso.pdf'));
      await expect(side('Verso do CC').getByText('e2e-cc-verso.pdf')).toBeVisible();

      const emit = page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname === "/proposta/seguros/submeter");
      await form.getByRole('button', { name: 'Enviar Proposta' }).click();
      expect((await emit).status()).toBeLessThan(400);

      // 7. «Rever Propostas» com o toast do servidor, nunca «sessão expirou».
      await page.waitForURL((u) => u.pathname === '/proposta/revisao');
      await expect(toasts.getByText(success)).toBeVisible();
      await expect(toasts.getByText(EXPIRED)).toHaveCount(0);
      expectNoPageErrors(pageErrors);
    });
  });
}
