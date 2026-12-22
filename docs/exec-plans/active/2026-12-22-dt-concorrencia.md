---
created: 2026-12-22
updated: 2026-12-22
status: a-fazer
branch: codex/dt-concorrencia
tags: [divida-tecnica, p0]
---

# Venda, resultado e autorização de pagamento

## Objetivo

Usar duas conexões e barreiras do harness cc_vender_em_paralelo. Coordenar ordem de travas com dt-pendencia e dt-cartelas.

**Arquivos e pontos de intervenção** — app/service/rest/BilheteRestService.php, app/service/jb/ResultadoGravacao.php, app/service/jb/PagamentoPremio.php, tests/integration/bilhete-idempotencia.test.php.

## Passos e critérios de aceite

### 1. B70

- [ ] No registrar, travar sorteios distintos em ordem de sorteio_id com FOR SHARE antes da validação definitiva e manter até commit. Conferir ordem frente a FOR NO KEY UPDATE do resultado.
- [ ] **Aceite** — Forçar as duas ordens e uma venda com IDs invertidos. Venda anterior participa da apuração. Encerramento anterior recusa a venda sem item órfão.

### 2. B67

- [ ] Em PagamentoPremio::pagar reconhecer reenvio primeiro. Para novo pagamento mobile reler e proteger pode_pagar dentro da transação após esperar pelo bilhete. Preservar a regra do painel.
- [ ] **Aceite** — Revogar em outra conexão durante a espera. Novo pagamento não movimenta caixa. Reenvio legítimo devolve o pagamento original e painel mantém permissão própria.

### 3. B71

- [ ] Definir quando desativação e redução de limite passam a valer. Se valerem após espera por TRAVA_BANCA, reler vendedor sob FOR SHARE após as travas e revalidar vínculo e limite.
- [ ] **Aceite** — Pausar venda durante edição de cartela e mudar o cadastro em paralelo. Conferir decisão documentada, ausência de deadlock e próxima venda.

## Verificação e encerramento

- [ ] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [ ] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [ ] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [ ] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
