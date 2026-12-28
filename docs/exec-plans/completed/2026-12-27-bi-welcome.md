---
created: 2026-12-27
status: concluido
branch: main
---

# BI na WelcomeView

## Objetivo

Dar a Master, Administrador e Gerente uma visão diária da banca e dos sorteios. Complementa C6 e W1 do plano de homologação de campo.

## Critérios de aceite

- [x] Totais e gráfico diário por período, participação das modalidades e volume de bilhetes e apostas.
- [x] Rankings do JB por extração e posição, com número de sorteios e de posições.
- [x] Respeitar as áreas do gerente, manter as boas-vindas dos demais usuários e testar períodos vazios.
- [x] composer check verde com 242 testes unitários, 642 de integração e 100% das linhas de WelcomeView e PainelGestao cobertas.

## Passos e log de progresso

- 27/12 — Conferidos o Resumo Mensal do Eco Gestão, o DashboardView do tutor e os relatórios GeralFinanceiroList, GeralCaixaJbList e MovimentoVendasModalidadeList. Adaptados os filtros no topo, indicadores, gráfico e detalhamento ao tema Zoo.
- 27/12 — Implementadas as agregações em PainelGestao. A janela começa 13 dias antes de hoje e inclui hoje. Limite de 366 dias por consulta. Modalidade restringe o movimento. Extração e prêmio restringem o histórico.
- 27/12 — Conferidos os registros locais. Os 36 sorteios encerrados eram instantâneos. Incluídos no histórico com contagem própria, opção de ver só regulares e verificação da área do bilhete. Os dois pagamentos históricos estavam sem data.
- 27/12 — Testados bilhetes com mais de um item, cancelamento, pagamento de venda anterior, áreas, vendedor, resultados repetidos e zeros à esquerda no banco teste. Prévia com dados fictícios no Chromium em 390 e 1120 px, com troca de indicador e abertura da tabela diária.

## Definições

- Cada linha de `mov_jb_sorteio` ligada a um `mov_jb` ativo conta como aposta por sorteio. Bilhetes contam por ID distinto. Vendas, comissões e prêmios apurados somam `total_sorteio`, `comissao_sorteio` e `sorteado_valor` pela data de venda. O prêmio pode mudar após a apuração.
- Pagamentos somam `sorteado_valor_pago` quando `sorteado_pago = 'S'`, mesmo com cancelamento posterior. Usa-se `pago_em` ou a data da venda quando ausente. Saldo operacional = vendas − comissões − pagamentos, como a diferença do Geral Financeiro. O movimento cobre as modalidades registradas em `mov_jb`. Bilhetinho tem tabelas próprias.
- O histórico usa `mov_sorteio.data_sorteio`, situação F, extrações do JB e posições válidas em `numeros_sorteados`. A dezena é o final da milhar e o grupo vem de `int_grupo`. As frequências contam posições, inclusive repetições. Modalidade é atributo da aposta. O ranking considera o resultado do sorteio independentemente das modalidades vendidas.
- Gerentes veem o movimento das próprias áreas e as extrações com vínculo ativo em `cfg_area_extracao`. Nos instantâneos também se exige item da área. A verificação usa EXISTS para não multiplicar resultados.
