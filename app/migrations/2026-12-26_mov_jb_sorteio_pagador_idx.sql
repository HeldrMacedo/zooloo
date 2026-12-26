-- Índice do prêmio pago por quem pagou: CaixaResumo::calcular e Coleta::saldos filtram
-- mov_jb_sorteio por pago_usuario_id (antes, pelo vendedor do bilhete). Sem ele, cada resumo de caixa
-- do app faz seq scan em mov_jb_sorteio.
--
-- CONCURRENTLY não bloqueia vendas, mas não pode rodar dentro de transação: sem BEGIN/COMMIT.
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-26_mov_jb_sorteio_pagador_idx.sql

CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_mov_jb_sorteio_pagador
    ON mov_jb_sorteio (pago_usuario_id, pago_em) WHERE sorteado_pago = 'S';
