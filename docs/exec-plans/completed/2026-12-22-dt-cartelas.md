---
created: 2026-12-22
updated: 2026-12-24
status: concluido
branch: main (sem commit)
tags: [divida-tecnica, p1]
---

# Cartelas abertas e faixas de prêmio

## Objetivo

Exigir decisão da banca sobre regras de apuração e edição. Usar o protocolo de travas de dt-concorrencia.

**Arquivos e pontos de intervenção** — app/service/rest/BilheteRestService.php, app/migrations/, tests/integration/.

## Passos e critérios de aceite

### 1. B29 · B30

- [x] Reproduzir edição de multiplicador, universo e Qtd Números com bilhete aberto. Comparar bloquear edição com congelar parâmetros por venda em func_trg_mv_sorteio_qui_sen. Documentar escolha e tratamento do estoque aberto.
- [x] **Aceite** — Em duas conexões intercalar venda e edição nas duas ordens. Conferir faixas 2 e 3 e garantir que edição posterior não torne acerto impossível ou garantido.

### 2. B31

- [x] Levar à banca o caso de multiplicador 0,10 e aposta R$ 0,01. Definir validação de faixa em validarFaixas ou piso de venda e aplicar no servidor se aprovado.
- [x] **Aceite** — Testar valores abaixo, iguais e acima do ponto de arredondamento em numeric(15,2), inclusive faixa inativa.

### 3. B32 · B33

- [x] Rastrear sena_inc_quina, quina_inc_quadra e quina_inc_terno no legado. Conferir a primeira amostra real anonimizada de cada cartela com triggers e relatório do painel.
- [x] **Aceite** — Comparar ordem, palpites_quantidade, colocações e cumulatividade nas três modalidades. Registrar falta de amostra como pendência, sem inferir regra.

## Decisões (dono do produto, Helder Macedo, 2026-12-24)

- **B29, apurar pelo prêmio gravado na venda.** Edição de multiplicador livre, só para vendas novas. Bloquear a
  edição foi descartado: travaria o cadastro com frequência e não cobriria a correção de resultado encerrado.
  Estoque aberto: o prêmio já está gravado, sem conversão.
- **B30, maior cartela da banca não muda** (para menos nem para mais) com aposta em aberto. Qtd Números segue
  livre: a apuração usa as dezenas do bilhete.
- **B31, piso na venda:** recusa o valor em que alguma faixa ativa pagaria R$ 0,00.
- **B33, manter os campos `*_inc_*` na tela** e documentar que não têm efeito.

## Achados e divergências

- **B33:** no legado os quatro campos só existem no cadastro de parâmetros (domínio Java e tela Angular). Nenhuma
  trigger, função ou view do `jb` os lê.
- **B32:** sem amostra real nos dois bancos. Conferido só com vendas sintéticas. A pendência continua na
  [dívida técnica](../tech-debt.md).
- **Cadastro genérico de modalidades (achado do Codex):** `ModalidadeForm` e `ModalidadeList` aceitavam, por envio
  forjado, criar, regravar ou excluir modalidade de cartela, contornando o B30. Agora recusam no servidor o que
  não é JB; `deleteCollection` e `onInlineEdit` herdados ficam desligados nessa lista.
- **Fixtures de `modalidade-form.test.php`:** `mf_modalidade` usava por acaso uma Seninha no cadastro de JB; passou
  a usar uma modalidade de JB. As restaurações devolvem a linha inteira. Nenhuma asserção mudou.
- **Correção de resultado já encerrado** usa o universo do dia da correção, como antes.

## Verificação e encerramento

- [x] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [x] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [x] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [x] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
- 2026-12-24 — Decisões tomadas. Testes escritos antes do código: 7 em `tests/integration/dt-cartelas.test.php`
  (processos reais nas duas ordens) e 1 em `tests/cartela-dezenas.test.php`. Os de comportamento novo falharam antes
  da correção. O da cartela menor que vence a venda em espera (B30) e o de B32 já passavam: registram o que existia.
- 2026-12-24 — Migration `2026-12-24_apuracao_faixa_pelo_premio_gravado.sql` aplicada duas vezes (idempotente) em
  `teste` e `applications`.
- 2026-12-24 — Banco de dev, com registros de teste apagados no fim. REST: terno 0,10 recusa R$ 0,04 (422) e aceita
  R$ 0,05 e R$ 0,06. Painel: cartela de 80 para 85 recusada com aposta aberta e aceita depois do encerramento;
  faixas zeradas e Qtd Números 14 salvas com aposta aberta; 4 acertos pagaram a quadra de R$ 120,00 da venda; o
  detalhe da Consulta de Vendas conferiu com o banco.
- 2026-12-24 — Aparelho (terminal multiusuário, vendedor de teste): cartela de R$ 0,04 recusada, com a mensagem no
  item do carrinho e sem bilhete gravado.
- 2026-12-24 — Codex, 3 rodadas: 5 apontamentos corrigidos, nenhum descartado, última sem achados.
- 2026-12-24 — `composer check` final: exit 0, 232 testes unitários e 546 de integração, nenhuma falha.
