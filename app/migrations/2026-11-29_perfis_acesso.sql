-- Perfis de acesso do painel web: Master (grupo 1), Administrador (grupo 6), Gerente (grupo 4).
-- Plano: docs/exec-plans/active/2026-11-29-perfis-master-admin-gerente.md
-- Doc:   docs/design-docs/permissoes.md
--
-- - Master: todos os programas, inclusive os do framework (System*).
-- - Administrador: todos os programas de negócio e as telas básicas (tela inicial e perfil);
--   nenhum outro System*, nem CommonPage, nem os de negócio exclusivos do Master
--   (ParametrosSistemaForm, ParametrosSistemaList).
-- - Gerente: lista explícita (decisão D3). O que ele vê de cada tela (só as áreas dele, somente
--   leitura etc.) é regra de código: EscopoAcesso.
-- - "Template - Users" (grupo 2) fica só com as telas básicas; mensagens, drive, wiki, posts e
--   notificações do template passam a ser só do Master (decisão D4).
-- - Grupo 3 ("Application - Programs") sai: só tinha AreaList/AreaForm, redundante.
--
-- As tabelas system_* não têm sequence (IDPOLICY max): ids novos = MAX(id) + n.
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-11-29_perfis_acesso.sql

BEGIN;

-- 1. Grupos
UPDATE system_group SET name = 'Master' WHERE id = 1;

INSERT INTO system_group (id, name)
SELECT 6, 'Administrador'
WHERE NOT EXISTS (SELECT 1 FROM system_group WHERE id = 6);

-- 2. Programas novos
CREATE TEMP TABLE tmp_programa_novo (name text, controller text) ON COMMIT DROP;
INSERT INTO tmp_programa_novo VALUES
    ('Parâmetros do Sistema', 'ParametrosSistemaForm'),
    ('Parâmetros do Sistema (lista)', 'ParametrosSistemaList'),
    ('Usuários', 'UsuarioList'),
    ('Usuário', 'UsuarioForm');

INSERT INTO system_program (id, name, controller)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_program) + ROW_NUMBER() OVER (ORDER BY n.controller), n.name, n.controller
FROM tmp_programa_novo n
WHERE NOT EXISTS (SELECT 1 FROM system_program p WHERE p.controller = n.controller);

-- Telas básicas de todo usuário do painel (tela inicial e perfil).
CREATE TEMP TABLE tmp_basico (controller text) ON COMMIT DROP;
INSERT INTO tmp_basico VALUES ('WelcomeView'), ('SystemProfileView'), ('SystemProfileForm');

-- 3. Administrador (6): tira o que não é dele (rodada anterior ou cadastro manual) e completa o resto.
DELETE FROM system_group_program gp
USING system_program p
WHERE gp.system_program_id = p.id
  AND gp.system_group_id = 6
  AND ((p.controller LIKE 'System%' AND p.controller NOT IN (SELECT controller FROM tmp_basico))
       OR p.controller IN ('CommonPage', 'ParametrosSistemaForm', 'ParametrosSistemaList'));

INSERT INTO system_group_program (id, system_group_id, system_program_id)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_group_program) + ROW_NUMBER() OVER (ORDER BY p.id), 6, p.id
FROM system_program p
WHERE (p.controller NOT LIKE 'System%' OR p.controller IN (SELECT controller FROM tmp_basico))
  AND p.controller NOT IN ('CommonPage', 'ParametrosSistemaForm', 'ParametrosSistemaList')
  AND NOT EXISTS (SELECT 1 FROM system_group_program gp
                  WHERE gp.system_group_id = 6 AND gp.system_program_id = p.id);

-- 4. Master (1): todos os programas.
INSERT INTO system_group_program (id, system_group_id, system_program_id)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_group_program) + ROW_NUMBER() OVER (ORDER BY p.id), 1, p.id
FROM system_program p
WHERE NOT EXISTS (SELECT 1 FROM system_group_program gp
                  WHERE gp.system_group_id = 1 AND gp.system_program_id = p.id);

-- 5. Gerente (4): exatamente esta lista.
CREATE TEMP TABLE tmp_gerente (controller text) ON COMMIT DROP;
INSERT INTO tmp_gerente VALUES
    -- Cadastros (só os dados das áreas dele; Gerente: só o próprio, login e senha)
    ('GerenteList'), ('GerenteForm'), ('VendedorList'), ('VendedorForm'), ('TerminalList'), ('TerminalForm'),
    -- JB, Lotinha, Quininha, Seninha: somente leitura (EscopoAcesso::SOMENTE_LEITURA_GERENTE)
    ('ExtracaoList'), ('ModalidadeList'), ('ResultadoList'), ('InstantaneaModalidadeList'),
    ('LotinhaExtracaoList'), ('LotinhaModalidadeList'), ('LotinhaResultadoList'),
    ('QuininhaExtracaoList'), ('QuininhaModalidadeList'), ('QuininhaResultadoList'),
    ('SeninhaExtracaoList'), ('SeninhaModalidadeList'), ('SeninhaResultadoList'),
    -- Operacional (só as áreas dele)
    ('ConsultaVendasList'), ('VendasPorSorteioList'), ('PremiacaoList'), ('ApuracaoList'),
    ('MapaApostasList'), ('BilheteList'), ('DescarregoList'),
    -- Relatórios (só as áreas dele)
    ('MovimentoExtracaoList'), ('GeralCaixaJbList'), ('GeralFinanceiroList'), ('GeralComissaoList'),
    ('MovimentoVendasModalidadeList'), ('MovimentoVendasVendedorList'), ('MovimentoVendasExtracaoList'),
    -- Básicas
    ('WelcomeView'), ('SystemProfileView'), ('SystemProfileForm');

DELETE FROM system_group_program gp
USING system_program p
WHERE gp.system_program_id = p.id
  AND gp.system_group_id = 4
  AND p.controller NOT IN (SELECT controller FROM tmp_gerente);

INSERT INTO system_group_program (id, system_group_id, system_program_id)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_group_program) + ROW_NUMBER() OVER (ORDER BY p.id), 4, p.id
FROM system_program p
WHERE p.controller IN (SELECT controller FROM tmp_gerente)
  AND NOT EXISTS (SELECT 1 FROM system_group_program gp
                  WHERE gp.system_group_id = 4 AND gp.system_program_id = p.id);

-- 6. "Template - Users" (2): só as telas básicas.
DELETE FROM system_group_program gp
USING system_program p
WHERE gp.system_program_id = p.id
  AND gp.system_group_id = 2
  AND p.controller NOT IN (SELECT controller FROM tmp_basico);

INSERT INTO system_group_program (id, system_group_id, system_program_id)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_group_program) + ROW_NUMBER() OVER (ORDER BY p.id), 2, p.id
FROM system_program p
WHERE p.controller IN (SELECT controller FROM tmp_basico)
  AND NOT EXISTS (SELECT 1 FROM system_group_program gp
                  WHERE gp.system_group_id = 2 AND gp.system_program_id = p.id);

-- 7. Grupo 3 ("Application - Programs") sai.
DELETE FROM system_group_program WHERE system_group_id = 3;
DELETE FROM system_user_group    WHERE system_group_id = 3;
DELETE FROM system_group         WHERE id = 3;

COMMIT;
