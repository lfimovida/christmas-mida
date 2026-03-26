Francisco, segue update com todas as correções ao teu feedback de hoje de manhã:

**1. Apólices no PDF separadas corretamente:**
As canceladas apareciam misturadas com as ativas. Agora têm secção própria ("Cancelado de Produção Pessoal") a vermelho, distinguível das ativas. As apólices com 12+ meses já não aparecem em "Produção Pessoal" — estão na "Carteira de Clientes".

**2. Produção de Equipa no PDF:**
Já aparece como secção separada. No caso do Luís Bicho, a mesma apólice 07/186105 aparece em Produção Pessoal (comissão pessoal a 7%) e em Produção de Equipa (comissão de equipa a 7%). Precisamos confirmar contigo se o Diretor de Equipa recebe ambas as comissões sobre a mesma apólice.

**3. Financiamentos com impacto real:**
Criámos um financiamento real (FC-REAL-001, escritura de 200.000€) que passa pelo fluxo correto — marca-se como disponível para comissão e ao gerar comissões aparece no PDF com impacto no valor bruto (adiciona 600€: 200€ comissão + 400€ royal).

**4. Erro ao gerar comissões:**
Testámos a geração via web com os 5 ficheiros — 141 comissões, sem erros. O erro que tiveste pode ter sido do `(1)` no nome dos ficheiros. Vamos melhorar a classificação para aceitar ficheiros com `(1)` ou outros sufixos.

**5. Recibo do Luís Bicho (Janeiro 2026) — explicação:**
- Produção Pessoal: 1 apólice ativa (07/186105, Jan 2026, 567.84€ API, 39.75€ a 7%) + 1 cancelada (07/164651, Mar 2025, devolução proporcional de 5.50€ — 10 meses usados de 12)
- Produção de Equipa: 1 apólice (07/186105, 567.84€ API, 39.75€ a 7%)
- Carteira de Clientes: 31 apólices (16.094€ API, 108.06€ a 10%/5%)
- Financiamento: FC-REAL-001 (200.000€ escritura, 600€ comissão+royal)
- Comissão bruta: 782.07€
- Desconto saldo cancelados: -378.60€ (saldo importado)
- Valor líquido: 364.37€

**Teste:** https://lf-seguros-test.painelgestao.pt/iniciar-sessao
Password: `Kp7#xM2qLf` | CEO: `francisco.barbosa@lfimovida.pt`

**Nota:** O Francisco mencionou que a percentagem não deveria aparecer no PDF — confirma se é para remover?

Cumprimentos,
André
