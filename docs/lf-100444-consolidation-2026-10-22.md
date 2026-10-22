# LF-100444 / #589 — incremento RGPD dos cenários bancários

Incremento sobre `78b55e5eb014f7964f27fcadda0fe6405c89f0e2`, preservando a
implementação F01 e a integração com main já publicadas. O âmbito limita-se ao
expurgo, inventário de retenção e testes; não altera escolhas, cálculos, envios,
permissões ou o funcionamento normal dos cenários bancários.

## Correção

`SimulationMapService::scenarioFingerprint()` não produz necessariamente um
hash: pode devolver `name:` seguido de texto livre, ou tipo/chave do cenário.
Esse texto pode identificar o titular. A retirada de consentimento elimina agora
`proposals.bank_choice_scenario_fingerprint` e
`proposals.bank_selected_scenario_fingerprint` em `anonymiseProcessFreeText()`.

- `app/Services/RgpdConsentWithdrawalService.php`: coloca os dois campos a NULL,
  apenas no processo cujo consentimento é retirado.
- `tests/Feature/RgpdPurgeGapsTest.php`: verifica eliminação dos dois campos e
  preservação dos mesmos campos num processo vizinho. Testes anteriores mantidos.
- `tests/Feature/RgpdRetentionInventoryTest.php`: classifica ambos os campos como
  expurgados, substituindo a classificação antiga do cenário enviado e cobrindo
  o cenário escolhido, até agora não classificado.
- `tests/Unit/MidaPrivateQueriesTest.php`: compara a base selecionada com a
  configuração efetiva, mantendo as asserções de retry/deadlock. Os testes herdam
  as guardas de isolamento; não se altera a base da aplicação.

## Evidência da falha exata

Executou-se uma cópia local ignorada do teste de inventário original de
`78b55e5eb`, alterando apenas o nome da classe para permitir a reprodução.
`test_every_free_text_column_is_classified` falhou exclusivamente por
`proposals.bank_selected_scenario_fingerprint`: 1 teste, 1 falha esperada,
zero erros. A versão atual do inventário passou os 12 testes / 801 asserções.

Assim, a classificação nova resolve a falha exata do inventário. Separadamente,
a alteração do serviço e a regressão de expurgo corrigem e demonstram a eliminação
física dos valores; não se confunde passar o inventário com provar esse expurgo.

## Validação do incremento

- Nova execução focada: **41 testes / 988 asserções**, zero falhas/erros/skips:
  inventário 12/801, gaps de expurgo 20/151, queries privadas 4/19 e seleção de
  cenário 5/17.
- Bateria MIDA/RGPD previamente executada neste mesmo delta PHP sobre `78b55e5eb`:
  **510 testes / 5 791 asserções**, zero falhas/erros/skips. Os quatro ficheiros
  PHP foram comparados por SHA-256 com essa execução antes da publicação.
- Lint dos quatro PHP e `git diff --check` aprovados. Não se alterou frontend;
  build/JS e a suite completa do repositório não foram repetidos.
- MariaDB exclusiva `127.0.0.1:3319/test_mida_589_21oct`, com preflight de porta,
  nome e datadir antes de PHPUnit. Instância encerrada no fim. Sem usar 3306.
- Providers sintéticos e HTTP externo bloqueado; sem chamadas pagas, LLM real,
  alterações de DEV/produção, Meetings, #612, merge ou deploy.

Os runners, a reprodução anterior e os logs/JUnit ficam em
`.local-validation/incremental-22oct/`, ignorados pelo Git. Não acompanham o
commit ambientes, credenciais, bases, gravações ou artefactos temporários.

A worktree de publicação é `lf-100444-consolidated-22oct`. As cópias históricas
foram preservadas; não se publica o seu index nem patches antigos sobre o estado
remoto atual. Para os contratos F01 herdados, consultar
[a revisão da base](mida-f01-review-2026-10-22.md) e
[o lifecycle](mida-f01-lifecycle.md). A revisão humana/adversarial do commit
publicado continua necessária; esta validação não autoriza merge nem ativação.
