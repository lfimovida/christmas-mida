Bom dia a todos,

Segue update com as correções realizadas entre 23 e 25 de Março. Relatório detalhado em anexo.

**Valor de carteira por agente corrigido:**
O sistema estava a contar apenas apólices com todos os pagamentos em dia. O Luís Bicho aparecia com 16.999€ (31 apólices) quando deveria mostrar toda a sua carteira ativa. Corrigido — agora inclui **todas as apólices ativas não canceladas**, conforme indicação do Francisco: "para a carteira consideramos tudo menos as anuladas". Luís Bicho passa a mostrar **52.430€ (89 apólices)**. O "Valor em Carteira (em dia)" continua disponível como métrica separada.

**Taxas de comissão no PDF:**
Os recibos mostravam 0% em todas as apólices porque o sistema usava os valores reais da Real Vida mas não calculava a taxa correspondente. Corrigido — agora mostra a taxa efetiva (ex: 6%, 2%) calculada a partir dos dados RVS.

**Validação completa da carteira:**
Fizemos uma comparação exaustiva do ficheiro "Carteira dos Mediadores 2026.xlsx" com a base de dados da plataforma. Foram corrigidos os seguintes problemas:

- **116 apólices duplicadas/órfãs** foram eliminadas — eram registos criados incorretamente que inflavam o valor da carteira do Francisco Barbosa (aparecia ~141.000€ quando deveria ser ~103.000€).
- **17 apólices duplicadas** com formatos de número diferentes foram unificadas.
- **Todos os números de apólice** foram normalizados para o formato correto (XX/XXXXXX com 6 dígitos).
- **1 apólice** tinha o agente incorreto e foi corrigida.

Resultado: **1.265 apólices do ficheiro Excel validadas a 100%** contra a base de dados.

**Apólices com dupla atribuição — precisamos da vossa confirmação:**
Detetámos **11 apólices** que aparecem em **duas folhas de agente diferentes** no ficheiro Excel. Por exemplo, a apólice `07/093996` aparece tanto na folha do Francisco Barbosa como na do Tiago Teixeira, com os mesmos valores. A plataforma só suporta um proprietário por apólice, pelo que atribuímos ao primeiro agente da lista. Podem consultar a lista completa no relatório em anexo e confirmar se estão corretas? Se alguma precisar de ser alterada, basta indicar.

**Formulário de geração de comissões:**
Corrigido um bug que impedia o upload de múltiplos ficheiros RVS em simultâneo e a classificação automática de ficheiros com caracteres especiais (ç, ã). As etiquetas do resumo de importação foram também traduzidas para português.

**Credenciais para teste:**
- URL: https://lf-seguros-test.painelgestao.pt/iniciar-sessao
- Password para todos os utilizadores: `Kp7#xM2qLf`
- Exemplo de login CEO: `francisco.barbosa@lfimovida.pt`

Cumprimentos,
André
