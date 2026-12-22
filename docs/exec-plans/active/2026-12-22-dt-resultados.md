---
created: 2026-12-22
updated: 2026-12-22
status: a-fazer
branch: codex/dt-resultados
tags: [divida-tecnica, p0]
---

# Integridade do sorteio e data operacional

## Objetivo

Para alterar funções SQL usar dt-schema. Separar correções de tela da migration.

**Arquivos e pontos de intervenção** — app/control/relatorio/VendasPorSorteioList.php, app/control/resultado/ResultadoForm.php, app/control/resultado/ResultadoList.php, app/migrations/.

## Passos e critérios de aceite

### 1. B57 · B59

- [ ] Em onSalvarData condicionar gravação a situacao A dentro da transação e conferir linhas afetadas. Corrigir controlFieldsAccess para btn_salvar, btn_limpar e btn_encerrar.
- [ ] **Aceite** — Com sorteio fechado, ação direta e fechamento concorrente preservam data e prazo. Botões somem e o aberto autorizado continua editável.

### 2. B28

- [ ] Usar dia de America/Sao_Paulo em ResultadoList e nas fixtures dependentes da data. Localizar demais CURRENT_DATE relevantes em caixa, coleta, fechamento e dezenas.
- [ ] **Aceite** — Com banco UTC testar 20h59, 21h01, 23h59 e 00h01 de Brasília e virada do mês. Só meia-noite local muda o dia.

### 3. B58

- [ ] Identificar as três funções de apuração e zerar ganhou_premio_total junto das colocações ao reapurar. Comparar migração com funções exportadas.
- [ ] **Aceite** — Em sorteio sem pagamento mudar ganhador para perdedor, conferir zero e repetir apuração. Preservar bloqueio quando já pago.

## Verificação e encerramento

- [ ] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [ ] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [ ] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [ ] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
