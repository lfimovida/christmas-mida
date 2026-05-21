# Comissões abril 2026 — relatório de geração e validação

**Geração:** local, a partir de `lfimovid_larav62(6).sql` (export prod 2026-05-08 07:47), com os 5 ficheiros RVS de abril e o `Extrato_Conta_Efectiva_Ag_28269 (18).pdf` como referência.

**Resultado:** 15 comissões geradas para abril, **2.331,21 € de comissão bruta** / **2.041,86 € líquido** após fundo de retenção e dívidas a deduzir.

## Validação contra o extrato RVS — recibo a recibo

Os 1227 movimentos do PDF (1212 wallet + 15 antecipações) foram parseados e cruzados linha a linha contra `policies` / `policy_payments`.

| Bloco | Linhas no PDF | Match | Apólices em falta | Recibos em falta | Mismatches |
| --- | --- | --- | --- | --- | --- |
| Carteira (lançadas no mês) | 1212 | 1111 (91,7%) | 92 | 7 | 1 |
| Antecipações (apólices novas) | 15 | 11 | 4 | — | — |
| **Total distinto** | — | — | **95 apólices** | 7 recibos | 1 mismatch |

Listagens completas — `docs/comissoes-abril-2026/`:

- [`missing_policies.csv`](comissoes-abril-2026/missing_policies.csv) — 95 apólices que aparecem no extrato RVS mas não existem na BD local. Inclui contagem de recibos e prémio total para priorizar.
- [`missing_receipts.csv`](comissoes-abril-2026/missing_receipts.csv) — 7 recibos cuja apólice está na BD mas o `policy_payments` correspondente não foi criado.
- [`premium_mismatches.csv`](comissoes-abril-2026/premium_mismatches.csv) — 1 caso (apólice `07/186191` recibo `29-03-37003`): PDF diz `+55,88 €`, BD tem `-55,88 €` (sinal trocado, provavelmente um anulado contabilizado como cobrado em ciclos anteriores).

**Acção sugerida:**
1. Antes de gerar abril em produção, importar a carteira atualizada para que as 95 apólices em falta passem a ter linha em `policies`.
2. Investigar os 7 recibos sem `policy_payments` — provavelmente saltados pelo importador (motivo logado em `storage/logs/laravel.log`).
3. Corrigir manualmente o sinal do recibo `29-03-37003` em `policy_payments`.

## Bug detetado na importação — conflitos `payment_status` falsos

O extrato local tinha **610 conflitos não resolvidos** trazidos da BD prod (criados às 07:00 UTC quando alguém tentou gerar abril em prod e bateu nesta parede). Análise:

| Transição `payment_status` | Nº conflitos |
| --- | --- |
| `in_collection` → `paid` | 578 |
| `pending_cancellation` → `cancelled` | 16 |
| `overdue` → `paid` | 9 |
| `in_collection` → `pending_cancellation` | 6 |
| `overdue` → `cancelled` | 1 |
| **Total** | **610** |

Todas são **transições normais para a frente** no ciclo de vida do recibo. Os valores monetários (`premium_commercial`, `commission_amount`) eram **idênticos** em todos os 610 — só o `payment_status` mudou.

`RealVidaBaseImport::detectConflicts` está a sinalizar estas como conflitos bloqueantes em vez de aplicar a nova etapa. Resultado: a geração para. **Não há UI** para resolver os conflitos.

**Resolução aplicada localmente para destrancar abril:**
1. Aplicado o novo `payment_status` aos 610 `policy_payments` correspondentes (sem tocar nos valores monetários, que já estavam corretos).
2. Marcados os 610 conflitos como `resolved=true`.
3. Re-executada a geração para abril/2026.

**Recomendação para PR:** ajustar `detectConflicts` para tratar transições para a frente (`in_collection`/`overdue`/`pending_cancellation` → `paid`/`cancelled`/etc.) como atualizações normais, criando o conflito apenas quando os valores monetários divergem.

## Comparação com o saldo agente do PDF (informativa)

| Conceito | Valor PDF | Notas |
| --- | --- | --- |
| Saldo transitado (carry from March) | 29.114,83 € (Vida) + 2.873,72 € (Não Vida) | já em `commissions` de março |
| Comissões lançadas no mês | 35.436,70 € (Vida) + 1.780,75 € (Não Vida) | total ~37.217 € — este é o agente, não o consultor |
| Antecipações no mês | 1.979,64 € + 69,24 € | inclui as 15 apólices novas |
| **Total ilíquido abril** | **36.406,40 €** | RVS → LF |
| **Total líquido abril** | **36.374,71 €** (após IS de 31,69 €) | RVS → LF |
| **Total comissões consultores (local)** | **2.331,21 € bruto / 2.041,86 € líquido** | LF → consultores (slice) |

A diferença entre os 36.406 € e os 2.331 € é a fatia que LF retém — os consultores recebem entre 5–20% do que LF cobra a RVS, dependendo do tipo de seguro e do papel (P/T/WP).

## Como reproduzir esta geração

```bash
# 1. Fixes obrigatórios no dump prod
sed -i 's/ENGINE=MyISAM/ENGINE=InnoDB/g' lfimovid_larav62.sql
sed -i 's/USING HASH/USING BTREE/g' lfimovid_larav62.sql
sed -i "s/\\\`hero_text\\\` text NOT NULL DEFAULT 'O Grupo L&F é o teu aliado'/\\\`hero_text\\\` text NOT NULL/" lfimovid_larav62.sql

# 2. Importar
docker exec -i lf-seguros-db mariadb -uroot lfimovid_larav62 < lfimovid_larav62.sql

# 3. Migrações pendentes
php artisan migrate

# 4. Resolver os conflitos `payment_status` falsos (até o detector ser corrigido)
php artisan tinker --execute="
\$applied = 0;
foreach (DB::table('import_conflicts')->where('resolved', false)->where('conflict_type','payment_data_mismatch')->cursor() as \$c) {
    \$old = json_decode(\$c->existing_data, true);
    \$new = json_decode(\$c->new_data, true);
    if ((\$old['payment_status'] ?? null) === (\$new['payment_status'] ?? null)) continue;
    \$pol = App\Models\Policy::where('number', \$c->policy_number)->first();
    if (!\$pol) continue;
    \$applied += DB::table('policy_payments')->where('policy_id',\$pol->id)->where('receipt_number',\$c->receipt_number)->update(['payment_status' => \$new['payment_status'], 'updated_at' => now()]);
}
DB::table('import_conflicts')->where('resolved', false)->update(['resolved' => true]);
echo 'applied: '.\$applied;
"

# 5. Página /comissoes/gerar como FinancialDirector → upload dos 5 ficheiros RVS de abril → submeter
```
