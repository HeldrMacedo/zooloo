---
created: 2026-12-22
updated: 2026-12-22
status: a-fazer
branch: codex/dt-repeticao
tags: [divida-tecnica, p1]
---

# Preservar a intenção da aposta repetida

## Objetivo

Definir com app dt-repeticao o formato bruto antes da migration. Só ativar a resposta nova após o app estimar Por Cada corretamente.

**Arquivos e pontos de intervenção** — app/service/rest/BilheteRestService.php, app/migrations/, docs/references/api-contract.md.

## Passos e critérios de aceite

### 1. B25

- [ ] Mapear entrada antes da divisão por extrações. Propor campos opcionais para rateado, valor_digitado, agrupamento e rateio entre extrações. Persistir dados originais separadamente do valor oficial e manter nulos históricos.
- [ ] **Aceite** — Em registrar → repetir testar Por Cada e Por Todos, várias colocações, extrações, centavos, cartela e bilhete legado. Preservar o total sob as mesmas regras, avisar perdas históricas e revalidar limites atuais.

## Verificação e encerramento

- [ ] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [ ] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [ ] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [ ] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
- 2026-12-24 — O rateio entre extrações passou a ser dividido no servidor (`ratear_sorteios`, plano `dt-produto-venda`). `repetir` junta as
  partes que diferem em um centavo, com aviso. Continua pendente guardar valor digitado, modo e agrupamento.
