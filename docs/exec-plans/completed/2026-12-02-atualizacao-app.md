---
created: 2026-12-02
status: concluido
branch: feat/atualizacao-app
---
# Atualização do app e versão mínima: backend

## Objetivo

Lado backend do plano `../app-zooloo/docs/exec-plans/completed/2026-12-02-atualizacao-app.md` (decisões
de negócio, stack e log ficam lá). Spec: `../app-zooloo/docs/design-docs/atualizacao-app.md`.
Colunas de versão em `cfg_parametros`, serviço `AppVersao`, endpoint público
`AppVersaoRestService::info` e bloqueio da venda abaixo da versão mínima em
`BilheteRestService::registrar`.

## Tarefas (backend)

- [x] Tarefa 1: colunas `app_versao_minima`, `app_versao_atual`, `app_url_apk` em `cfg_parametros`
  + campos no painel (`ParametrosForm`) — commit `8dbf4cb`.
- [x] Tarefa 2: `AppVersao` (leitura do header `X-App-Version`, configuração, bloqueio) — commit
  `6a10100` (testes separados em `f8a160d`).
- [x] Tarefa 3: endpoint público `AppVersaoRestService::info`, header processado em `rest.php`
  (`_app_versao`) e bloqueio no `registrar` — commits `90b84d3`, `0f55d5b` (reenvio não bloqueia).
- [x] Tarefa 4: pasta `download/` para hospedar o APK (MIME `application/vnd.android.package-archive`
  já servido pelo Apache do container, sem `.htaccess`), `.gitignore` para `download/*.apk`,
  `api-contract.md` e `schema-banco.md` atualizados, este plano.

## Critérios de aceite

- [x] `api-contract.md`: linha de `AppVersaoRestService::info` na tabela de serviços e parágrafo de
  segurança do `rest.php` (header, `_app_versao`, 422 da venda nova).
- [x] `schema-banco.md`: item da migration `2026-12-02_cfg_parametros_app_versao.sql`.
- [x] `composer check` verde.

## Pendente antes de publicar

- Preencher `app_versao_atual`, `app_versao_minima` e `app_url_apk` em `cfg_parametros` (painel
  → Parâmetros do Sistema) antes de liberar a primeira versão com atualização automática;
  publicar o APK em `download/` no servidor.
- Aplicar a migration `2026-12-02_cfg_parametros_app_versao.sql` em produção antes de publicar o
  código: sem as colunas, `AppVersao::config` lança exceção e todo `registrar` e todo `info`
  falham com 500.

## Log

- 2026-12-02: Tarefas 1–3 implementadas (ver commits acima). Tarefa 4: pasta de download do APK,
  docs de contrato e schema, plano criado.
- 2026-12-02: Tarefas 5–10 do plano do `app-zooloo` (app: header, serviço e provider de versão,
  banner e bloqueio na home, tela `atualizar`, assinatura de release própria, docs e ADR-002)
  feitas e com `npm run check` verde. Falta a Tarefa 11: smoke no aparelho (instalar versão N,
  publicar N+1 como mínima, confirmar bloqueio da venda no app e no backend, baixar e instalar
  pelo app, conferir os três campos novos no painel). Continua `em-andamento` até essa validação.
- 2026-12-02: revisão final da branch: aviso de migration antes do deploy, `info` na lista de
  endpoints públicos e duas dívidas em `tech-debt.md` (commit `9a26cb9`).
- 2026-12-03: smoke no aparelho feito pelo usuário (Tarefa 11 do app), tudo ok. Plano concluído;
  os itens de "Pendente antes de publicar" valem para o deploy em produção.
