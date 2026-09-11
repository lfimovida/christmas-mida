# Como acrescentar uma ferramenta à Mida

Tudo vive em `app/Services/Mida/MidaToolRegistry.php`. Uma ferramenta são três
peças, sempre as mesmas: uma entrada no **catálogo**, um caso no **dispatch** e um
**método privado** que a executa.

---

## 1. Declarar no catálogo

`catalog()` devolve `nome => ['roles' => …, 'def' => …]`.

```php
'get_wallet_status' => [
    'roles' => '*',                 // ou uma lista de nomes de role
    'def' => [
        'name' => 'get_wallet_status',
        'description' => 'Situação da carteira (wallet): API da carteira viva, …',
        'parameters' => [
            'type' => 'object',
            'required' => ['year'],  // opcional
            'properties' => [
                'year' => ['type' => 'integer', 'description' => '…'],
                'limit' => ['type' => 'integer', 'description' => 'Máx. (1-40, por omissão 15).'],
            ],
        ],
    ],
],
```

Regras:

- `roles` é `'*'` **apenas** quando o âmbito é aplicado dentro do método (ex.:
  comissões, que são sempre self-scoped). Se a ferramenta só faz sentido para
  algumas funções, use uma constante de role (`self::PROCESS_VIEW_ROLES`,
  `self::TEAM_ROLES`, …) e não uma lista solta.
- A **descrição é a interface** — é a única coisa que o modelo lê para decidir se
  chama a ferramenta. Escreva-a em PT-PT, diga o que devolve *e* quando usar
  (dê exemplos de perguntas). Uma descrição curta demais faz a ferramenta ser
  chamada para a pergunta errada; o teste de catálogo exige > 40 caracteres.
- Para uma ferramenta sem parâmetros use `'parameters' => ['type' => 'object', 'properties' => (object) []]`
  — o `(object)` é necessário para o JSON sair `{}` e não `[]`.

## 2. Ligar ao dispatch

Em `execute()`, dentro do `match ($name)`:

```php
'get_wallet_status' => $this->getWalletStatus($args, $user),
```

`execute()` já revalida a função do utilizador antes de chamar (defesa em
profundidade — o catálogo filtra, mas a execução volta a verificar) e apanha
qualquer `Throwable`, devolvendo-o como erro de ferramenta.

## 3. Implementar com o âmbito da UI

**Nunca invente regras de visibilidade.** Reutilize o mesmo helper/serviço que o
controlador usa, ou espelhe-o com um comentário a dizer o que espelha:

| Domínio | O que reutilizar |
|---|---|
| Processos de crédito | `visibleProposalsQuery()` (espelha `ProcessManagementController::getFilteredProposalsQuery`) |
| Carteira Real Vida | `AtRiskPolicyService::scopeFor()` + os métodos do serviço |
| Comissões | `resolveCommissionTarget()` + `commissionMonthVisible()` |
| Leads | `visibleLeadsQuery()` (leitura) e `ownsLead()` (escrita) |
| Equipa | `User::getTeamMembers()` |

Se as regras forem ambíguas, **escolha o âmbito mais estreito** e registe a
decisão em `docs/mida/CAPABILITIES.md` §5.

### Formato da resposta

Devolva sempre `$this->ok([...])` ou `$this->fail('mensagem em PT-PT')`.

O modelo tem orçamento de tokens (`MIDA_MAX_TOKENS`, `max_tool_iterations`), por
isso:

- limite obrigatório com tecto: `min(max((int) ($args['limit'] ?? 15), 1), 40)`;
- devolva `returned` **e** `total_matching`, para a resposta poder dizer quantos
  registos existem sem os enviar todos;
- só campos úteis — nada de blobs, JSON cru, HTML, caminhos de ficheiros ou
  colunas de PII sensível (saúde, CC, morada, IP);
- valores monetários arredondados a 2 casas; datas como string.

