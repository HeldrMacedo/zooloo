-- Gerente com várias áreas, cada área com no máximo um gerente.
-- Plano: docs/exec-plans/active/2026-11-29-perfis-master-admin-gerente.md
-- Doc:   docs/design-docs/permissoes.md
--
-- - cfg_coletor_area (gerente x área) passa a ser a fonte das áreas do gerente. Antes só valia
--   com cad_coletor.outras_areas = 'S'; agora vale sempre, e outras_areas fica sem uso.
-- - cad_coletor.area_id continua como "área principal" (a menor área do gerente), só para
--   compatibilidade (payload de login do app). Gerente sem área fica com area_id NULL.
-- - Uma área com mais de um gerente ativo fica com o de menor coletor_id; os outros perdem o vínculo.
-- - cad_vendedor.coletor_id passa a seguir o gerente da área do vendedor.
--
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-05_gerente_areas.sql

BEGIN;

-- 1. Vínculos duplicados (mesmo gerente e área): fica o de menor id.
DELETE FROM cfg_coletor_area a
USING cfg_coletor_area b
WHERE a.coletor_id = b.coletor_id
  AND a.area_id = b.area_id
  AND a.coletor_area_id > b.coletor_area_id;

-- 2. A área principal de cada gerente vira vínculo (se ainda não existir).
INSERT INTO cfg_coletor_area (coletor_id, area_id, ativo, nome)
SELECT c.coletor_id, c.area_id, true, c.nome
FROM cad_coletor c
WHERE c.area_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM cfg_coletor_area ca
                  WHERE ca.coletor_id = c.coletor_id AND ca.area_id = c.area_id);

-- Vínculo de gerente inativo não segura a área.
UPDATE cfg_coletor_area ca SET ativo = false
FROM cad_coletor c
WHERE c.coletor_id = ca.coletor_id AND ca.ativo AND COALESCE(c.ativo, 'N') <> 'S';

-- 3. Área com mais de um gerente: fica o de menor coletor_id; os outros vínculos saem.
DELETE FROM cfg_coletor_area a
WHERE a.ativo
  AND EXISTS (SELECT 1 FROM cfg_coletor_area b
              WHERE b.area_id = a.area_id AND b.ativo AND b.coletor_id < a.coletor_id);

-- 4. Exclusividade garantida pelo banco.
CREATE UNIQUE INDEX IF NOT EXISTS uq_coletor_area_par ON cfg_coletor_area (coletor_id, area_id);
CREATE UNIQUE INDEX IF NOT EXISTS uq_coletor_area_area_ativa ON cfg_coletor_area (area_id) WHERE ativo;

-- 5. Área principal = menor área ativa do gerente (NULL se não sobrou nenhuma).
UPDATE cad_coletor c SET area_id = (
    SELECT MIN(ca.area_id) FROM cfg_coletor_area ca WHERE ca.coletor_id = c.coletor_id AND ca.ativo
)
WHERE COALESCE(c.ativo, 'N') = 'S'
  AND c.area_id IS DISTINCT FROM (
    SELECT MIN(ca.area_id) FROM cfg_coletor_area ca WHERE ca.coletor_id = c.coletor_id AND ca.ativo
  );

-- 6. Vendedor segue o gerente da área.
UPDATE cad_vendedor v SET coletor_id = ca.coletor_id
FROM cfg_coletor_area ca
WHERE ca.area_id = v.area_id AND ca.ativo AND v.coletor_id IS DISTINCT FROM ca.coletor_id;

COMMIT;
