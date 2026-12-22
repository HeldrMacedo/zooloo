# Planos de execução

Todo trabalho com mais de um passo tem um plano versionado aqui. O agente lê o plano antes
de codar e registra o progresso nele.

```
active/      em andamento (AAAA-MM-DD-assunto.md)
completed/   concluídos — histórico
tech-debt.md dívida técnica e TODOs conhecidos
```

## Formato mínimo de um plano

```markdown
---
created: AAAA-MM-DD
status: em-andamento | concluido
branch: nome-da-branch
---
# Título
## Objetivo
## Critérios de aceite
- [ ] ...
- [ ] composer check verde
## Passos
## Log de progresso
```

Feature que envolve o app: o plano nasce **aqui** (contrato primeiro) e o plano do app em
`../app-zooloo/docs/exec-plans/active/` aponta para ele.

## Ativos

Nenhum plano ativo no backend: B1 a B5 concluídos. Próximo no app: A3 (adotar `resolverPendencia` e
`avisos`).

Backlog de paridade: `docs/references/comparativo-allsystem-zooloo.md` §8.

## Concluídos recentes

- [2026-12-15-p2-venda-reenvio-repeticao](completed/2026-12-15-p2-venda-reenvio-repeticao.md) — CR-07/09/10/15:
  `resolverPendencia` (descarte conclusivo, migration `mov_jb_descarte`), `repetir` fiel com `avisos`,
  recusas de venda legíveis (422); CR-13 sem novos limites
- [2026-12-15-p2-p3-caixa-painel](completed/2026-12-15-p2-p3-caixa-painel.md) — CR-06/11/12/14/18: comissão
  pela permissão atual na saída (`comissao`/`total_comissao` nulos; lista de bilhetes também), remarcação
  de sorteio travada e estrita, pagamento sem data conta no dia da venda, cota de cancelamento serializada
  (`pg_advisory_xact_lock(70004, vendedor_id)`), gerente filtrado por vínculo ativo de área

- [2026-12-15-p1-vendas-concorrentes](completed/2026-12-15-p1-vendas-concorrentes.md) — CR-01: IDs de
  `mov_jb`/`mov_jb_sorteio` pela sequência (migration alinha as 3 sequências), número diário e retry
  serializados por vendedor (`pg_advisory_xact_lock(70003, vendedor_id)`), testes de corrida em processos
  reais; sem mudança de contrato REST
- [2026-12-15-p1-confirmacao-pagamento](completed/2026-12-15-p1-confirmacao-pagamento.md) — CR-04: pagamento
  só liquida a `versao_pagamento` confirmada (obrigatória por padrão; `PAGAMENTO_EXIGE_VERSAO=0` volta
  ao compatível); painel confirma o total; app (A2) reenvia a versão e reconfirma se o prêmio mudou
- [2026-12-15-p1-cartelas-premiacao](completed/2026-12-15-p1-cartelas-premiacao.md) — CR-05: cartela
  recusada sem chance de prêmio ou com prêmio garantido nas faixas que a trigger paga, sobre o
  universo da banca (cadastro, edição da grade, `validar` e `registrar`); diagnóstico somente leitura
- [2026-12-07-auditoria-resultado](completed/2026-12-07-auditoria-resultado.md) — resultado com data +
  hora, todos os prêmios ao encerrar, texto livre, dezenas repetidas, log e correção por Master e
  Administrador
- [2026-12-07-auditoria-relatorios](completed/2026-12-07-auditoria-relatorios.md) — rodapé com o
  total da consulta inteira (SQL), Movimento Geral Caixa com a fórmula do legado, filtros de tipo e
  vendedor
- [2026-12-07-app-venda-validacoes](completed/2026-12-07-app-venda-validacoes.md) — formato do
  palpite do JB no servidor (`PalpiteJb`), colocação × `premiacao_maxima`, `qtd_max_palpites`,
  cotação 0, `cfg_extracao_modalidade` ("sem linha = todas") e `premiacao_maxima` no `abertos`

