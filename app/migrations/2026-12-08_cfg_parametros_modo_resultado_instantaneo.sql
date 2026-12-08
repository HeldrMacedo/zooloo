-- Revelação em cartas do resultado instantâneo no app: N = pule direto (como antes),
-- C = cartas sem animação, A = cartas com revelação animada. Só vale com ativo_instantaneo ligado.
-- Spec: ../app-zooloo/docs/design-docs/2026-12-08-revelacao-cartas-instantaneo.md
--
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-08_cfg_parametros_modo_resultado_instantaneo.sql

ALTER TABLE cfg_parametros ADD COLUMN IF NOT EXISTS modo_resultado_instantaneo char(1) NOT NULL DEFAULT 'N';

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ck_cfg_parametros_modo_resultado_instantaneo') THEN
        ALTER TABLE cfg_parametros ADD CONSTRAINT ck_cfg_parametros_modo_resultado_instantaneo
            CHECK (modo_resultado_instantaneo IN ('N', 'C', 'A'));
    END IF;
END $$;
