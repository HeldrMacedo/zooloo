-- Site público: papel do banco, parâmetros e permissões. Rodar depois de 2026-12-29_site_schema.sql.
-- O papel nasce sem senha; ela é definida fora do git (docs/design-docs/configuracao-ambiente.md). Idempotente.
-- Tabela nova do site: a própria migration dá a permissão ao papel, só do que ele usa.

BEGIN;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'zooloo_site') THEN
        CREATE ROLE zooloo_site LOGIN;
    END IF;
END $$;

CREATE TABLE IF NOT EXISTS site.parametro (
    chave         character varying(60) PRIMARY KEY,
    valor         text NOT NULL,
    atualizado_em timestamp with time zone DEFAULT now() NOT NULL
);

-- O site nasce fechado; quem abre é o painel.
INSERT INTO site.parametro (chave, valor) VALUES ('site_aberto', 'N'), ('versao_minima', '1')
ON CONFLICT (chave) DO NOTHING;

GRANT USAGE ON SCHEMA public, site TO zooloo_site;

GRANT SELECT ON public.cad_area, public.cad_extracao, public.cad_modalidade, public.cfg_area_cotacao,
    public.cfg_area_extracao, public.cfg_area_limite, public.cfg_extracao_modalidade, public.cfg_palpite_cotado,
    public.int_grupo, public.int_jogo, public.mov_sorteio TO zooloo_site;

-- A cópia sai em 2026-12-31_site_tabelas_da_banca.sql: banco criado do schema.sql atual já nasce sem ela.
DO $$
BEGIN
    IF to_regclass('site.mov_jb') IS NOT NULL THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON site.mov_sorteio, site.mov_jb, site.mov_jb_sorteio, site.mov_jb_sort_palpite TO zooloo_site;
        GRANT USAGE, SELECT ON SEQUENCE site.mov_jb_jb_id_seq, site.mov_jb_sorteio_jb_sorteio_id_seq,
            site.mov_jb_sort_palpite_jb_palpites_id_seq TO zooloo_site;
    END IF;
END $$;
GRANT SELECT ON site.parametro TO zooloo_site;

-- Papel que já existia com poder demais não serve: a migration para aqui, sem gravar nada.
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'zooloo_site' AND (rolsuper OR rolcreaterole OR rolcreatedb OR rolbypassrls))
       OR EXISTS (SELECT 1 FROM pg_auth_members WHERE member = 'zooloo_site'::regrole)
       OR has_schema_privilege('zooloo_site', 'public', 'CREATE')
       OR EXISTS (SELECT 1 FROM pg_class WHERE relnamespace = 'public'::regnamespace 
                  AND CASE WHEN relkind = 'S' THEN has_sequence_privilege('zooloo_site', oid, 'USAGE, UPDATE')
                           WHEN relkind IN ('r', 'p', 'v', 'm') THEN has_table_privilege('zooloo_site', oid, 'DELETE, TRUNCATE')
                                OR has_any_column_privilege('zooloo_site', oid, 'INSERT, UPDATE') END) THEN
        RAISE EXCEPTION 'O papel zooloo_site tem privilégio administrativo ou escrita em public';
    END IF;
END $$;

COMMIT;
