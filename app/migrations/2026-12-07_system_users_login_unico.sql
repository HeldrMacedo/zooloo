-- Login único sem diferenciar maiúsculas (igual ao legado, que grava o login em minúsculas).
-- Plano: docs/exec-plans/completed/2026-12-07-auditoria-cadastros.md
--
-- - Aborta listando os logins repetidos se já houver duplicata; resolva à mão e rode de novo.
-- - As telas (GerenteForm, VendedorForm, UsuarioForm) passam a gravar o login em minúsculas e
--   SystemUser::newFromLogin compara sem caixa; o índice garante a regra no banco.
--
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-07_system_users_login_unico.sql

BEGIN;

DO $$
DECLARE
    repetidos text;
BEGIN
    SELECT string_agg(l, ', ' ORDER BY l) INTO repetidos
    FROM (SELECT lower(login) AS l FROM system_users GROUP BY lower(login) HAVING count(*) > 1) d;

    IF repetidos IS NOT NULL THEN
        RAISE EXCEPTION 'Logins repetidos (sem diferenciar maiúsculas): %', repetidos;
    END IF;
END $$;

CREATE UNIQUE INDEX IF NOT EXISTS uq_system_users_login ON system_users (lower(login));

COMMIT;
