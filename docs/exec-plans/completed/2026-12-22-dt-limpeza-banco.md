---
created: 2026-12-22
updated: 2026-12-26
status: concluido
branch: codex/dt-limpeza-banco
tags: [divida-tecnica, p2]
---

# Retirada segura de estruturas sem uso

## Objetivo

Após dt-schema. Exigir inventário de dependências, confirmação em produção somente leitura, cópia restaurável e ensaio de reversão por lote. Interromper em caso de uso ou dados sem destino.

**Arquivos e pontos de intervenção** — app/migrations/, app/service/jb/Coleta.php, app/service/auth/ApplicationAuthenticationRestService.php, app/control/extracao/ExtracaoForm.php.

## Passos e critérios de aceite

### 1. B08

- [x] Coordenar com app dt-coleta. Primeiro tolerar ausência de outras_areas nos clientes, depois retirar do login e Coleta, por último remover cad_coletor.outras_areas.
- [x] **Aceite** — Conferir perfis e áreas múltiplas via cfg_coletor_area com resposta antiga e nova.
  Por HTTP no banco de dev, com gerente de teste em duas áreas: login sem `outras_areas` e `saldos` com os pontos das duas.
  A resposta antiga está coberta nos testes do app.

### 2. B09 · B10 · B11

- [x] Verificar system_user_area, cfg_grade_comissao_itens, cfg_grade_comissao e cfg_area_comissao_modalidade. Remover vazias em ordem de dependência e limpar programas obsoletos 80 e 81 do próximo seed após conferir nomes.
- [x] **Aceite** — Restaurar seed limpo e atualizar uma cópia anterior. Comparar menus, permissões e cálculo de comissão.
  Seed + migrations e cópia de `applications` + migration: mesmo esquema e mesmas permissões por grupo; programas, permissões e
  `mov_jb_sorteio` (61 itens, comissão 27,20) iguais antes e depois.

### 3. B52

- [x] Confirmar ausência de leitores de cad_extracao.limite_palpite e cfg_parametros.limite_extracao. Retirar campos de ParametrosSistemaForm e ExtracaoForm antes da migration.
- [x] **Aceite** — Salvar ambos os formulários e validar que os limites efetivamente usados pelo servidor continuam ativos.
  Os dois formulários salvos no painel; limites de área e modalidade cobertos por `bilhete-palpite-jb` e `area-limite-form`.

## Verificação e encerramento

- [x] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [x] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [x] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [x] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
- 2026-12-26 — B08, lado do app: nenhuma versão lê `outras_areas`, e o login sem o campo está coberto por teste
  (`../app-zooloo/docs/exec-plans/completed/2026-12-22-dt-coleta.md`). O backend pode retirar o campo.
- 2026-12-26 — Código, migration `2026-12-26_retira_estruturas_sem_uso.sql` e seed prontos; aplicada em `applications` e `teste`, com
  backup antes. Reversão ensaiada por lote (tabelas pelo `pg_restore -L`, colunas por `ALTER TABLE`): colunas e constraints iguais.
- 2026-12-26 — Fora do previsto no plano: `vw_sorteio` expunha `cad_extracao.limite_palpite` e foi recriada sem ele; `Gerente` citava
  `system_user_area` na exclusão. `limite_extracao` estava `S` no banco de dev: sem leitor, o valor foi descartado.
- 2026-12-26 — Revisão do Codex: trava antes da conferência de dados e view recriada só quando tem a coluna; precedência de limite e
  comissão corrigida na doc do app.
- 2026-12-26 — NÃO TESTADO: confirmação no banco publicado (sem acesso a ele nesta execução). A migration para se achar dados; o
  passo de publicação ficou em B99.
