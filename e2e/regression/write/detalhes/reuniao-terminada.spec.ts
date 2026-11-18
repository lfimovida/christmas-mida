import fs from 'node:fs';
import { test, expect } from '../../../fixtures/test';
import { gotoReady } from '../../../helpers/wait.helper';
import { expectNoPageErrors } from '../../../helpers/page-errors.helper';

// LF-100906 (E2E do PR #1030, LF-100740): numa reunião da Mida TERMINADA a
// secção «Comandos» já não mostra os comandos ao vivo (Silenciar, Sugestões,
// Tirar da reunião, Dizer, Simular, Parar captação): mostra uma linha a dizer
// que a reunião terminou. Os detalhes (título, separadores) continuam.
//
// A reunião é a do seed e2e/seed/seed-staging-detail-pages.php (LF-100898,
// parte B): estado «terminada», sem eventos de captação (a captação fica no
// estado por omissão do servidor, bloqueada/por verificar), por isso o botão
// de emergência «Parar captação» também não aparece. Só LÊ (GET).
//
// Só um CEO a abre (MidaMeetingPolicy::view: dono OU CEO), e só enquanto a
// definição mida_meeting_roles da staging incluir CEO (dado do dump).
// Sem E2E_DETAIL_PAGES_FILE a spec FALHA (nunca salta).

const MEETING_TITLE = 'E2E Detalhe — reunião de teste (sintética)';
const ENDED_LINE = 'A reunião terminou: os comandos ao vivo já não estão disponíveis.';
const LIVE_BUTTONS = [/^Silenciar$/, /^Ativar som$/, /^Sugestões/, /^Tirar da reunião$/, /^Dizer$/, /^Simular$/, /^Parar captação$/];

function meetingUuid(): string {
  const file = process.env.E2E_DETAIL_PAGES_FILE?.trim();
  if (!file) throw new Error('E2E_DETAIL_PAGES_FILE não definido: corre e2e/seed/seed-staging.sh antes');
  if (!fs.existsSync(file)) throw new Error(`E2E_DETAIL_PAGES_FILE=${file} não existe: corre o seed antes da spec`);
  const uuid = String((JSON.parse(fs.readFileSync(file, 'utf8')) as { meetingUuid?: string }).meetingUuid ?? '').trim();
  if (!uuid) throw new Error(`${file} sem meetingUuid (seed desactualizado?)`);
  return uuid;
}

test.describe('Mida — reunião terminada sem comandos ao vivo', () => {
  test.use({ role: 'ceo' });

  test('/mida/reunioes/{uuid} terminada: «Comandos» só diz que terminou; detalhes ficam', async ({ page, pageErrors }) => {
    const path = `/mida/reunioes/${meetingUuid()}`;
    const response = await gotoReady(page, path);
    expect(response?.status(), `GET ${path}`).toBe(200);
    expect(new URL(page.url()).pathname, `${path} redirecionou`).toBe(path);
    await expect(
      page.getByRole('heading', { level: 1, name: MEETING_TITLE }),
      'reunião da Mida: só um CEO a abre, e só se a definição mida_meeting_roles da staging incluir CEO (dado do dump)',
    ).toBeVisible();

    const commands = page.getByRole('region', { name: 'Comandos' });
    await expect(commands).toHaveCount(1);
    // A linha da reunião terminada, no lugar dos comandos.
    await expect(commands.getByLabel('Reunião terminada')).toContainText(ENDED_LINE);
    // Nada do controlo ao vivo: nem o bloco de captação, nem os botões.
    await expect(commands.getByLabel('Controlo de captação')).toHaveCount(0);
    for (const name of LIVE_BUTTONS) {
      await expect(commands.getByRole('button', { name }), `botão ${name} numa reunião terminada`).toHaveCount(0);
    }
    await expect(commands.getByRole('textbox')).toHaveCount(0);

    // Os detalhes continuam: os três separadores.
    const tabs = page.getByRole('tablist', { name: 'Detalhe da reunião' });
    for (const name of ['Ata', 'Transcrição', 'Consumos']) {
      await expect(tabs.getByRole('tab', { name })).toBeVisible();
    }
    expectNoPageErrors(pageErrors, path);
  });
});
