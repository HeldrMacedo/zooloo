---
created: 2026-12-22
updated: 2026-12-22
status: a-fazer
branch: codex/dt-pendencia
tags: [divida-tecnica, p0]
---

# Identidade do vendedor e descarte idempotente

## Objetivo

Contrato compartilhado com app dt-pendencia. O app já persiste banca e vendedor. Entregar suporte primeiro, atualizar o app e definir retirada de clientes antigos.

**Arquivos e pontos de intervenção** — app/service/rest/BilheteRestService.php, tests/integration/bilhete-idempotencia.test.php, docs/references/api-contract.md.

## Passos e critérios de aceite

### 1. B27

- [ ] Propor vendedor_esperado em registrar, porChave e resolverPendencia. Comparar com vendedor autenticado antes de consultar, gravar ou descartar e revalidar sob trava. Publicar erro de conflito distinguível sem revelar outro cadastro. Definir comportamento legado e versão mínima.
- [ ] **Aceite** — Simular usuário transferido de A para B entre me e cada chamada, inclusive durante espera. Nenhum bilhete ou descarte em B. Retorno a A recupera o único bilhete. Cobrir pedido antigo sem campo e chave repetida.

### 2. B26

- [ ] Medir crescimento de mov_jb_descarte e definir janela de reenvio com o app. Enquanto chaves antigas puderem ser aceitas, manter a proteção e evitar expurgo destrutivo. Se houver limite seguro, ensaiar lotes com simulação e auditoria.
- [ ] **Aceite** — Reenviar a chave mais antiga antes e depois da retenção. Nenhuma chave descartada pode voltar a vender.

## Verificação e encerramento

- [ ] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [ ] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [ ] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [ ] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
