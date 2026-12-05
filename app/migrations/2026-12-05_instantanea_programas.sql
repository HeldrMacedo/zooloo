-- JB > Instantânea: programas do cadastro das modalidades instantâneas.
-- Master (1) e Administrador (6): lista e formulário. Gerente (4): só a lista (somente leitura,
-- EscopoAcesso::SOMENTE_LEITURA_GERENTE). Ids por MAX(id)+n (tabelas sem sequence). Idempotente.

BEGIN;

INSERT INTO system_program (id, name, controller)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_program) + ROW_NUMBER() OVER (ORDER BY n.controller), n.name, n.controller
FROM (VALUES ('Modalidades instantâneas', 'InstantaneaModalidadeList'),
             ('Modalidade instantânea', 'InstantaneaModalidadeForm')) AS n(name, controller)
WHERE NOT EXISTS (SELECT 1 FROM system_program p WHERE p.controller = n.controller);

INSERT INTO system_group_program (id, system_group_id, system_program_id)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_group_program) + ROW_NUMBER() OVER (ORDER BY g.grupo, p.id), g.grupo, p.id
FROM system_program p
JOIN (VALUES (1, 'InstantaneaModalidadeList'), (1, 'InstantaneaModalidadeForm'),
             (6, 'InstantaneaModalidadeList'), (6, 'InstantaneaModalidadeForm'),
             (4, 'InstantaneaModalidadeList')) AS g(grupo, controller) ON g.controller = p.controller
WHERE NOT EXISTS (SELECT 1 FROM system_group_program gp
                  WHERE gp.system_group_id = g.grupo AND gp.system_program_id = p.id);

COMMIT;
