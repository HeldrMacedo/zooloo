---
created: 2026-12-22
updated: 2026-12-22
status: a-fazer
branch: codex/dt-limpeza-banco
tags: [divida-tecnica, p2]
---

# Retirada segura de estruturas sem uso

## Objetivo

Após dt-schema. Exigir inventário de dependências, confirmação em produção somente leitura, cópia restaurável e ensaio de reversão por lote. Interromper em caso de uso ou dados sem destino.

**Arquivos e pontos de intervenção** — app/migrations/, app/service/jb/Coleta.php, app/service/auth/ApplicationAuthenticationRestService.php, app/control/extracao/ExtracaoForm.php.

## Passos e critérios de aceite

### 1. B08

- [ ] Coordenar com app dt-coleta. Primeiro tolerar ausência de outras_areas nos clientes, depois retirar do login e Coleta, por último remover cad_coletor.outras_areas.
- [ ] **Aceite** — Conferir perfis e áreas múltiplas via cfg_coletor_area com resposta antiga e nova.

### 2. B09 · B10 · B11

- [ ] Verificar system_user_area, cfg_grade_comissao_itens, cfg_grade_comissao e cfg_area_comissao_modalidade. Remover vazias em ordem de dependência e limpar programas obsoletos 80 e 81 do próximo seed após conferir nomes.
- [ ] **Aceite** — Restaurar seed limpo e atualizar uma cópia anterior. Comparar menus, permissões e cálculo de comissão.

### 3. B52

- [ ] Confirmar ausência de leitores de cad_extracao.limite_palpite e cfg_parametros.limite_extracao. Retirar campos de ParametrosSistemaForm e ExtracaoForm antes da migration.
- [ ] **Aceite** — Salvar ambos os formulários e validar que os limites efetivamente usados pelo servidor continuam ativos.

## Verificação e encerramento

- [ ] Para cada alteração, reproduzir o cenário de aceite antes da correção, automatizar a regressão quando aplicável e repetir após a mudança. Registrar decisões com responsável e data. Se uma proposta for recusada, documentar a regra mantida.
- [ ] Usar PHP 8.2, Adianti 8.1 e PostgreSQL 15. Executar testes no container applications_www com APP_ENV=test e banco teste. Rodar `composer check` e, para banco ou concorrência, `composer test:integration` com COMPOSER_PROCESS_TIMEOUT=0.
- [ ] Versionar alterações SQL em `app/migrations/` e atualizar `docs/references/schema-banco.md`. Mudanças REST exigem `docs/references/api-contract.md` e `../app-zooloo/docs/references/backend-zooloo.md` no mesmo ciclo.
- [ ] Anexar evidências sem dados pessoais, remover somente itens resolvidos da [dívida técnica](../tech-debt.md) e arquivar em `completed/` quando todos tiverem desfecho. Atualizar referências no índice.

## Log de progresso

- 2026-12-22 — Escopo e critérios definidos a partir da dívida técnica. Execução pendente.
- 2026-12-26 — B08, lado do app: nenhuma versão lê `outras_areas`, e o login sem o campo está coberto por teste
  (`../app-zooloo/docs/exec-plans/completed/2026-12-22-dt-coleta.md`). O backend pode retirar o campo.
