-- Tamanho da cartela de dezenas (Quininha/Seninha/Lotinha) por modalidade: o app desenha a
-- cartela de 01 até este número e o BilheteRestService::registrar recusa dezena fora dela.
-- A quantidade de dezenas que o vendedor marca continua em cad_modalidade.multiplicador
-- ("Qtd Números" no admin). Ignorado nas modalidades do JB.
-- Plano: docs/exec-plans/completed/2026-12-01-jogos-dezenas.md
--
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-01_modalidade_qtd_dezenas_grade.sql

ALTER TABLE cad_modalidade ADD COLUMN IF NOT EXISTS qtd_dezenas_grade integer NOT NULL DEFAULT 80;

ALTER TABLE cad_modalidade DROP CONSTRAINT IF EXISTS ck_cad_modalidade_qtd_dezenas_grade;
ALTER TABLE cad_modalidade ADD CONSTRAINT ck_cad_modalidade_qtd_dezenas_grade
    CHECK (qtd_dezenas_grade BETWEEN 1 AND 99);
