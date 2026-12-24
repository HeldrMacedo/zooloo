---
created: 2026-12-22
updated: 2026-12-22
status: aguardando-decisao
branch: codex/dt-circulares
tags: [divida-tecnica, decisao]
---

# Avisos ao vendedor

## Objetivo

Confirmar uso com a banca antes de criar tabela ou rota. O plano `dt-produto-operacao` do app foi encerrado em 2026-12-24 sem aprovar circulares: se aprovadas, a exibição pós-login no app é escopo deste plano.

**Arquivos e pontos de intervenção** — app/migrations/, app/control/, app/service/rest/RestEndpoints.php, docs/references/api-contract.md.

## Passos e critérios de aceite

### 1. B54

- [ ] Definir autoria, escopo por área, vigência e leitura por usuário. Se aprovado desenhar cad_circular, registro de leitura, CRUD, pendentes e marcarLida autenticados.
- [ ] **Aceite** — Testar vencida, futura, global, outra área e leitura repetida. Falha ao consultar avisos não deve invalidar sessão.

## Verificação e encerramento

- [ ] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [ ] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [ ] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [ ] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
