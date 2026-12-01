-- Venda idempotente: o app gera uma chave por tentativa de venda e a envia no
-- BilheteRestService::registrar. Se a resposta se perde (rede caiu, timeout), o reenvio com a
-- mesma chave devolve o bilhete já gravado em vez de criar outro.
-- Plano: ../app-zooloo/docs/exec-plans/active/2026-11-26-fila-offline-venda.md
--
-- A chave é única por vendedor (chaves de vendedores diferentes não colidem). Bilhetes antigos e
-- vendas sem chave ficam com NULL, fora do índice.
--
-- CONCURRENTLY não bloqueia vendas, mas não pode rodar dentro de transação: sem BEGIN/COMMIT.
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-01_mov_jb_chave_idempotencia.sql

ALTER TABLE mov_jb ADD COLUMN IF NOT EXISTS chave_idempotencia varchar(64);

CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS uq_mov_jb_chave_idempotencia
    ON mov_jb (vendedor_id, chave_idempotencia) WHERE chave_idempotencia IS NOT NULL;
