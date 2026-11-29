---
created: 2026-11-29
status: concluido
branch: feat/coleta
---
# Coleta: backend (saldo e lançamentos do coletor)

## Objetivo

Lado backend do plano `../app-zooloo/docs/exec-plans/completed/2026-11-26-coleta-lancamentos.md`
(decisões de negócio e log ficam lá). Endpoints `ColetaRestService` (`saldos`, `lancamentos`,
`lancar`, `excluir`), regras em `app/service/jb/Coleta.php`, migration
`app/migrations/2026-11-29_coleta_lancamentos.sql`, `coletor` no login.

## Critérios de aceite

- [x] Coletor só vê e lança nos pontos da carteira (`cad_vendedor.coletor_id` e, com
      `outras_areas = 'S'`, áreas ativas de `cfg_coletor_area`), com teste dos dois caminhos.
- [x] Lançamento idempotente por `(coletor_id, chave)`; chave sem prazo; reenvio de chave
      excluída é recusado (`mov_coleta_chave_excluida`); reenvio de ponto que saiu da carteira
      devolve o recibo original.
- [x] Lançar e excluir no mesmo ponto serializados (advisory lock), com teste de concorrência real.
- [x] Saldo desde `cfg_parametros.coleta_data_inicio` (editável em Parâmetros do Sistema) até o fim
      da data pedida; somas em centavos; prêmio pago reduz o saldo (teste).
- [x] `api-contract.md`, `schema-banco.md`, `tech-debt.md` e `../app-zooloo/docs/references/backend-zooloo.md`.
- [x] `composer check` verde.

## Pendente antes de publicar

- Preencher `coleta_data_inicio` em produção (vazio = todo o histórico de vendas no saldo).
- Ordem: migration → backend → app.

## Log

- 2026-11-29: implementação inicial (endpoints, migration, correção de sinal das triggers do caixa).
- 2026-11-29: correções da revisão de código: data de início da coleta, chave de lançamento
  excluído consumida, reenvio fora da carteira, saldo de dia passado limitado à data, somas em
  centavos, testes de `outras_areas`, prêmio, corte, concorrência e login do coletor em terminal
  `multi_usuario = 'N'`.
