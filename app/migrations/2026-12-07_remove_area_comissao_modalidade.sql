-- Configurações › Área Comissão Modalidade sai do sistema: nenhuma trigger, view ou PHP lê
-- cfg_area_comissao_modalidade e o legado esconde a tela. Apaga os programas e as permissões;
-- a tabela fica até conferir produção (tech-debt.md). Idempotente.

BEGIN;

DELETE FROM system_group_program
WHERE system_program_id IN (SELECT id FROM system_program
                            WHERE controller IN ('AreaComissaoModalidadeList', 'AreaComissaoModalidadeForm'));

DELETE FROM system_user_program
WHERE system_program_id IN (SELECT id FROM system_program
                            WHERE controller IN ('AreaComissaoModalidadeList', 'AreaComissaoModalidadeForm'));

DELETE FROM system_program_method_role
WHERE system_program_id IN (SELECT id FROM system_program
                            WHERE controller IN ('AreaComissaoModalidadeList', 'AreaComissaoModalidadeForm'));

DELETE FROM system_program
WHERE controller IN ('AreaComissaoModalidadeList', 'AreaComissaoModalidadeForm');

COMMIT;
