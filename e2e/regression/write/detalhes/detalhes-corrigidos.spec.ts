import fs from 'node:fs';
import { test, expect } from '../../../fixtures/test';
import type { Page } from '@playwright/test';
import { gotoReady } from '../../../helpers/wait.helper';
import { expectNoPageErrors, type PageErrors } from '../../../helpers/page-errors.helper';
import { fieldByTitle } from '../../../helpers/form.helper';

// As páginas de DETALHE corrigidas no fim de semana de 14-15/11 que a nocturna
// nunca abria (LF-100898, parte B): cada uma precisa de um id ou de um token, e
// a matriz de acesso (smoke) só abre endereços fixos. Aqui cada página abre-se
// como um papel que a pode ver, e prova-se: resposta 200, o mesmo endereço (sem
// redirecionamento para outro sítio), o título/elemento-chave da página e
// nenhum erro de página (consola, excepções, 4xx/5xx da própria origem).
//
//   Já abertas por outra spec (não repetidas aqui):
//     /processos/detalhe/{id}  write/rede/credit-process.spec.ts:129 e write/escritorio/credit-manager.spec.ts:103,249
//     /leads/{id}              write/rede/leads-centre.spec.ts:43 (openLeadByName)
//
// Os registos vêm do seed sintético e2e/seed/seed-staging-detail-pages.php, que
// escreve ids e tokens num JSON. A spec só LÊ (GET): nenhum registo é consumido,
// por isso o seed pode correr antes de cada corrida, mas os dois tokens públicos
// de RGPD são novos de cada vez. Sem E2E_DETAIL_PAGES_FILE, ou com o ficheiro em
// falta ou incompleto, a spec FALHA (nunca salta): uma suite verde sem ter
// aberto página nenhuma era o pior resultado possível.

const KEYS = [
  'realEstateProcessId',
  'realEstateProcessNumber',
  'ticketId',
  'newsId',
  'manualId',
  'meetingUuid',
  'sourceKey',
  'scheduleId',
  'attemptId',
  'rgpdToken',
  'rgpdImobToken',
] as const;
type Ids = Record<(typeof KEYS)[number], string | number>;

function loadIds(): Ids {
  const file = process.env.E2E_DETAIL_PAGES_FILE?.trim();
  if (!file) {
    throw new Error(
      'E2E_DETAIL_PAGES_FILE não definido: aponta para o JSON que o seed e2e/seed/seed-staging-detail-pages.php escreve',
    );
  }
  if (!fs.existsSync(file)) {
    throw new Error(`E2E_DETAIL_PAGES_FILE=${file} não existe: corre o seed antes da spec`);
  }
  const ids = JSON.parse(fs.readFileSync(file, 'utf8')) as Partial<Ids>;
  const missing = KEYS.filter((k) => ids[k] === undefined || ids[k] === null || ids[k] === '');
  if (missing.length) throw new Error(`${file} sem: ${missing.join(', ')} (seed desactualizado?)`);
  return ids as Ids;
}

// Títulos do seed (marcadores estáveis; ver as constantes do PHP).
const TICKET_TITLE = 'E2E Detalhe — pedido de teste (sintético)';
const NEWS_TITLE = 'E2E Detalhe — notícia de teste (sintética)';
const MANUAL_TITLE = 'E2E Detalhe — artigo de teste (sintético)';
const MEETING_TITLE = 'E2E Detalhe — reunião de teste (sintética)';
const SOURCE_NAME = 'E2E Detalhe — fonte de teste (sintética)';
const SCHEDULE_TITLE = 'E2E Detalhe — agendamento de teste (sintético)';
const QUIZ_TITLE = 'E2E Detalhe — teste de formação (sintético)';

let ids: Ids;
test.beforeAll(() => {
  ids = loadIds();
});

/** Abre o endereço, exige 200 e que a página fique no MESMO endereço. */
async function openDetail(page: Page, path: string): Promise<void> {
  const response = await gotoReady(page, path);
  expect(response?.status(), `GET ${path}`).toBe(200);
  expect(new URL(page.url()).pathname, `${path} redirecionou`).toBe(path);
}

function heading(page: Page, level: 1 | 2, name: string | RegExp) {
  return page.getByRole('heading', { level, name });
}

function done(pageErrors: PageErrors, path: string): void {
  expectNoPageErrors(pageErrors, path);
}

test.describe('Imobiliário — detalhe do processo', () => {
  test.use({ role: 'realEstateManager' });

  test('/imobiliario/processos/detalhe/{id}: abre com o número e o proprietário', async ({ page, pageErrors }) => {
    const path = `/imobiliario/processos/detalhe/${ids.realEstateProcessId}`;
    await openDetail(page, path);

    await expect(heading(page, 1, new RegExp(`N°\\s*${String(ids.realEstateProcessNumber).replace(/\./g, '\\.')}`))).toBeVisible();
    await expect(page.getByText('Dono Detalhe E2E').first()).toBeVisible();
    done(pageErrors, path);
  });
});

test.describe('Tickets — detalhe', () => {
  // SupportTicket::MANAGER_ROLES = SuperAdmin e CEO: vêem o ticket de qualquer autor e o bloco «Gerir».
  test.use({ role: 'ceo' });

  test('/tickets/{id}: abre com o título, a descrição e o bloco de gestão', async ({ page, pageErrors }) => {
    const path = `/tickets/${ids.ticketId}`;
    await openDetail(page, path);

    await expect(heading(page, 1, TICKET_TITLE)).toBeVisible();
    await expect(heading(page, 2, 'Descrição')).toBeVisible();
    await expect(heading(page, 2, 'Gerir')).toBeVisible();
    done(pageErrors, path);
  });
});

