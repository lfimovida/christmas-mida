Bom dia a todos,

Segue update com as correções ao feedback do Francisco de quinta-feira. Relatório em anexo.

**Valor de carteira por agente corrigido:**
O sistema estava a contar apenas apólices com todos os pagamentos em dia. O Luís Bicho aparecia com 16.999€ (31 apólices) quando deveria mostrar toda a sua carteira ativa. Corrigido — agora inclui **todas as apólices ativas não canceladas**, conforme indicação do Francisco: "para a carteira consideramos tudo menos as anuladas". Luís Bicho passa a mostrar **52.430€ (89 apólices)**. O "Valor em Carteira (em dia)" continua disponível como métrica separada.

**Taxas de comissão no PDF:**
Os recibos mostravam 0% em todas as apólices porque o sistema usava os valores reais da Real Vida mas não calculava a taxa correspondente. Corrigido — agora mostra a taxa efetiva (ex: 16%, 33%) calculada a partir dos dados RVS.

**Credenciais para teste:**
- URL: https://lf-seguros-test.painelgestao.pt/iniciar-sessao
- Password para todos os utilizadores: `Kp7#xM2qLf`
- Exemplo de login CEO: `francisco.barbosa@lfimovida.pt`

Cumprimentos,
André
