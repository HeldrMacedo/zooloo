-- B64: início e saldo inicial da coleta por ponto (vendedor que entra na coleta depois do início global).
--   coleta_data_inicio   vale quando não é anterior a cfg_parametros.coleta_data_inicio; nulo = só a data global.
--   coleta_saldo_inicial saldo trazido de fora nessa data: positivo = o ponto deve, negativo = o coletor deve.
-- B65: programa da consulta Relatórios > Coleta para Master (1), Administrador (6) e Gerente (4).
-- Ids por MAX(id)+n (tabelas sem sequence). Idempotente. Rodar na publicação antes do código.

BEGIN;

ALTER TABLE cad_vendedor ADD COLUMN IF NOT EXISTS coleta_data_inicio date;
ALTER TABLE cad_vendedor ADD COLUMN IF NOT EXISTS coleta_saldo_inicial numeric(15,2);
ALTER TABLE cad_vendedor DROP CONSTRAINT IF EXISTS cad_vendedor_coleta_saldo_inicial_check;
ALTER TABLE cad_vendedor ADD CONSTRAINT cad_vendedor_coleta_saldo_inicial_check
    CHECK (coleta_saldo_inicial IS NULL OR coleta_data_inicio IS NOT NULL);

INSERT INTO system_program (id, name, controller)
SELECT (SELECT COALESCE(MAX(id), 0) + 1 FROM system_program), 'Coleta', 'ColetaList'
WHERE NOT EXISTS (SELECT 1 FROM system_program WHERE controller = 'ColetaList');

INSERT INTO system_group_program (id, system_group_id, system_program_id)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_group_program) + ROW_NUMBER() OVER (ORDER BY g.grupo), g.grupo, p.id
FROM system_program p
CROSS JOIN (VALUES (1), (4), (6)) AS g(grupo)
WHERE p.controller = 'ColetaList'
  AND NOT EXISTS (SELECT 1 FROM system_group_program gp
                  WHERE gp.system_group_id = g.grupo AND gp.system_program_id = p.id);

COMMIT;
