---
created: 2026-11-29
status: concluido
branch: feat/caixa-relatorios
---
# Correções da revisão de código: caixa, relatórios e fechamento do dia

## Objetivo

Corrigir os achados da revisão de código do plano
`../app-zooloo/docs/exec-plans/completed/2026-11-26-caixa-relatorios.md` (backend `ed17450..b7d08b5`,
app `0fa1372..7df8d63`), nos dois repos.

## Critérios de aceite

- [x] Venda e fechamento do mesmo vendedor serializados (advisory lock): nenhuma venda passa depois
      do fechamento nem fica fora do comprovante.
- [x] Resumo do fechamento gravado (`mov_fechamento_dia.resumo`); reimpressão devolve o retrato.
- [x] `situacao` (só leitura) traz o resumo do dia fechado; `fechar` aceita `data` e recusa outro dia.
- [x] Mensagens de regra de negócio (`BusinessException`) chegam ao app com `debug='0'` (HTTP 422).
- [x] Valores em dinheiro arredondados; fórmula de `saldo_liquido` documentada.
- [x] `resolverPeriodo`/`diaFechado` fora das classes `*RestService` (helpers em `app/service/jb/`).
- [x] Período `dias` resolvido pela data do servidor.
- [x] `CURRENT_DATE` (UTC) trocado pela data local em `BilheteRestService`.
- [x] Índice `mov_jb (vendedor_id, data_hora)`; `DEFAULT` de `data_hora` do fechamento em hora local.
- [x] Testes: venda positiva, bloqueio, desbloqueio, retrato, lock, agregações, limite do período.
- [x] App: reimpressão só lê, marca 2ª via, trava síncrona, releitura após erro, aviso de dia
      fechado na venda, movimento com quantidade/sigla, separador de milhar, acessibilidade.
- [x] `composer check` e `npm run check` verdes.

## Passos

1. Backend: `CaixaResumo`, `FechamentoDia`, `BusinessException`; refatorar `CaixaRestService`,
   `FechamentoDiaRestService`, `BilheteRestService`, `rest.php`.
2. Migrations `2026-11-29_fechamento_dia_resumo.sql` e `2026-11-29_mov_jb_vendedor_data_hora_idx.sql`
   (aplicadas em `applications` e `teste`).
3. Testes unitários e de integração; gate de cobertura nos arquivos novos.
4. App: service/telas/helpers/testes.
5. Docs dos dois repos e tech-debt.

## Log de progresso

- 2026-11-29: tudo acima feito. Decisões:
  - Lock **compartilhado** na venda e **exclusivo** no fechamento: vendas do mesmo vendedor não se
    serializam entre si.
  - Resumo gravado como `json` (não `jsonb`) para preservar ordem das chaves e `0.0`.
  - `saldo_liquido` continua sem descontar comissão (só documentado). Confirmar com o negócio se o
    vendedor precisa de um "saldo após comissão".
  - Só as mensagens novas viraram `BusinessException`; migrar as demais validações ficou no
    `tech-debt.md`.
  - Ordem de publicação: migrations → backend → app (registrada em `schema-banco.md`).
