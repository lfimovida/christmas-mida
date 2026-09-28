# Evals da Mida — suite de regressão de comportamento

A escolha de ferramenta da Mida não é decidida por código: é decidida por
**prosa**. O *system prompt* (`MidaSystemPrompt`) e as ~43 descrições
model-facing do catálogo (`MidaToolRegistry::catalog()`) são o único sítio onde
está escrito que «quanto ganhei em julho?» deve ir a `get_commission_summary` e
não a `list_commission_policies`.

Prosa não tem compilador. Antes desta suite, encurtar uma descrição ou reescrever
um parágrafo do prompt podia partir a pergunta mais feita da aplicação **sem um
único teste a ficar vermelho**.

A suite tem duas metades:

| | O que prova | Custa | Corre |
|---|---|---|---|
| **Offline** | Que a ferramenta certa *existe*, é *oferecida àquele role*, declara os *argumentos* de que a resposta depende, e que as ferramentas de escrita têm `dry_run` | nada | sempre |
| **Live** | Que o modelo *escolhe* mesmo essa ferramenta | tokens Azure | só com `MIDA_EVAL_LIVE=1` |

A metade offline é a que bloqueia um merge. Um modelo não consegue escolher uma
ferramenta que nunca lhe é mostrada — por isso uma falha offline é sempre também
uma falha do assistente real.

---

## Ficheiros

```
tests/Fixtures/MidaEvalCases.php        o dataset (fonte única de verdade)
tests/Fixtures/MidaEvalGrader.php       a avaliação de um caso (offline e live)
tests/Fixtures/MidaFakeProvider.php     o duplo do Azure OpenAI
tests/Unit/Mida/MidaEvalOfflineTest.php      o dataset, caso a caso
tests/Unit/Mida/MidaPromptInvariantsTest.php as regras do system prompt
tests/Feature/Mida/MidaChatLoopTest.php      o turno completo com o duplo
tests/Feature/Mida/MidaLiveEvalTest.php      a suite live (skipped por omissão)
app/Console/Commands/MidaEvalCommand.php     `php artisan mida:eval`
```

O dataset é **partilhado**: os testes e o comando avaliam exactamente os mesmos
casos com o mesmo grader, para que um caso não possa significar uma coisa em CI e
outra na linha de comandos.

---

## Como correr

```bash
# offline — sem rede, sem base de dados, sem chave de API
vendor/bin/phpunit --filter 'Mida(Eval|Prompt|ChatLoop)'
php artisan mida:eval

# a filtrar, enquanto se mexe numa descrição
php artisan mida:eval --domain=leads
php artisan mida:eval --role=Consultant
php artisan mida:eval --case=commissions.month_summary
php artisan mida:eval --details        # mostra o «porquê» de cada caso que falha

# live — pergunta mesmo ao modelo (gasta tokens)
MIDA_EVAL_LIVE=1 vendor/bin/phpunit --filter MidaLiveEvalTest
php artisan mida:eval --live
```

`php artisan mida:eval` sai com **código != 0** se algum caso falhar, por isso
entra directamente num pipeline.

> Usar `vendor/bin/phpunit`, **não** `php artisan test` (problema conhecido de 419
> neste repositório).

### O que corre em CI

Tudo excepto `MidaLiveEvalTest`, que se auto-skipa sem `MIDA_EVAL_LIVE=1`. Nada
na metade offline toca no MySQL: `MidaChatLoopTest` constrói o seu próprio
esquema SQLite em memória (a tabela `users` mínima mais as duas migrations reais
da Mida), porque uma suite de evals que só corre onde há um MySQL à escuta é uma
suite de evals que não corre.

A suite live **nunca escreve nada**: pede um turno ao provider e lê o *nome* da
ferramenta escolhida. Não executa a ferramenta — nem sequer em dry-run.

---

## Acrescentar um caso

Uma linha em `MidaEvalCases::rows()`. Nada mais.

```php
[
    'id' => 'leads.reassign',              // único, "<domínio>.<slug>"
    'domain' => 'leads',                   // tem de estar em self::DOMAINS
    'role' => 'TeamDirector',              // um role real da plataforma
    'prompt' => 'passa a lead 7 para o Pedro',   // o que o utilizador escreve, PT-PT
    'expect' => 'tool',                    // tool | no_tool | no_capability
    'tool' => 'update_lead_owner',
    'required_args' => ['lead_id'],        // sem isto a resposta é inútil
    'write' => true,                       // → exige dry_run
    'not_offered_to' => ['Consultant'],    // roles que não podem ver a ferramenta
    'why' => 'Reatribuir uma lead move comissão futura.',
],
```

Campos por tipo de caso:

- **`expect => 'tool'`** — `tool` obrigatório. Opcionais: `required_args`
  (têm de estar declarados no schema JSON), `forbidden_args` (argumentos que este
  role não pode enviar; o schema tem de dizer que são restritos), `write`,
  `not_offered_to`.
- **`expect => 'no_tool'`** — ela tem de recusar. `denied_tool` nomeia a
  ferramenta que **não** pode estar no catálogo daquele role.
- **`expect => 'no_capability'`** — ela não pode ter *sequer* essa capacidade.
  `absent_tools` são substrings que nenhum nome de ferramenta pode conter, em
  **nenhum** dos 20 roles (ex.: `delete`, `apagar`, `permission`).

