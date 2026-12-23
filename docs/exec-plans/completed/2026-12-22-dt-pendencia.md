---
created: 2026-12-22
updated: 2026-12-23
status: concluido
branch: codex/dt-pendencia
tags: [divida-tecnica, p0]
---

# Identidade do vendedor e descarte idempotente

## Objetivo

Contrato compartilhado com app dt-pendencia. O app já persiste banca e vendedor. Entregar suporte primeiro, atualizar o app e definir retirada de clientes antigos.

**Arquivos e pontos de intervenção** — app/service/rest/BilheteRestService.php, tests/integration/bilhete-idempotencia.test.php, docs/references/api-contract.md.

## Passos e critérios de aceite

### 1. B27

- [x] Propor vendedor_esperado em registrar, porChave e resolverPendencia. Comparar com vendedor autenticado antes de consultar, gravar ou descartar e revalidar sob trava. Publicar erro de conflito distinguível sem revelar outro cadastro. Definir comportamento legado e versão mínima.
- [x] **Aceite** — Simular usuário transferido de A para B entre me e cada chamada, inclusive durante espera. Nenhum bilhete ou descarte em B. Retorno a A recupera o único bilhete. Cobrir pedido antigo sem campo e chave repetida.

### 2. B26

- [x] Medir crescimento de mov_jb_descarte e definir janela de reenvio com o app. Enquanto chaves antigas puderem ser aceitas, manter a proteção e evitar expurgo destrutivo. Se houver limite seguro, ensaiar lotes com simulação e auditoria.
- [x] **Aceite** — Reenviar a chave mais antiga antes e depois da retenção. Nenhuma chave descartada pode voltar a vender.

## Decisões (responsável pelo projeto, 2026-12-23)

- **Sem o campo:** aceito por enquanto, com o comportamento anterior. Versão mínima: o APK do A15 do app, via
  `cfg_parametros.app_versao_minima`, quando for publicado. O que falta está em B84.
- **Conflito:** HTTP 409 exclusivo, com mensagem que não identifica vendedor.
- **Descarte:** sem expurgo. O app guarda a pendência sem prazo, então não há janela segura. Por isso não houve
  lote nem simulação de expurgo.

## Divergências do plano

- **Implementado só no servidor.** Enviar o campo e tratar o 409 é o A15, no plano do app. O app atual segue sem a
  proteção nova.
- **O painel não religa usuário a outro vendedor** (`VendedorForm` cria e edita um usuário por vendedor). A
  transferência, nos testes, foi por SQL.
- **Medição de B26:** 3 descartes em `applications` (dados de teste, sem valor para projetar volume). Cada linha
  custa cerca de 170 bytes com o índice, medido em 100 mil linhas. Critério para reavaliar em `schema-banco.md`.

## Verificação e encerramento

- [x] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [x] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [x] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [x] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
- 2026-12-23 — Testes novos falharam no código antigo e passaram no novo: transferência antes de cada chamada, na
  espera da trava de vendas, na espera do cadastro e depois do commit; retorno a A; pedido sem o campo; valor
  malformado. A recusa de chave descartada há anos já passava e ficou como regressão de B26.
- 2026-12-23 — REST real em `localhost:8080`, com registros de teste já apagados: seis chamadas como B e duas
  durante a espera responderam 409, sem bilhete nem descarte; de volta a A, bilhete único. O painel listou só os
  bilhetes de A.
- 2026-12-23 — Revisão Codex (gpt-6.3-astra, médio), rodada 1: seis achados, cinco corrigidos (trava do cadastro no
  descarte, conflito antes da versão mínima, teste que prova a espera, duas docs) e um descartado (`porChave` é
  leitura e `null` não é conclusivo). Rodada 2: três achados, um corrigido (doc) e dois descartados (troca
  A-B-A em milissegundos, que mantém a pendência; concorrência externa no teste, que a trava da suíte impede).
- 2026-12-23 — Primeira rodada do gate: 2 falhas de integração, porque o teste da espera deixava bilhetes no banco
  `teste`. Limpeza corrigida.
- 2026-12-23 — As quatro partes do `composer check` verdes, rodadas em paralelo: lint, PHPStan, cobertura
  (227 unitários, 503 de integração, `BilheteRestService` acima de 90%) e docs.
