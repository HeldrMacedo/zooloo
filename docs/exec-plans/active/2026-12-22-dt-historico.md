---
created: 2026-12-22
updated: 2026-12-22
status: a-fazer
branch: codex/dt-historico
tags: [divida-tecnica, p1]
---

# Auditoria dos bilhetes anteriores a 24/10/2026

## Objetivo

Somente diagnóstico até confirmar dados reais e autorização de correção. Usar cópia isolada e reconciliação financeira.

**Arquivos e pontos de intervenção** — app/migrations/, scripts/, ApostaValorCalculator e triggers de mov_jb_sorteio.

## Passos e critérios de aceite

### 1. B62

- [ ] Listar afetados por data e expansão, separar testes, pagos e abertos. Gerar simulação sem escrita com valor_palpites, previsao_premio e prêmios antes e depois. Considerar reexpansão no UPDATE e previsão apenas no INSERT.
- [ ] **Aceite** — Ensaiar MC, MI, uma e várias colocações. Exigir reconciliação, backup restaurável e segunda execução sem diferenças antes de propor intervenção.

## Verificação e encerramento

- [ ] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [ ] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [ ] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [ ] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
