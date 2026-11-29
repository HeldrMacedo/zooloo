-- Fechamento manual do dia do vendedor (legado: FechamentoDiaManualActivity).
-- Um registro por vendedor/dia bloqueia novas vendas daquele vendedor naquele dia
-- (BilheteRestService::registrar). O dia seguinte abre sozinho: a trava é por data.
-- Plano: ../app-zooloo/docs/exec-plans/active/2026-11-26-caixa-relatorios.md
--
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-11-29_fechamento_dia.sql

BEGIN;

CREATE TABLE IF NOT EXISTS mov_fechamento_dia (
    fechamento_id   serial PRIMARY KEY,
    vendedor_id     integer   NOT NULL REFERENCES cad_vendedor (vendedor_id) ON UPDATE CASCADE,
    data_referencia date      NOT NULL,
    data_hora       timestamp NOT NULL DEFAULT now(),
    CONSTRAINT uq_fechamento_dia_vendedor_data UNIQUE (vendedor_id, data_referencia)
);

COMMIT;
