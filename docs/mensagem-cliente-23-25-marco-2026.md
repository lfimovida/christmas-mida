Bom dia a todos,

Segue update com correções importantes ao sistema de comissões. Relatório detalhado em anexo.

**Correção crítica — taxas de comissão:**
O sistema estava a usar o valor de comissão dos ficheiros da Real Vida (que é a comissão que a RV paga à LF, variável entre 3% e 40%) para calcular a comissão dos agentes. Corrigido — agora usa sempre as taxas configuradas da LF (ex: 12% para Consultor, 7% para Diretor de Equipa). Os dados RVS servem apenas para saber quais apólices tiveram pagamentos.

**Valor de carteira — agora a 0,7% do valor da Real Vida:**
Corrigimos dois problemas: a carteira só contava apólices com pagamentos em dia (agora conta todas as ativas), e o valor complementar das apólices estava a ser duplicado quando os ficheiros RVS atualizavam os prémios. Resultado: **623.302€** no sistema vs **627.547€** na Real Vida (Janeiro) — diferença de apenas **0,7%**.

**Rappel (bónus) corrigido:**
O rappel estava a acumular valores mensais (~50€) em vez do API anualizado (~600€), por isso quase nunca atingia os patamares. Corrigido.

**Taxas no PDF corrigidas:**
Os recibos mostravam 0% em todas as apólices. Agora mostram as taxas configuradas (12%, 7%, 3%, etc.). As apólices estão divididas corretamente por secção: Produção Pessoal, Produção de Equipa e Carteira de Clientes.

**Validação com BD de produção:**
Importámos a BD de produção mais recente (com os utilizadores criados pelo Alexandre) e gerámos comissões para Janeiro (122) e Fevereiro (141), 0 erros. Taxas verificadas: Consultor 12%, Dir. Equipa pessoal 12%, equipa 7%/3%, carteira 10%+5%. Tudo validado no ambiente de testes.

**Nota:** Algumas apólices do Luís Bicho aparecem com taxa 0% — são apólices cujo tipo de seguro não tem taxa configurada ou cuja data é anterior ao registo. A investigar.

**Credenciais para teste:**
- URL: https://lf-seguros-test.painelgestao.pt/iniciar-sessao
- Password para todos os utilizadores: `Kp7#xM2qLf`
- Exemplo de login CEO: `francisco.barbosa@lfimovida.pt`

Cumprimentos,
André