- [2026-12-07-app-pule-parametros](completed/2026-12-07-app-pule-parametros.md) — bloco `pule` no
  `detalhe` (nome da banca, prazo de reclamação, milhar brinde) lido de `cfg_parametros`
- [2026-12-07-app-pos-venda-barreiras](completed/2026-12-07-app-pos-venda-barreiras.md) — cancelamento
  com barreira de estado e trava, `pode_pagar`, reimpressão por tempo e prêmio, filtro premiados,
  comissão oculta
- [2026-12-07-auditoria-extracao-modalidade](completed/2026-12-07-auditoria-extracao-modalidade.md) —
  cartela sem quantidade que sempre ou nunca ganha, descarga 0, último sorteio, loterias desligadas,
  rótulo NSU, triggers de loteria versionadas, decisões pendentes no `tech-debt.md`
- [2026-12-07-auditoria-correcoes-rapidas](completed/2026-12-07-auditoria-correcoes-rapidas.md) — Valor
  Palpite da Milhar Moto, multiplicador nos jogos `'N'`, `treinamento` do vendedor, área ambígua no
  Geral Caixa JB, remoção da Área Comissão Modalidade, assert da Quininha
- [2026-12-07-auditoria-comissao-cotacao](completed/2026-12-07-auditoria-comissao-cotacao.md) — tela
  Vendedor Comissão Modalidade, Palpite Cotado pelo tamanho do jogo, `/modalidades/disponiveis` sem
  duplicar, Área Limite única, combos só de JB, remoção da Grade Comissão
- [2026-12-07-auditoria-cadastros](completed/2026-12-07-auditoria-cadastros.md) — gerente inativo
  solta as áreas, excluir gerente sem erro de FK, login único sem caixa e senha de 3 a 16, grupos e
  ativo do usuário, vendedor só desativado
- [2026-12-05-descarrego-paridade-legado](completed/2026-12-05-descarrego-paridade-legado.md) —
  Descarrego igual ao legado: botões só com sorteio aberto, Processar em todas as áreas, total
  geral, "Erro ao processar!" sem linhas, PDF, contagem até a hora limite, log e usuário logado
- [2026-12-05-instantaneos-correcoes-review](completed/2026-12-05-instantaneos-correcoes-review.md) —
  correções do code review dos jogos instantâneos: `int_grupo` com o final 00, milhar `0000` no
  sorteio, `sorteios_ids` text, chave obrigatória e resultado em toda área

- [2026-12-03-milhar-instantanea](completed/2026-12-03-milhar-instantanea.md) — jogos
  instantâneos (Milhar, Centena, Dezena e Grupo): sorteio no ato da venda, trava da banca, venda
  pelo app e cadastro em JB → Instantânea

- [2026-11-29-perfis-master-admin-gerente](completed/2026-11-29-perfis-master-admin-gerente.md) — perfis
  Master, Administrador e Gerente no painel, com escopo por área (`EscopoAcesso`) e REST com allowlist
- [2026-12-04-dinheiro](completed/2026-12-04-dinheiro.md) — dinheiro sem float no PHP (ADR-001):
  classe `Dinheiro` e guarda `tests/dinheiro-sem-float.test.php`
- [2026-12-04-pagamento-premio](completed/2026-12-04-pagamento-premio.md) — pagamento de bilhete
  premiado pelo app (`PremioRestService`) e painel, com prazo e idempotência
- [2026-12-03-resultados](completed/2026-12-03-resultados.md) — resultados por dia e por jogo
  para o app (`ResultadoRestService::recentes`)
- [2026-12-02-atualizacao-app](completed/2026-12-02-atualizacao-app.md) — versão mínima e
  atualização do app por APK (aplicar a migration antes de publicar o código)
- [2026-12-01-jogos-dezenas](completed/2026-12-01-jogos-dezenas.md) — Quininha, Seninha e Lotinha
  (cartela por modalidade, venda validada, sorteios por jogo, jogos da Home)
