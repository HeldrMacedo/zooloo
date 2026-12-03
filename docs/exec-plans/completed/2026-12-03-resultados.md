---
created: 2026-12-03
status: concluido
branch: feat/resultados
---
# Consulta de resultados pelo app: backend

## Objetivo

Lado backend do plano `../app-zooloo/docs/exec-plans/completed/2026-11-26-resultados.md` (tela,
impressão e log do app ficam lá). `ResultadoRestService::recentes` passa a consultar um dia
(`data`), filtra pelo jogo (`filtro_banca`) e devolve `hoje`/`data_minima` do servidor para o
seletor de dias do app.

## Critérios de aceite

- [x] `recentes` com `data` (hoje até 30 dias atrás, fuso São Paulo), `filtro_banca` e
  `extracao_id`; resposta `{ data, hoje, data_minima, resultados[] }`.
- [x] Grupo da milhar terminada em `00` = 25 (Vaca); jogos de dezenas sem grupo.
- [x] Regra em `app/service/jb/ResultadoSorteio.php`, com testes unitários e de integração e
  gate de cobertura.
- [x] `api-contract.md` e `tech-debt.md` (item do `CURRENT_DATE`) atualizados.
- [x] `composer check` verde.

## Passos

1. `ResultadoSorteio` (grupo, números, validação da data, consulta) + testes.
2. `ResultadoRestService::recentes` usando a classe; o parâmetro `dias` sai (nenhum cliente usava).
3. Docs.

## Log de progresso

- 2026-12-03: contrato conferido. Achados: grupo errado no `00`, só `dias` (sem data exata),
  jogos de dezenas misturados com o JB e `CURRENT_DATE` em UTC. Passos 1–3 feitos.
- 2026-12-03: `composer check` verde (166 unitários, 151 de integração). App consumindo na
  branch `feat/resultados` do app-zooloo, só com `data` (Jogo do Bicho).
