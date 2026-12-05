-- int_grupo igual ao legado: final_grupo_id de 0 a 99, com o 0 (milhar terminada em "00") no
-- grupo 25 (VACA).
--
-- Os bancos do zooloo vieram com final_grupo_id de 1 a 100. A apuração do JB
-- (func_trg_mv_sorteio_regular) faz substring(milhar from 3 for 2)::int4 = final_grupo_id: o
-- final "00" vira 0, não acha grupo e a milhar some do join. Como a colocação é o row_number()
-- calculado depois do join, os prêmios seguintes sobem uma posição: Grupo 25, Dezena 00,
-- Centena x00 e Milhar xx00 nunca pagavam, e quem jogou no 1º recebia pela 2ª milhar. O 100
-- nunca casa (o final tem dois dígitos) e sai.
--
-- Conferir antes em produção: SELECT min(final_grupo_id), max(final_grupo_id) FROM int_grupo;
-- (0 e 99 = já está certo e a migration não muda nada).
--
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- docker exec -i applications_db psql -U postgres -d teste -v ON_ERROR_STOP=1 < app/migrations/2026-12-05_int_grupo_final_00.sql

BEGIN;

INSERT INTO int_grupo (final_grupo_id, grupo, descricao, ativo)
SELECT 0, grupo, descricao, ativo FROM int_grupo WHERE final_grupo_id = 100
ON CONFLICT (final_grupo_id) DO NOTHING;

-- Sem a linha 100 (banco já igual ao legado ou sem ela por outro motivo): grava o grupo 25 direto.
INSERT INTO int_grupo (final_grupo_id, grupo, descricao, ativo)
VALUES (0, '25', 'VACA', 'S')
ON CONFLICT (final_grupo_id) DO NOTHING;

DELETE FROM int_grupo WHERE final_grupo_id = 100;

DO $$
BEGIN
    IF (SELECT count(*) FROM int_grupo WHERE final_grupo_id BETWEEN 0 AND 99) <> 100
       OR (SELECT trim(grupo) FROM int_grupo WHERE final_grupo_id = 0) <> '25' THEN
        RAISE EXCEPTION 'int_grupo incompleto: esperado final_grupo_id de 0 a 99, com o 0 no grupo 25';
    END IF;
END $$;

COMMIT;