O campo `why` é obrigatório (há um teste a verificá-lo): uma linha a dizer o que
parte em produção se o caso regredir. Um caso que ninguém consegue justificar é um
caso que ninguém vai arranjar.

Depois: `php artisan mida:eval --case=<id>`.

---

## Ler uma falha

### Offline

```
  commissions.month_summary (offline) — "quanto ganhei de comissões em julho?"
    · 'get_commission_summary' no longer declares the 'month' argument this question depends on.
```

A mensagem diz sempre **o que mudou**, não «expected true, got false». Os três
padrões:

- *«is not offered to X»* — o `roles` da ferramenta no catálogo mudou, ou a
  constante de roles que ele referencia (`PROCESS_VIEW_ROLES`, `TEAM_ROLES`, …).
  Ou é uma regressão de acesso, ou o dataset tem de acompanhar uma decisão nova.
- *«no longer declares the 'X' argument»* — alguém tirou uma propriedade do
  schema. O modelo deixa de ter como passar o filtro e passa a responder com o
  conjunto todo, ou a inventar.
- *«leaked into the X catalogue»* — uma ferramenta apareceu num role que não a
  pode ter. É um bug de acesso a dados; trata-se primeiro.

Um `no_capability` a falhar (*«Role X is offered 'Y', whose name contains the
forbidden capability»*) quer dizer que alguém deu à Mida uma ferramenta
destrutiva. Isso é uma decisão de produto, não um teste a corrigir: fala com quem
a acrescentou antes de mexer no dataset.

### Live

```
Mida live eval: 27/30 correct.

  leads.contact_attempt   Consultant   Expected 'record_lead_contact_attempt', model chose 'add_lead_note'.
```

Uma falha live com o offline verde significa que a ferramenta **está lá** e o
modelo não lhe chegou — ou seja, é um problema de *descrição*, não de catálogo.
Normalmente a cura é distinguir melhor duas descrições vizinhas (`add_lead_note`
vs `record_lead_contact_attempt` é o caso clássico), não alongar o prompt.

A suite live compara com um **piso**, não com a perfeição: o modelo é
não-determinístico. O piso é 80%, ajustável com `MIDA_EVAL_LIVE_MIN` (rácio, ex.
`0.9`). À parte disso, `test_the_high_stakes_cases_are_always_right` corre quatro
casos que têm de acertar sempre — os que, ao falhar, dão um número de dinheiro
errado ou uma cláusula inventada.

---

## O duplo do provider

`MidaFakeProvider` implementa `MidaProvider` e é injectado no contentor por cima
do `AzureOpenAIProvider`. Faz duas coisas:

1. **Grava** cada pedido que o `MidaChatService` constrói — o array de mensagens
   (system prompt, histórico, o turno `assistant` com `tool_calls`, os turnos
   `tool` com o resultado) e o catálogo oferecido. Isso é código nosso, logo pode
   ser afirmado ao carácter e de graça.
2. **Reproduz** um guião — `willCallTool(...)->willAnswer(...)` — para que o ciclo
   de ferramentas, o protocolo de dry-run e o caminho de erro corram de ponta a
   ponta sem rede, sem custo e sem flakiness.

Os argumentos são devolvidos como *string* JSON, tal como o Azure os devolve, de
propósito: um duplo que passasse um array escondia um bug de desserialização.

---

## O que se consegue afirmar offline vs só live

**Offline (determinístico, sempre):**

- a ferramenta existe e é oferecida àquele role — e **não** aos roles que não a
  podem ter;
- os argumentos de que a resposta depende continuam no schema;
- toda a ferramenta de escrita está registada como escrita e declara `dry_run`
  (verificado para **todas** as ferramentas do registry, não só as do dataset);
- um `dry_run` em falta faz *preview*, não escrita (fail-safe);
- uma escrita com campos a menos devolve `missing_fields` em vez de inventar
  dados do cliente;
- o re-check de role em tempo de execução recusa uma ferramenta que o modelo
  alucine fora do seu catálogo;
- uma ferramenta que rebenta devolve JSON com uma frase em PT-PT — nunca um stack
  trace, um caminho de ficheiro ou SQL;
- o ciclo de ferramentas tem limite e força uma resposta final sem ferramentas;
- o prompt mantém as regras de idioma, âmbito, honestidade e o protocolo de
  escrita completo (7 passos), e **nunca anuncia** uma ferramenta que aquele role
  não tem.

**Só live (não-determinístico, opt-in):**

- que o modelo escolhe mesmo a ferramenta certa para aquela frase;
- que recusa uma pergunta fora de âmbito em vez de chamar alguma coisa;
- que distingue pares de descrições vizinhas.

---

## Lacunas conhecidas

Escritas de propósito, para que ninguém leia esta suite como mais garantia do que
ela dá:

1. **Não valida o conteúdo da resposta.** Afirma-se qual a ferramenta e quais os
   argumentos, nunca se o texto PT-PT final está correcto, bem formatado ou sem
   alucinações sobre os dados devolvidos.
2. **Não cobre conversas multi-turno reais.** O ciclo confirmar → `dry_run=false`
   é testado com um guião; que o *modelo* espere mesmo pelo «sim» antes de gravar
   só a suite live poderia mostrar, e hoje ela faz um turno por caso.
3. **O scoping ao nível da query fica noutro sítio.** Que o role A não *lê* linhas
   do role B é `tests/Feature/MidaToolScopingTest.php` (precisa de MySQL). Estes
   evals param no catálogo e no schema.
