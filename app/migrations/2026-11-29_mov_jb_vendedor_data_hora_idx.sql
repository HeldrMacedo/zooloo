-- Índice para os relatórios do vendedor (CaixaResumo::calcular) e para a numeração diária do
-- bilhete (BilheteRestService::proximoBilheteNumero): filtram mov_jb por vendedor_id + faixa
-- de data_hora. Sem ele, períodos de até 93 dias fazem seq scan em mov_jb.
--
-- CONCURRENTLY não bloqueia vendas, mas não pode rodar dentro de transação: sem BEGIN/COMMIT.
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-11-29_mov_jb_vendedor_data_hora_idx.sql

CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_mov_jb_vendedor_data_hora
    ON mov_jb (vendedor_id, data_hora);
