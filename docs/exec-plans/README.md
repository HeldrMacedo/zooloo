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

- [Homologação de campo](active/2026-12-27-homologacao-campo-zooloo-app.md) — rodadas R1 e R2 feitas; a R3 parte do visual novo

### Planos de dívida técnica de 22/12/2026

Os 71 itens iniciais da [fila](tech-debt.md) têm identificadores estáveis B01–B71; de B72 em diante são achados da execução. As prioridades são propostas. P0 trata riscos imediatos e pré-requisitos, P1 protege a operação, P2 amplia cobertura e eficiência e P3 reúne melhorias opcionais. Os planos de decisão exigem resposta antes de mudar regras.

Segurança, reprodução do schema, testes com CI, corridas de venda e pagamento, integridade do resultado e identidade do vendedor concluídos em 23/12. P0 a P3 e a decisão do B54 encerrados no backend. Para entregas conjuntas, definir o contrato aqui e coordenar a implantação com o app.

### Outras frentes

Backlog de paridade: `docs/references/comparativo-allsystem-zooloo.md` §8.

## Concluídos recentes

- [2026-12-28-identidade-visual](completed/2026-12-28-identidade-visual.md) — cores, fontes, menu, login e Visão geral; "JB Zooloo" no app.
  Publicado no alwaysdata em 2026-12-29 com o APK 7 (falta ver Administrador e Gerente lá, B107)
- [2026-12-22-dt-circulares](completed/2026-12-22-dt-circulares.md) — B54: avisos da banca ao vendedor, por área e vigência,
  com leitura por usuário (migration `circulares`). Publicado: painel em 27/12, app no APK 7 em 2026-12-29
- [2026-12-22-dt-repositorio](completed/2026-12-22-dt-repositorio.md) — B49 a B51: configs e bancos SQLite do template,
  scripts manuais e `.idea/` fora do repo; B45: `.agents/skills/` é a fonte e `.claude/skills/` a cópia conferida por teste.
  Ativar/desativar Palpite Cotado voltou a funcionar
- [2026-12-22-dt-limpeza-banco](completed/2026-12-22-dt-limpeza-banco.md) — B08 a B11 e B52: `outras_areas`, `limite_extracao`,
  `limite_palpite` da extração e quatro tabelas sem uso saíram do código e do banco (migration
  `retira_estruturas_sem_uso`). Publicado no alwaysdata em 2026-12-27
- [2026-12-22-dt-desempenho](completed/2026-12-22-dt-desempenho.md) — B19/B68: contenção medida, travas mantidas e critério de
  revisão registrado; B69: `MovJbSortPalpite` com `serial`. O pior caso do instantâneo ficou em B98
- [2026-12-22-dt-coleta](completed/2026-12-22-dt-coleta.md) — B64: ponto inativo com saldo fica na carteira, início e saldo
  inicial por ponto, `saldos` medido sem precisar de acumulado; B65: Relatórios › Coleta no painel (migration
  `coleta_ponto_e_painel`)
- [2026-12-22-dt-financeiro](completed/2026-12-22-dt-financeiro.md) — B34/B41: prêmio pago sai do caixa de quem pagou, nos quatro
  cálculos; B13: reabrir o dia no painel; B56: prêmio só com sorteio encerrado, sem estorno; B66: comprovante segue o
  cadastro (migration `mov_jb_sorteio_pagador_idx`)
- [2026-12-22-dt-painel](completed/2026-12-22-dt-painel.md) — B06: ação "Avançado" do vendedor retirada; B07: filtro
  de área do gerente testado com duas áreas; B17: extração exige cálculo cadastrado, padrão 1; B60: versão do app
  de 1 a 2147483647, com espaços ignorados
- [2026-12-22-dt-repeticao](completed/2026-12-22-dt-repeticao.md) — B25: a venda guarda a aposta como foi digitada e
  `repetir` (`formato: 2`) devolve Por Cada, valor digitado e rateio entre extrações (migration `mov_jb_sorteio_aposta_original`).
- [2026-12-22-dt-cartelas](completed/2026-12-22-dt-cartelas.md) — B29: faixa apurada pelo prêmio gravado na venda; B30:
  maior cartela não muda com aposta em aberto; B31: valor mínimo por cartela; B33: `*_inc_*` sem efeito, documentado.
  B32 segue na dívida até a primeira venda real
- [2026-12-22-dt-instantaneos](completed/2026-12-22-dt-instantaneos.md) — B14 a B16 e B18 a B23: teto mantido, cancelamento no
  painel, área e janela de horário dos instantâneos
- [2026-12-22-dt-regras](completed/2026-12-22-dt-regras.md) — B46, B47, B63: regras mantidas e testadas; B55:
  descarrego ignora canceladas e colocações não jogadas; B48, B53: só o cálculo 1, `PS` e `DDCOMB` inativos
- [2026-12-22-dt-historico](completed/2026-12-22-dt-historico.md) — B62: diagnóstico somente leitura; 3 itens
  com base antiga, todos de teste, encerrado sem correção
- [2026-12-22-dt-rest](completed/2026-12-22-dt-rest.md) — B24, B35, B42: recusas de todos os serviços REST em 422 com
  mensagem, `Dinheiro` nos serviços e nas telas de relatório, premiação e descarrego, ordem do `unset` testada
- [2026-12-22-dt-pendencia](completed/2026-12-22-dt-pendencia.md) — B27, B26: `vendedor_esperado` opcional em
  `registrar`, `porChave` e `resolverPendencia` (409 se o usuário mudou de vendedor), descarte sem expurgo; envio pelo
  app fica no A15
- [2026-12-22-dt-resultados](completed/2026-12-22-dt-resultados.md) — B57, B59, B28, B58: botões do resultado
  somem no sorteio encerrado, dia de Brasília no combo e nas fixtures, reapuração zera o prêmio do palpite
- [2026-12-22-dt-concorrencia](completed/2026-12-22-dt-concorrencia.md) — B67, B70, B71: venda trava sorteios e
  cadastro antes de validar, `pode_pagar` relido na transação, sorteio com resultado lançado não vende
- [2026-12-22-dt-testes](completed/2026-12-22-dt-testes.md) — B36–B40, B43: CI de PR com banco do zero
  (`seed.sql`), PHPStan no `composer check`, suíte que se recupera de interrupção, gate de 90% em 61 arquivos
- [2026-12-22-dt-schema](completed/2026-12-22-dt-schema.md) — B01: `scripts/exportar-schema.sh`,
  `docs/generated/schema.sql` com as triggers e teste que o compara com o banco `teste`
- [2026-12-22-dt-seguranca](completed/2026-12-22-dt-seguranca.md) — segredos, debug e CORS por ambiente,
  cadastro anônimo desligado, terminal conferido na renovação, auditoria de sessão e TTL de 24 h (ADR-002)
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
