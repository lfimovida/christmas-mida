# Contas de QA em dev (LF-100274)

`database/seeders/QaAccountsSeeder.php` — uma conta por papel, mais o mínimo de
produção no mês corrente que as torna verificáveis.

```bash
php artisan db:seed --class='Database\Seeders\QaAccountsSeeder'
```

Em dev corre-se como o utilizador da app (`docker exec -u www-data …`), nunca como root, senão os ficheiros do disco privado ficam de root.

**Correr isto como ÚLTIMO passo de cada refresh do dump de produção para dev.**
É a única parte que interessa: o seeder em si não protege de nada se não for
chamado. As contas já existiram uma vez em dev e um refresh comeu-as — o que
não está no procedimento decai sempre para zero.

## O que cria

| Conta | Papel | Supervisor |
| --- | --- | --- |
| `qa+nationalcoordinator@invalid.example` | NationalCoordinator | — |
| `qa+juniordistrictdirector@invalid.example` | JuniorDistrictDirector | — |
| `qa+teamdirector@invalid.example` | TeamDirector | DDJ |
| `qa+consultant@invalid.example` | Consultant | DE |
| `qa+administrativecoordinator@invalid.example` | AdministrativeCoordinator | — |
| `qa+consultor1@invalid.example` | Consultant | DE |
| `qa+consultor2@invalid.example` | Consultant | DE |
| `qa+consultor3@invalid.example` | Consultant | Consultor 1 |
| `qa+consultor4@invalid.example` | Consultant | DDJ |
| `qa+formando@invalid.example` | Trainee | — |

Password (todas): `QaLf2026!seed`.

O domínio `.example` é reservado pela RFC 2606 e **não consegue entregar** — que
é a propriedade que interessa numa máquina onde o `MAIL_MAILER` é SMTP a sério.

A hierarquia tem três níveis de propósito. Com uma equipa plana, «Com a equipa» e
«Individual» dão o mesmo número e o separador Equipa nem oferece o interruptor
(`team.scope_available`), por isso o `Consultor 3` reporta ao `Consultor 1` e não
ao Director de Equipa.

Produção no mês corrente, por cada conta que vende (os dois coordenadores não
vendem — as dashboards deles lêem a rede inteira ou a empresa inteira):

- 3 apólices — 2 activas iniciadas no mês, 1 iniciada há 4 meses e **cancelada**
  no mês (o cartão «Canceladas» filtra por `cancel_date`, não por `start_date`);
- 4 propostas de seguro — 2 pendentes em estados **diferentes**, 1 recusada,
  1 aprovada;
- para três delas, 4 processos de crédito — 1 agendado, 1 escriturado **com**
  escritura registada, 1 escriturado **sem** (o cartão «Por registar» é
  precisamente a ausência da linha em `fundings`), 1 em curso.

Dados de validação (LF-100611), todos do `Consultor 2`. Os processos e a lead
têm datas de há dois meses (não mexem nos cartões do mês); as linhas da
Academia (formando, turma, inscrição) têm a data do dia em que o seeder corre,
por isso a dashboard da Academia conta mais 1 turma e 1 formando (aceite):

- turma `[QA] Turma de Formação` com o formando `qa+formando` inscrito (abre «A
  Minha Formação»; o currículo vem dos módulos activos do dump);
- processo `QA-CR-…` em «Recusado RGPD» e a lead `qa+lead-recusado-rgpd` ligada
  a ele (`leads.proposal_id`);
- processo `QA-CD-…` em «Documentos em validação» com 4 documentos: 2 por
  validar, 1 aprovado e 1 por validar **sem ficheiro** (a linha tem `path`, o
  disco não) — serve «Aprovar Seleção» com seleção mista. **Cada corrida repõe
  este cenário**: se alguém aprovou, rejeitou ou devolveu os documentos, o
  processo volta a «Documentos em validação» e os 4 documentos ao estado
  inicial (só estas linhas `[QA]`; outros ficheiros carregados ficam).

As datas são todas relativas a `now()`. Um seeder com datas fixas é exactamente o
que tornou o `TestDataSeeder2025` inútil: está preso a 2025-11-28 e os cartões
dele lêem zero hoje.

