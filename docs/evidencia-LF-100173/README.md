# Evidência — tarifário Saúde da Real Vida (LF-100173 / LF-100302)

Respostas **cruas** da API da Real Vida, capturadas em **23/09/2026** através do
nosso próprio caminho (`POST /publico/simular/saude` em `https://lf.outsmartis.dev`,
commit `ac4b20b962fd44bc63bf2f762c0f2c4f3c364cbd` = tip do `main`). Não foi
contactado o site da Real Vida.

Isto substitui `/root/Shared/LF-100173-evidencia/` (02/09), que se perdeu quando a
pasta Shared foi arquivada a 13/09 — a razão de estes ficheiros viverem no repo e
não numa pasta rotativa.

## Ficheiros

| ficheiro | pedido |
|---|---|
| `rv-saude-idade31-1pessoa-20260923.json` | 1 pessoa, idade 31 (caso de referência do cartão) |
| `rv-saude-idade35-1pessoa-20260923.json` | 1 pessoa, idade 35 |
| `rv-saude-idade35-tomador+conjuge38-20260923.json` | tomador 35 + cônjuge 38 |

Cada ficheiro é a resposta JSON completa do controlador: `{success, data,
simulation_token, simulation_id}`. O tarifário está em `data.opcoesPlano`
(o que o ecrã lê) e em `data.opcoesPlanoAgregado` (que **não** é o que o ecrã lê).

## Números medidos — 1 pessoa

| plano | tipo | idade | `premioComercial` | `premioTotal` | `premioTotal / 12` |
|---|---|---|---|---|---|
| Simples  | 40 | 31 | 140,5698525 | 151,1125914375 | **12,59 €** |
| Completo | 41 | 31 | 375,7220775 | 403,9012333125 | **33,66 €** |
| Total    | 42 | 31 | 1 121,2480125 | 1 205,3416134375 | **100,45 €** |
| Simples  | 40 | 35 | 150,938865 | 162,2592798750 | **13,52 €** |
| Completo | 41 | 35 | 393,99822 | 423,5480865 | **35,30 €** |
| Total    | 42 | 35 | 1 233,9852525 | 1 326,5341464375 | **110,54 €** |

## Relações confirmadas nas duas idades

1. `premioTotal = premioComercial × 1,075` — exato a 12 casas decimais nos seis
   casos (INEM 5 % + Imposto do Selo 2,5 %, ambos no corpo da resposta:
   `data.inem = 0.05`, `data.impostoSelo = 0.025`).
2. Nos planos **40 e 41**, `premioTotal == Σ coberturasObrigatorias.premioTotal`
   (igualdade exata).
3. No plano **42 NÃO**: idade 31, Σ obrigatórias = **403,901233 €** contra
   `premioTotal` = **1 205,341613 €** (rácio 2,98×). Idade 35: 423,548087 €
   contra 1 326,534146 €.

O ponto 3 é a prova aritmética de que o Total inclui coberturas que **não** vêm
na sua lista de obrigatórias — e é por isso que somar a lista dá um preço a um
terço do real. Repare-se que a Σ das obrigatórias do Total é exatamente o
`premioTotal` do Completo.
