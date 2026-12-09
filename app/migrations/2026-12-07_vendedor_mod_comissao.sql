-- Configurações > Vendedor Comissão Modalidade (cfg_vendedor_mod_comissao, lida pela trigger
-- func_trg_mv_jb_sorteio_comissao). Programas para Master (1) e Administrador (6) e índice único da
-- combinação área/modalidade/vendedor (vazio = todas/todos). Ids por MAX(id)+n (tabelas sem
-- sequence). Idempotente.

BEGIN;

INSERT INTO system_program (id, name, controller)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_program) + ROW_NUMBER() OVER (ORDER BY n.controller), n.name, n.controller
FROM (VALUES ('Vendedor Comissão Modalidade', 'VendedorModComissaoList'),
             ('Vendedor Comissão Modalidade (form)', 'VendedorModComissaoForm')) AS n(name, controller)
WHERE NOT EXISTS (SELECT 1 FROM system_program p WHERE p.controller = n.controller);

INSERT INTO system_group_program (id, system_group_id, system_program_id)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_group_program) + ROW_NUMBER() OVER (ORDER BY g.grupo, p.id), g.grupo, p.id
FROM system_program p
JOIN (VALUES (1, 'VendedorModComissaoList'), (1, 'VendedorModComissaoForm'),
             (6, 'VendedorModComissaoList'), (6, 'VendedorModComissaoForm')) AS g(grupo, controller) ON g.controller = p.controller
WHERE NOT EXISTS (SELECT 1 FROM system_group_program gp
                  WHERE gp.system_group_id = g.grupo AND gp.system_program_id = p.id);

CREATE UNIQUE INDEX IF NOT EXISTS uq_vendedor_mod_comissao
    ON cfg_vendedor_mod_comissao (COALESCE(area_id, 0), COALESCE(modalidade_id, 0), COALESCE(vendedor_id, 0));

COMMIT;
