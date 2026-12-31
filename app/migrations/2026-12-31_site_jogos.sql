-- Aposta e prêmio do site (plano 06 do site-zooloo). Rodar depois de 2026-12-31_site_carteira_estorno.sql. Idempotente.
--   aposta_usuario  liga site.mov_jb à pessoa. A chave é única por pessoa, não por vendedor.
--   aposta_premio   quanto cada item já creditou. falta_centavos: correção para menos que encontrou o prêmio já gasto.

BEGIN;

CREATE TABLE IF NOT EXISTS site.aposta_usuario (
    jb_id         integer PRIMARY KEY REFERENCES site.mov_jb (jb_id),
    usuario_id    integer NOT NULL REFERENCES site.usuario (usuario_id),
    chave         character varying(64) NOT NULL,
    pedido        character(64) NOT NULL, -- sha256 do que foi enviado: a mesma chave com outra aposta é recusada
    lancamento_id bigint NOT NULL UNIQUE REFERENCES site.carteira_lancamento (lancamento_id),
    criado_em     timestamp with time zone DEFAULT now() NOT NULL,
    avisado_em    timestamp with time zone, -- aviso de resultado resolvido: enviado, não pedido ou aposta cancelada
    CONSTRAINT uq_site_aposta_chave UNIQUE (usuario_id, chave)
);
CREATE INDEX IF NOT EXISTS idx_site_aposta_usuario ON site.aposta_usuario (usuario_id, jb_id);
CREATE INDEX IF NOT EXISTS idx_site_aposta_sem_aviso ON site.aposta_usuario (jb_id) WHERE avisado_em IS NULL;

-- A referência é à carteira, não ao usuário: a apuração não pode esperar a trava da conta de quem está apostando.
CREATE TABLE IF NOT EXISTS site.aposta_premio (
    jb_sorteio_id   integer PRIMARY KEY REFERENCES site.mov_jb_sorteio (jb_sorteio_id),
    usuario_id      integer NOT NULL REFERENCES site.carteira (usuario_id),
    lancamento_id   bigint NOT NULL UNIQUE REFERENCES site.carteira_lancamento (lancamento_id),
    premio_centavos bigint NOT NULL CHECK (premio_centavos >= 0),
    falta_centavos  bigint DEFAULT 0 NOT NULL CHECK (falta_centavos >= 0),
    versao          integer DEFAULT 0 NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_site_premio_falta ON site.aposta_premio (usuario_id) WHERE falta_centavos > 0;

-- Quem garante um sorteio aberto por dia é public. Na cópia, sorteio remarcado esbarraria no que ocupou a data antiga.
DROP INDEX IF EXISTS site.mov_sorteio_extracao_id_data_sorteio_idx;
ALTER TABLE IF EXISTS site.mov_sorteio DROP CONSTRAINT IF EXISTS mov_sorteio_extracao_id_sorteio_numero_key;

-- aposta_area: cad_area do site; 0 = sem jogo. As loterias nascem fechadas, uma a uma. O JB não tem parâmetro: só em teste.
INSERT INTO site.parametro (chave, valor) VALUES
    ('aposta_area', '0'), ('aposta_quininha', 'N'), ('aposta_seninha', 'N'), ('aposta_lotinha', 'N')
ON CONFLICT (chave) DO NOTHING;

GRANT SELECT, INSERT ON site.aposta_usuario, site.aposta_premio TO zooloo_site;
GRANT UPDATE (avisado_em) ON site.aposta_usuario TO zooloo_site;
GRANT UPDATE (premio_centavos, falta_centavos, versao) ON site.aposta_premio TO zooloo_site;

-- Só o que diz quais jogos a banca ligou e a milhar brinde.
GRANT SELECT (parametros_id, ativo_quininha, ativo_seninha, ativo_lotinha, ativo_instantaneo,
    ativo_milharpremiada, valor_milhar_brinde, valor_milharpremiada) ON public.cfg_parametros TO zooloo_site;

-- FOR SHARE exige UPDATE na tabela, que o papel do site não tem. A função só trava, em ordem, e não devolve nada.
-- Conflita com o FOR NO KEY UPDATE de ResultadoGravacao::travar: resultado e aposta esperam um pelo outro.
CREATE OR REPLACE FUNCTION site.travar_sorteios(ids integer[]) RETURNS void
    LANGUAGE plpgsql SECURITY DEFINER
    SET search_path TO 'pg_catalog'
    AS $$
BEGIN
    PERFORM 1 FROM public.mov_sorteio WHERE sorteio_id = ANY (ids) ORDER BY sorteio_id FOR SHARE;
END;
$$;
REVOKE ALL ON FUNCTION site.travar_sorteios(integer[]) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION site.travar_sorteios(integer[]) TO zooloo_site;

COMMIT;
