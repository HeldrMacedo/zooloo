---
created: 2026-12-22
updated: 2026-12-22
status: a-fazer
branch: codex/dt-financeiro
tags: [divida-tecnica, p1]
---

# Caixa, prêmios pagos e fechamento

## Objetivo

Obter decisão documentada antes de modificar políticas contábeis. Conciliar com CaixaResumo e Coleta.

**Arquivos e pontos de intervenção** — app/control/relatorio/GeralCaixaJbList.php, app/control/relatorio/GeralFinanceiroList.php, app/service/jb/PagamentoPremio.php, app/service/jb/ResultadoGravacao.php.

## Passos e critérios de aceite

### 1. B34 · B41

- [ ] Comparar venda e pagamento em dias distintos, pagamento sem pago_em, sem pagador e cancelamento posterior. Alinhar GeralCaixaJbList à política aprovada de data, atribuição BANCA e saídas efetivas.
- [ ] **Aceite** — Conciliar por dia e pagador os quatro relatórios e explicar toda diferença remanescente com amostras em centavos.

### 2. B13 · B56

- [ ] Definir reabertura por perfil, motivo, auditoria, efeito em coleta e fechamento, correção de resultado pago e eventual exigência de sorteio encerrado. Manter bloqueios até aprovação. Se aprovado, modelar estorno rastreável antes de reapurar.
- [ ] **Aceite** — Simular tentativa sem permissão, estorno repetido, dia fechado e falha intermediária. Conferir saldo, trilha e ausência de pagamento duplo.

### 3. B66

- [ ] Confirmar necessidade de comprovante imutável. Se exigido, persistir retrato de vendedor e extração na transação de pagamento e definir alternativa para histórico.
- [ ] **Aceite** — Renomear ambos após pagar e reenviar chave. Comparar valor, identidade e texto segundo a política aprovada.

## Verificação e encerramento

- [ ] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [ ] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [ ] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [ ] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
