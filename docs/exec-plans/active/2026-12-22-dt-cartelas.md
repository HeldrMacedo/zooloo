---
created: 2026-12-22
updated: 2026-12-22
status: a-fazer
branch: codex/dt-cartelas
tags: [divida-tecnica, p1]
---

# Cartelas abertas e faixas de prêmio

## Objetivo

Exigir decisão da banca sobre regras de apuração e edição. Usar o protocolo de travas de dt-concorrencia.

**Arquivos e pontos de intervenção** — app/service/rest/BilheteRestService.php, app/migrations/, tests/integration/.

## Passos e critérios de aceite

### 1. B29 · B30

- [ ] Reproduzir edição de multiplicador, universo e Qtd Números com bilhete aberto. Comparar bloquear edição com congelar parâmetros por venda em func_trg_mv_sorteio_qui_sen. Documentar escolha e tratamento do estoque aberto.
- [ ] **Aceite** — Em duas conexões intercalar venda e edição nas duas ordens. Conferir faixas 2 e 3 e garantir que edição posterior não torne acerto impossível ou garantido.

### 2. B31

- [ ] Levar à banca o caso de multiplicador 0,10 e aposta R$ 0,01. Definir validação de faixa em validarFaixas ou piso de venda e aplicar no servidor se aprovado.
- [ ] **Aceite** — Testar valores abaixo, iguais e acima do ponto de arredondamento em numeric(15,2), inclusive faixa inativa.

### 3. B32 · B33

- [ ] Rastrear sena_inc_quina, quina_inc_quadra e quina_inc_terno no legado. Conferir a primeira amostra real anonimizada de cada cartela com triggers e relatório do painel.
- [ ] **Aceite** — Comparar ordem, palpites_quantidade, colocações e cumulatividade nas três modalidades. Registrar falta de amostra como pendência, sem inferir regra.

## Verificação e encerramento

- [ ] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [ ] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [ ] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [ ] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
