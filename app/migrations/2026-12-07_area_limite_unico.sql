-- Um limite por área e modalidade em cfg_area_limite.
-- Plano: docs/exec-plans/completed/2026-12-07-auditoria-comissao-cotacao.md (tarefa 4)
--
-- - Aborta listando as combinações repetidas se já houver duplicata; resolva à mão e rode de novo.
-- - O AreaLimiteForm recusa a duplicidade na criação e na edição; o índice garante a regra no banco
--   (com duas linhas, o /modalidades/disponiveis repetia a modalidade).
--
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-07_area_limite_unico.sql

BEGIN;

DO $$
DECLARE
    repetidos text;
BEGIN
    SELECT string_agg('área ' || area_id || '/modalidade ' || modalidade_id, ', ') INTO repetidos
    FROM (SELECT area_id, modalidade_id FROM cfg_area_limite
          GROUP BY area_id, modalidade_id HAVING count(*) > 1) d;

    IF repetidos IS NOT NULL THEN
        RAISE EXCEPTION 'Limites repetidos em cfg_area_limite: %', repetidos;
    END IF;
END $$;

CREATE UNIQUE INDEX IF NOT EXISTS uq_area_limite ON cfg_area_limite (area_id, modalidade_id);

COMMIT;
