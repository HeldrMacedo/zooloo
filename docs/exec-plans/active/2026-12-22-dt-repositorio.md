---
created: 2026-12-22
updated: 2026-12-22
status: a-fazer
branch: codex/dt-repositorio
tags: [divida-tecnica, p3]
---

# Limpeza do template e fontes de instruções

## Objetivo

Preservar configurações locais e arquivos do operador. Separar mudanças de template das de ferramenta.

**Arquivos e pontos de intervenção** — app/config/, app/database/, scripts/, .gitignore, .agents/skills/, .claude/skills/.

## Passos e critérios de aceite

### 1. B49 · B50 · B51

- [ ] Mapear referências a unit_a, unit_b, sample, unit_database e bancos .db. Retirar apenas sobras comprovadas, migrar scripts manuais de login e vendas a testes sem credenciais e deixar de versionar .idea.
- [ ] **Aceite** — Conferir checkout limpo, inicialização e testes sem bancos do template nem dependência de IDE.

### 2. B45

- [ ] Comparar reversa-* e adianti-expert entre ferramentas. Escolher fonte canônica e manter instrução de descoberta ou sincronização verificável.
- [ ] **Aceite** — Abrir por ambos os agentes e conferir mesma revisão e presença de adianti-expert.

## Verificação e encerramento

- [ ] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [ ] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [ ] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [ ] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