## Guarda

Recusa-se a correr com uma `RuntimeException` se:

1. `APP_ENV=production`;
2. `APP_ENV` não estiver em `local, dev, development, testing, staging`;
3. o host do `APP_URL` for um host de produção (`lfimovida.pt`).

As três perguntas são precisas porque **o dev da L&F corre com
`APP_ENV=staging`** — o ambiente sozinho não separa dev de produção.

## Idempotência

As chaves são determinísticas: `email` para utilizadores, `number` para apólices
(`QA-AP-…`), propostas (`QA-S-…`, `QA-C-…`) e escrituras (`QA-F-…`). Correr duas
vezes seguidas deixa a base exactamente igual — incluindo o hash da password, que
só é reescrito quando deixa de conferir (um `Hash::make` novo tem sal novo e
mudaria a linha a cada corrida).

O seeder **só insere**. Os únicos `UPDATE`s que emite são sobre linhas cujo email
já é `qa+…@invalid.example`, e apenas para repor o nome, o supervisor e a
password.

## A password tem de ser escrita por hash directo

`$user->password = 'x'; $user->save()` **não faz nada** numa conta que já tenha
password. `User::boot()` e `App\Casts\PasswordCast` repõem o hash original a não
ser que a rota em curso seja `password.store` ou `password.update`, e não se
queixam a ninguém. O seeder escreve por `DB::table('users')->update()`, e o teste
`QaAccountsSeederTest::test_a_password_autentica_mesmo` confirma o login em vez
de confirmar que o seeder correu.

## Como marcar — e como os relatórios devem excluir isto

**O que está implementado:** prefixo `[QA] ` no nome de cada utilizador e de cada
tomador, e prefixo `QA-` no `number` de cada apólice, proposta e escritura.

Isto resolve o *reconhecimento*: qualquer lista, ranking ou relatório que mostre
um nome ou um número mostra a marca, sem ninguém ter de saber que ela existe. É
uma propriedade que um filtro por domínio de email não tem — o email do
consultor não aparece num ranking de produção.

**O que se recomenda a seguir, e porquê:** uma coluna `users.is_synthetic`.

O reconhecimento não chega para *agregados*. Um `SUM(base_api)` por mês não
mostra nome nenhum: o número sai inflacionado e não há nada na página que o
denuncie. As três formas de tratar isso:

| | falha como | custo |
| --- | --- | --- |
| Filtrar por `email LIKE '%@invalid.example'` | **calada** — funciona até ao primeiro relatório escrito por quem não conhece a convenção, e esse não dá erro nenhum, dá um número errado | zero |
| Prefixo no nome | **calada** em agregados; alta em listas | zero |
| Coluna `users.is_synthetic` | **alta** — é uma coluna que aparece no esquema, que se vê num `DESCRIBE`, e sobre a qual se pode escrever um teste que percorre as queries de comissões e rankings | uma migração |

Num ambiente onde se conferem números verdadeiros de comissões e de rankings, a
coluna paga-se. A recomendação é fazê-la **com** o trabalho que a torna útil —
o filtro nas queries de comissões, rankings e produção — e não sozinha: uma
coluna que ninguém lê é pior do que nada, porque cria a confiança de que o
problema está tratado. Por isso fica fora deste PR e não dentro dele a meio.

Enquanto isso não existe, o que protege as comissões não é a marcação, é o que o
seeder **não** semeia (ver abaixo).

## O que o seeder NÃO semeia, de propósito

`commissions`, `commission_policies`, `salary_payments`, `policy_payments`.

A dashboard da Direcção Financeira lê esses agregados à escala da empresa, sem
filtro por utilizador. Semear lá dentro não punha números numa conta de QA —
punha-os nos totais que a L&F usa para conferir corridas de comissões reais. Como
nenhuma conta de QA tem linhas de comissão, nenhuma aparece numa corrida de
comissões, e o ranking por produção mostra-as com o `[QA]` à frente do nome.

Consequência: os cartões da Direcção Financeira (Pagamentos, Total, Despesas,
Carteiras) continuam a ler o que a empresa tem, e não ficam não-zero por causa
deste seeder. É intencional.