test.describe('Notícias e Manual — edição', () => {
  test.use({ role: 'ceo' });

  test('/admin/noticias/{id}/editar: abre o formulário com a notícia', async ({ page, pageErrors }) => {
    const path = `/admin/noticias/${ids.newsId}/editar`;
    await openDetail(page, path);

    // O layout desenha o cabeçalho como migalha de pão (texto), não como heading.
    await expect(page.getByText('Editar Notícia', { exact: true })).toBeVisible();
    await expect(fieldByTitle(page, 'Título')).toHaveValue(NEWS_TITLE);
    done(pageErrors, path);
  });

  test('/admin/manual/{id}/editar: abre o formulário com o artigo', async ({ page, pageErrors }) => {
    const path = `/admin/manual/${ids.manualId}/editar`;
    await openDetail(page, path);

    await expect(page.getByText('Editar Artigo do Manual', { exact: true })).toBeVisible();
    await expect(fieldByTitle(page, 'Título')).toHaveValue(MANUAL_TITLE);
    done(pageErrors, path);
  });
});

test.describe('Mida — reunião', () => {
  // O CEO vê todas as reuniões (MidaMeetingPolicy::SEES_ALL_ROLES). A linha do
  // seed está «terminada»: nada chama o Recall nem o Azure.
  test.use({ role: 'ceo' });

  test('/mida/reunioes/{uuid}: abre a reunião terminada', async ({ page, pageErrors }) => {
    const path = `/mida/reunioes/${ids.meetingUuid}`;
    await openDetail(page, path);

    await expect(
      heading(page, 1, MEETING_TITLE),
      'reunião da Mida: só um CEO a abre, e só se a definição mida_meeting_roles da staging incluir CEO (dado do dump)',
    ).toBeVisible();
    await expect(heading(page, 2, 'Participantes')).toBeVisible();
    await expect(heading(page, 2, 'Artefactos')).toBeVisible();
    done(pageErrors, path);
  });
});

test.describe('Mida — fonte de conhecimento', () => {
  test.use({ role: 'superAdmin' });

  test('/admin/mida/fontes/{key}: abre a fonte com a secção de documentos', async ({ page, pageErrors }) => {
    const path = `/admin/mida/fontes/${ids.sourceKey}`;
    await openDetail(page, path);

    await expect(heading(page, 1, SOURCE_NAME)).toBeVisible();
    await expect(heading(page, 2, 'Documentos')).toBeVisible();
    done(pageErrors, path);
  });
});

test.describe('Academia — agendamento (direção)', () => {
  test.use({ role: 'academyDirector' });

  test('/academia/calendario/{id}: abre os detalhes do agendamento', async ({ page, pageErrors }) => {
    const path = `/academia/calendario/${ids.scheduleId}`;
    await openDetail(page, path);

    await expect(heading(page, 2, 'Detalhes do Agendamento')).toBeVisible();
    await expect(page.getByText(SCHEDULE_TITLE).first()).toBeVisible();
    done(pageErrors, path);
  });
});

test.describe('Academia — agendamento (formador)', () => {
  // O agendamento do seed é do formador desta conta (formador_id = a ficha dele).
  test.use({ role: 'trainer' });

  test('/academia/formador/calendario/{id}: o formador abre o seu agendamento', async ({ page, pageErrors }) => {
    const path = `/academia/formador/calendario/${ids.scheduleId}`;
    await openDetail(page, path);

    await expect(heading(page, 2, 'Detalhes do Agendamento')).toBeVisible();
    await expect(page.getByText(SCHEDULE_TITLE).first()).toBeVisible();
    done(pageErrors, path);
  });
});

test.describe('Academia — resultado de uma tentativa (formando)', () => {
  test.use({ role: 'trainee' });

  test('/academia/tentativas/{id}: o formando abre a sua tentativa submetida', async ({ page, pageErrors }) => {
    const path = `/academia/tentativas/${ids.attemptId}`;
    await openDetail(page, path);

    await expect(heading(page, 2, QUIZ_TITLE)).toBeVisible();
    await expect(page.getByText('Quiz submetido com sucesso!')).toBeVisible();
    done(pageErrors, path);
  });
});

test.describe('Páginas públicas de RGPD (sem sessão)', () => {
  test('/publico/rgpd/{token}: o consentimento pendente de crédito abre com o nome do titular', async ({
    page,
    pageErrors,
  }) => {
    const path = `/publico/rgpd/${ids.rgpdToken}`;
    await openDetail(page, path);

    await expect(heading(page, 1, 'A tua privacidade é importante para nós')).toBeVisible();
    await expect(heading(page, 2, 'Olá, Cliente RGPD E2E!')).toBeVisible();
    done(pageErrors, '/publico/rgpd/<token>');
  });

  test('/publico/rgpd-imobiliario/{token}: o consentimento pendente de imobiliário abre com o nome do proprietário', async ({
    page,
    pageErrors,
  }) => {
    const path = `/publico/rgpd-imobiliario/${ids.rgpdImobToken}`;
    await openDetail(page, path);

    await expect(heading(page, 1, 'A tua privacidade é importante para nós')).toBeVisible();
    await expect(heading(page, 2, 'Olá, Dono RGPD E2E!')).toBeVisible();
    done(pageErrors, '/publico/rgpd-imobiliario/<token>');
  });
});
