Bom dia a todos,

Segue update com correções importantes ao sistema de comissões. Relatório detalhado em anexo.

**Correção crítica — taxas de comissão:**
O sistema estava a usar o valor de comissão dos ficheiros da Real Vida (que é a comissão que a RV paga à LF, variável entre 3% e 40%) para calcular a comissão dos agentes. Corrigido — agora usa sempre as taxas configuradas da LF (ex: 12% para Consultor, 7% para Diretor de Equipa). Os dados RVS servem apenas para saber quais apólices tiveram pagamentos.

**Valor de carteira corrigido:**
A carteira inclui agora todas as apólices ativas não canceladas (antes só contava as com pagamentos em dia). Ex: Luís Bicho passou de 16.999€ para 52.430€.

**Rappel (bónus) corrigido:**
O rappel estava a acumular valores mensais (~50€) em vez do API anualizado (~600€), por isso quase nunca atingia os patamares. Corrigido.

**Taxas no PDF corrigidas:**
Os recibos mostravam 0% em todas as apólices. Agora mostram as taxas configuradas (12%, 7%, 3%, etc.).

**Validação com BD de produção:**
Importámos a BD de produção mais recente (com os utilizadores criados pelo Alexandre) e gerámos comissões para Janeiro e Fevereiro. 122 + 141 comissões, 0 erros. Taxas verificadas e corretas.

**Credenciais para teste:**
- URL: https://lf-seguros-test.painelgestao.pt/iniciar-sessao
- Password para todos os utilizadores: `Kp7#xM2qLf`
- Exemplo de login CEO: `francisco.barbosa@lfimovida.pt`

Cumprimentos,
André
