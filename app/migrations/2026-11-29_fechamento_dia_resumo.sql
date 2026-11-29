-- Fechamento do dia: retrato do resumo no comprovante e hora local no DEFAULT.
-- - resumo: CaixaResumo::calcular gravado no momento do fechamento. A reimpressão
--   (FechamentoDiaRestService::situacao) devolve este retrato, não um recálculo.
--   Tipo json (não jsonb) para preservar a ordem das chaves e os decimais (0.0) do PHP.
-- - data_hora DEFAULT em America/Sao_Paulo, como o resto do sistema grava (o banco roda em UTC).
-- Plano: docs/exec-plans/completed/2026-11-29-revisao-caixa-relatorios.md
--
-- Idempotente. Rodar nos bancos "applications" e "teste", ANTES de publicar o código:
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-11-29_fechamento_dia_resumo.sql

BEGIN;

ALTER TABLE mov_fechamento_dia ADD COLUMN IF NOT EXISTS resumo json;

ALTER TABLE mov_fechamento_dia
    ALTER COLUMN data_hora SET DEFAULT (now() AT TIME ZONE 'America/Sao_Paulo');

COMMIT;
