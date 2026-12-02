-- Atualização do app por APK próprio (o app não está na Play Store): o painel informa a versão
-- mínima para vender, a versão atual e a URL do APK. Versões são o versionCode do Android.
-- app_versao_minima NULL = sem bloqueio. As colunas legadas versao_id/versao_app não são usadas.
-- Spec: ../app-zooloo/docs/design-docs/atualizacao-app.md
--
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-02_cfg_parametros_app_versao.sql

ALTER TABLE cfg_parametros ADD COLUMN IF NOT EXISTS app_versao_minima integer;
ALTER TABLE cfg_parametros ADD COLUMN IF NOT EXISTS app_versao_atual integer;
ALTER TABLE cfg_parametros ADD COLUMN IF NOT EXISTS app_url_apk varchar(255);