## 4. Ferramentas de escrita

Uma ferramenta de escrita **tem** de:

1. estar em `self::WRITE_TOOLS` (é isso que a põe na lista do system prompt);
2. declarar `dry_run` em `required` e em `properties`;
3. validar o acesso ao recurso **antes** da pré-visualização;
4. devolver `$this->preview('nome', [...])` quando `$this->isDryRun($args)` — que
   trata tudo o que não seja um `false` explícito como pré-visualização;
5. persistir **através do controlador real**, com `invokeController()` e um
   `Request` sintético de `makeRequest()`:

```php
return $this->invokeController(
    fn () => app(LeadController::class)
        ->addNote($this->makeRequest(['note' => $note], $user), $lead->id),
    $user
);
```

Nunca escreva directamente no modelo: passar pelo controlador garante que
autorizações, validação, notificações e efeitos laterais (RGPD, `pending_side`,
histórico) não divergem da UI. Os controladores lêem o utilizador de
`Auth::user()`, que numa chamada da Mida é o próprio utilizador da sessão.

**Não invente fluxos.** Só se cria uma ferramenta de escrita quando já existe um
endpoint limpo que faz exactamente aquilo.

### Ferramentas que devolvem um *redirect*

Os controladores que servem formulários Inertia respondem com `redirect()`, não
com JSON: o sucesso é um destino e o erro é `back()->withErrors()`. Para esses,
`invokeController()` aceita um terceiro argumento, `$onRedirect`, que recebe a
resposta e devolve o resultado da ferramenta — é lá que se lê o id do que acabou
de ser criado:

```php
return $this->invokeController(
    fn () => app(ProcessManagementController::class)->store($this->makeRequest($payload, $user)),
    $user,
    fn ($response) => $this->createdProcessFromRedirect($response)  // lê /processos/detalhe/{id}
);
```

`invokeController()` compara o saco de erros da sessão **antes e depois** da
chamada: só um saco que mudou é atribuído a esta chamada (o erro que o browser
do utilizador tenha acabado de piscar continua na sessão durante este pedido).

**Devolva sempre o id e o URL do que criou.** É com isso que a Mida responde
«Criei o processo #123 — /processos/detalhe/123»; sem isso ela é obrigada a
inventar, e a regra é não inventar.

## 5. Formulários em vários passos (`missing_fields`)

Criar um processo de crédito precisa de sete campos obrigatórios. Pedi-los todos
de uma vez ("dá-me os dados do cliente") é como a Mida acaba a inventar metade.
O padrão é o oposto: **a ferramenta diz o que falta, a conversa preenche**.

Declare um *field spec* e chame `collectFields()` **antes de tudo o resto** —
antes da pré-visualização, e obviamente antes de escrever:

```php
private function createCreditProcess(array $args, User $user): array
{
    if ($form = $this->collectFields('create_credit_process', $this->creditProcessFields($args), $args)) {
        return $form;   // missing_fields ou invalid_fields — nada foi escrito
    }
    // … normalizar, isDryRun(), invokeController()
}
```

O spec é `campo => ['label' => …, 'required' => …, 'type' => …, 'allowed' => …, 'example' => …, 'hint' => …]`:

- **`label`** é obrigatório e é o que a Mida diz em voz alta — escreva-o como a
  etiqueta do formulário («Data de nascimento do cliente»), não como o nome da
  coluna.
- **`required`** é `true`/`false` **ou um callable** que recebe os `$args`, para
  os campos condicionais (`second_holder_name` só é obrigatório quando
  `has_second_holder`).
- **`allowed`** faz duas coisas: entra na pergunta como lista de opções e valida
  o que veio. Um valor fora da lista devolve `invalid_fields` — o modelo mostra
  as opções e **não escolhe pelo utilizador**.
- **`hint`** é para regras que não cabem no label («mínimo 5 caracteres; segue no
  email ao cliente»).

