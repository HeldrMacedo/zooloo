-- Leitura do QR Code do pule: o QR traz só o string_autorizacao e o app busca o bilhete com
-- BilheteRestService::porAutorizacao, sempre filtrando pelo vendedor autenticado.
-- Plano: ../app-zooloo/docs/exec-plans/active/2026-11-26-leitor-qrcode-pule.md
--
-- Índice comum (não único): o código não tem garantia de unicidade no legado; num conflito, o
-- serviço devolve o bilhete mais recente.
--
-- CONCURRENTLY não bloqueia vendas, mas não pode rodar dentro de transação: sem BEGIN/COMMIT.
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-01_mov_jb_vendedor_autorizacao_idx.sql

CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_mov_jb_vendedor_autorizacao
    ON mov_jb (vendedor_id, string_autorizacao);