`collectFields()` devolve `null` quando está tudo lá, e caso contrário um
resultado `ok` (não um erro — é um estado da conversa) com:

```json
{
  "status": "missing_fields",
  "tool": "create_credit_process",
  "missing_fields": [{"field": "client_email", "label": "Email do cliente", "type": "string", "hint": "…"}],
  "optional_fields": [...],
  "already_collected": {"client_name": "Maria Silva"},
  "note": "…peça UM de cada vez, nunca invente dados de cliente…"
}
```

Três regras que não se negoceiam:

1. **A ferramenta não tem memória.** Cada chamada é independente: o modelo tem de
   reenviar tudo o que já recolheu. É por isso que a resposta inclui
   `already_collected` — para o modelo se ver a si próprio.
2. **`missing_fields` nunca escreve.** É a primeira coisa que o método faz, antes
   até de resolver o recurso quando isso não for preciso para saber o que falta.
3. **Os campos de cliente nunca têm valor por omissão.** Prioridade pode ter
   («media»); um email, uma data de nascimento ou um motivo de cancelamento, não.
   O `ACTION_PROTOCOL` do system prompt diz isto ao modelo; o spec é o que o
   torna verdade.

O fluxo completo de uma acção é portanto: `missing_fields` (n vezes) →
`dry_run=true` → confirmação do utilizador → `dry_run=false` → id + URL.

## 6. Testes

Dois ficheiros, com propósitos distintos:

- `tests/Unit/MidaToolCatalogTest.php` — **não precisa de base de dados**. Usa um
  `User` anónimo que responde `getRoleNames()` sem tocar na BD. Acrescente aqui:
  a ferramenta aparece para as funções certas, **não** aparece para as erradas, a
  descrição é substantiva e (se for de escrita) exige `dry_run`.
- `tests/Feature/MidaToolScopingTest.php` — `RefreshDatabase`. Acrescente aqui o
  teste de âmbito ao nível da *query*. **Semeie sempre um segundo utilizador
  cujos dados não podem aparecer** — sem ele, o teste continua a passar com a
  cláusula de âmbito apagada, que é exactamente como uma fuga chega a produção.
  Para ferramentas de escrita, teste: (a) a pré-visualização não grava nada,
  (b) sem o argumento `dry_run` continua a ser pré-visualização, (c) um recurso
  fora do âmbito é recusado, (d) com `dry_run=false` grava.

Correr:

```bash
vendor/bin/phpunit tests/Unit/MidaToolCatalogTest.php
vendor/bin/phpunit tests/Feature/MidaToolScopingTest.php
```

Para uma ferramenta com `collectFields()` acrescente ainda ao teste unitário (que
não precisa de BD, via `ReflectionMethod`): falta um campo obrigatório → `missing_fields`
com o `label` certo; um valor fora do `allowed` → `invalid_fields`; um campo
condicional só é exigido quando a condição se verifica.

Cuidado com um nome de método já usado pelo `TestCase` do Laravel — um
`private function call()` num teste de Feature é um erro fatal em tempo de
carregamento da classe e faz o ficheiro inteiro deixar de correr sem que
nenhum teste falhe. Os *helpers* deste ficheiro chamam-se `runTool()` por isso.

Use `vendor/bin/phpunit` e **não** `php artisan test` (problema conhecido de 419
em algumas máquinas). O `MidaToolScopingTest` precisa de MySQL: o conjunto de
migrações contém SQL específico do MySQL (`information_schema`, `ENGINE=`), pelo
que a suite não corre em SQLite em memória.

## 7. Prompt

Se a ferramenta abrir uma área nova da plataforma, actualize também:

- o "MAPA DA PLATAFORMA" em `MidaSystemPrompt::PLATFORM_MAP` (para a Mida saber
  encaminhar mesmo onde não tem ferramenta);
- a tabela em `docs/mida/CAPABILITIES.md`.
