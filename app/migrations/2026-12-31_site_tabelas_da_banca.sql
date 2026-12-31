-- Jogo do Bicho e loterias do site nas tabelas da banca (plano 11 do site-zooloo, ADR-006). Rodar depois de
-- 2026-12-31_site_jogos.sql. Idempotente. Para sem gravar nada se a cópia antiga (site.mov_jb) tiver aposta.
--   área, gerente, vendedor e terminal SITE   por onde a aposta do site entra; comissão 0 e sem usuário
--   aposta_vendedor                           o vendedor; a área sai dele. Trocar esconde do site as apostas do anterior
--   site.sorteio_apurado                      sorteio com aposta do site e o resultado já creditado (nulo: nenhum)
--   segurança por linha                       zooloo_site só alcança bilhete do vendedor SITE; os demais papéis, todos

BEGIN;

DO $$
DECLARE
    v_tem      boolean := false;
    v_area     integer;
    v_gerente  integer;
    v_vendedor integer;
BEGIN
    IF to_regclass('site.mov_jb') IS NOT NULL THEN
        LOCK TABLE site.mov_jb IN ACCESS EXCLUSIVE MODE; -- aposta em curso termina antes da conferência; nova espera e falha
        EXECUTE 'SELECT EXISTS (SELECT 1 FROM site.mov_jb)' INTO v_tem;
    END IF;
    IF v_tem THEN
        RAISE EXCEPTION 'site.mov_jb tem aposta: migrar os dados antes de retirar a cópia';
    END IF;

    SELECT v.vendedor_id INTO v_vendedor FROM site.parametro p JOIN public.cad_vendedor v ON v.vendedor_id::text = p.valor WHERE p.chave = 'aposta_vendedor';
    IF v_vendedor IS NULL THEN
        -- A área que o site já usava ou, sem ela, uma chamada SITE. Ids pelo maior, como o painel: as sequências estão atrás.
        SELECT a.area_id INTO v_area FROM public.cad_area a
         WHERE a.area_id::text = (SELECT valor FROM site.parametro WHERE chave = 'aposta_area') OR upper(trim(a.descricao)) = 'SITE'
         ORDER BY a.area_id::text = (SELECT valor FROM site.parametro WHERE chave = 'aposta_area') DESC, a.area_id LIMIT 1;
        -- A comissão da área vai a zero: não pode ser área de quem já vende, nem de gerente que entra no painel.
        IF EXISTS (SELECT 1 FROM public.cad_vendedor WHERE area_id = v_area)
           OR EXISTS (SELECT 1 FROM public.cfg_coletor_area ca JOIN public.cad_coletor g USING (coletor_id) WHERE ca.area_id = v_area AND ca.ativo AND g.usuario_id IS NOT NULL) THEN
            RAISE EXCEPTION 'área % já tem vendedor ou gerente com usuário: o site precisa de uma área só dele', v_area;
        END IF;
        IF v_area IS NULL THEN
            SELECT COALESCE(max(area_id), 0) + 1 INTO v_area FROM public.cad_area;
            INSERT INTO public.cad_area (area_id, descricao, ativo) VALUES (v_area, 'SITE', 'S');
        END IF;

        SELECT coletor_id INTO v_gerente FROM public.cfg_coletor_area WHERE area_id = v_area AND ativo;
        IF v_gerente IS NULL THEN
            SELECT COALESCE(max(coletor_id), 0) + 1 INTO v_gerente FROM public.cad_coletor;
            INSERT INTO public.cad_coletor (coletor_id, area_id, nome, acesso_web, ativo) VALUES (v_gerente, v_area, 'SITE', 'N', 'S');
            INSERT INTO public.cfg_coletor_area (coletor_area_id, coletor_id, area_id, ativo)
            SELECT COALESCE(max(coletor_area_id), 0) + 1, v_gerente, v_area, true FROM public.cfg_coletor_area;
        END IF;

        SELECT COALESCE(max(vendedor_id), 0) + 1 INTO v_vendedor FROM public.cad_vendedor;
        INSERT INTO public.cad_vendedor (vendedor_id, area_id, coletor_id, nome, comissao, pode_cancelar, limite_venda, exibe_comissao, exibe_premiacao,
                                         treinamento, pode_pagar, ativo, observacao)
        VALUES (v_vendedor, v_area, v_gerente, 'SITE', 0, 'N', 0, 'N', 'N', 'N', 'N', 'S', 'Apostas do site. Não ligar a usuário.');
        INSERT INTO public.cad_terminal (terminal_id, vendedor_id, tipo, serial, multi_usuario, ativo)
        SELECT COALESCE(max(terminal_id), 0) + 1, v_vendedor, 'SITE', 'SITE', 'N', 'S' FROM public.cad_terminal;

        -- A comissão da área vence a da modalidade e a do vendedor (func_trg_mv_jb_sorteio_comissao).
        UPDATE public.cfg_vendedor_mod_comissao SET comissao = 0 WHERE area_id = v_area AND modalidade_id IS NULL AND vendedor_id IS NULL;
        IF NOT FOUND THEN
            INSERT INTO public.cfg_vendedor_mod_comissao (vendedor_mod_comissao_id, comissao, area_id)
            SELECT COALESCE(max(vendedor_mod_comissao_id), 0) + 1, 0, v_area FROM public.cfg_vendedor_mod_comissao;
        END IF;

        PERFORM setval('public.cad_area_area_id_seq', GREATEST(v_area, (SELECT last_value FROM public.cad_area_area_id_seq))),
                setval('public.cad_coletor_coletor_id_seq', GREATEST(v_gerente, (SELECT last_value FROM public.cad_coletor_coletor_id_seq))),
                setval('public.cad_vendedor_vendedor_id_seq', GREATEST(v_vendedor, (SELECT last_value FROM public.cad_vendedor_vendedor_id_seq))),
                setval('public.cad_terminal_terminal_id_seq', GREATEST((SELECT max(terminal_id) FROM public.cad_terminal), (SELECT last_value FROM public.cad_terminal_terminal_id_seq))),
                setval('public.cfg_coletor_area_coletor_area_id_seq',
                       GREATEST((SELECT max(coletor_area_id) FROM public.cfg_coletor_area), (SELECT last_value FROM public.cfg_coletor_area_coletor_area_id_seq))),
                setval('public.cfg_vendedor_mod_comissao_vendedor_mod_comissao_id_seq',
                       GREATEST((SELECT max(vendedor_mod_comissao_id) FROM public.cfg_vendedor_mod_comissao), (SELECT last_value FROM public.cfg_vendedor_mod_comissao_vendedor_mod_comissao_id_seq)));
        INSERT INTO site.parametro (chave, valor) VALUES ('aposta_vendedor', v_vendedor::text) ON CONFLICT (chave) DO UPDATE SET valor = EXCLUDED.valor;
    END IF;
    DELETE FROM site.parametro WHERE chave = 'aposta_area';
END $$;

-- SALDO: pago com o saldo do site. Não é dinheiro na mão do vendedor nem Pix desta venda.
ALTER TABLE public.mov_jb DROP CONSTRAINT IF EXISTS ck_mov_jb_meio_pagamento;
ALTER TABLE public.mov_jb ADD CONSTRAINT ck_mov_jb_meio_pagamento CHECK (meio_pagamento::text = ANY (ARRAY['DINHEIRO'::text, 'PIX'::text, 'SALDO'::text]));

-- A ligação com a pessoa e o prêmio creditado apontam para o bilhete da banca.
ALTER TABLE site.aposta_usuario DROP CONSTRAINT IF EXISTS aposta_usuario_jb_id_fkey;
ALTER TABLE site.aposta_usuario ADD CONSTRAINT aposta_usuario_jb_id_fkey FOREIGN KEY (jb_id) REFERENCES public.mov_jb (jb_id);
ALTER TABLE site.aposta_premio DROP CONSTRAINT IF EXISTS aposta_premio_jb_sorteio_id_fkey;
ALTER TABLE site.aposta_premio ADD CONSTRAINT aposta_premio_jb_sorteio_id_fkey FOREIGN KEY (jb_sorteio_id) REFERENCES public.mov_jb_sorteio (jb_sorteio_id);

CREATE TABLE IF NOT EXISTS site.sorteio_apurado (
    sorteio_id integer PRIMARY KEY REFERENCES public.mov_sorteio (sorteio_id) ON DELETE CASCADE,
    numeros    text -- resultado já creditado; diferente do de mov_sorteio: falta apurar ou foi corrigido
);

DROP TABLE IF EXISTS site.mov_jb_sort_palpite, site.mov_jb_sorteio, site.mov_jb, site.mov_sorteio;
DROP FUNCTION IF EXISTS site.func_trg_mv_sorteio_regular(), site.func_trg_mv_sorteio_lotinha(), site.func_trg_mv_sorteio_qui_sen(),
    site.func_trg_mv_jb_sorteio_atualiza_palpites(), site.func_trg_mov_jb_sorteio_previsao(), site.func_trg_mv_jb_sorteio_pagamento(),
    site.func_trg_mv_sorteio_numeros_sem_nulo();

-- Só os ids do vendedor SITE: o papel do site não lê o cadastro de pessoas da banca. Vendedor ou área inativos: nenhuma linha.
CREATE OR REPLACE FUNCTION site.vendedor(OUT vendedor_id integer, OUT area_id integer, OUT coletor_id integer, OUT terminal_id integer) RETURNS SETOF record
    LANGUAGE sql STABLE SECURITY DEFINER
    SET search_path TO 'pg_catalog'
    AS $$
    SELECT v.vendedor_id, v.area_id, v.coletor_id, t.terminal_id
      FROM site.parametro p
      JOIN public.cad_vendedor v ON v.vendedor_id::text = p.valor AND v.ativo = 'S'
      JOIN public.cad_area a ON a.area_id = v.area_id AND a.ativo = 'S'
      JOIN public.cad_terminal t ON t.vendedor_id = v.vendedor_id AND t.ativo = 'S'
     WHERE p.chave = 'aposta_vendedor' ORDER BY t.terminal_id LIMIT 1
$$;
REVOKE ALL ON FUNCTION site.vendedor() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION site.vendedor() TO zooloo_site;

GRANT SELECT, INSERT ON site.sorteio_apurado TO zooloo_site;
GRANT UPDATE (numeros) ON site.sorteio_apurado TO zooloo_site;
GRANT SELECT ON public.cfg_vendedor_mod_comissao TO zooloo_site; -- a trigger de comissão lê com o papel de quem grava
-- INSERT por coluna: o site não diz quem pagou o prêmio, que sairia do caixa desse vendedor.
REVOKE INSERT ON public.mov_jb, public.mov_jb_sorteio, public.mov_jb_sort_palpite FROM zooloo_site;
GRANT SELECT ON public.mov_jb, public.mov_jb_sorteio, public.mov_jb_sort_palpite TO zooloo_site;
GRANT INSERT (jb_id, bilhete_numero, area_id, coletor_id, terminal_id, vendedor_id, sorteios_ids, sorteios_quantidade, total_bilhete,
    comissao_valor, meio_pagamento, data_hora) ON public.mov_jb TO zooloo_site;
GRANT INSERT (jb_sorteio_id, jb_id, sorteio_id, modalidade_id, palpites, palpites_quantidade, colocao_inicial, colocao_final, valor_palpites, total_sorteio,
    rateado, valor_digitado, rateio_grupo, rateio_extracoes, comissao_sorteio, previsao_premio, sorteado, sorteado_colocacao, sorteado_valor,
    sorteado_pago, sorteado_valor_pago) ON public.mov_jb_sorteio TO zooloo_site;
-- Quem insere aqui é a trigger do item, com o papel de quem apostou.
GRANT INSERT (jb_sorteio_id, jb_id, sorteio_id, modalidade_id, palpite, valor_palpite, jogou_colocacao_01, jogou_colocacao_02, jogou_colocacao_03, jogou_colocacao_04, jogou_colocacao_05, jogou_colocacao_06, jogou_colocacao_07, jogou_colocacao_08, jogou_colocacao_09, jogou_colocacao_10,
    premio_colocacao_01, premio_colocacao_02, premio_colocacao_03, premio_colocacao_04, premio_colocacao_05, premio_colocacao_06, premio_colocacao_07, premio_colocacao_08, premio_colocacao_09, premio_colocacao_10) ON public.mov_jb_sort_palpite TO zooloo_site;
GRANT USAGE ON SEQUENCE public.mov_jb_jb_id_seq, public.mov_jb_sorteio_jb_sorteio_id_seq, public.mov_jb_sort_palpite_jb_palpites_id_seq TO zooloo_site;
GRANT UPDATE (comissao_valor, cancelado, cancelado_motivo, data_cancelamento) ON public.mov_jb TO zooloo_site;
GRANT UPDATE (previsao_premio, sorteado_pago, sorteado_valor_pago, pago_em) ON public.mov_jb_sorteio TO zooloo_site;
GRANT UPDATE (premio_colocacao_01, premio_colocacao_02, premio_colocacao_03, premio_colocacao_04, premio_colocacao_05, premio_colocacao_06,
    premio_colocacao_07, premio_colocacao_08, premio_colocacao_09, premio_colocacao_10) ON public.mov_jb_sort_palpite TO zooloo_site;

ALTER TABLE public.mov_jb ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.mov_jb_sorteio ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.mov_jb_sort_palpite ENABLE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS banca ON public.mov_jb;
DROP POLICY IF EXISTS banca ON public.mov_jb_sorteio;
DROP POLICY IF EXISTS banca ON public.mov_jb_sort_palpite;
DROP POLICY IF EXISTS site ON public.mov_jb;
DROP POLICY IF EXISTS site ON public.mov_jb_sorteio;
DROP POLICY IF EXISTS site ON public.mov_jb_sort_palpite;
-- Dono e superusuário nem passam por aqui; esta é para a banca que conecta com outro papel.
CREATE POLICY banca ON public.mov_jb USING (NOT pg_has_role(current_user, 'zooloo_site', 'MEMBER'));
CREATE POLICY banca ON public.mov_jb_sorteio USING (NOT pg_has_role(current_user, 'zooloo_site', 'MEMBER'));
CREATE POLICY banca ON public.mov_jb_sort_palpite USING (NOT pg_has_role(current_user, 'zooloo_site', 'MEMBER'));
CREATE POLICY site ON public.mov_jb TO zooloo_site
    USING (vendedor_id = (SELECT valor::integer FROM site.parametro WHERE chave = 'aposta_vendedor') AND meio_pagamento = 'SALDO');
-- O bilhete lido aqui já passa pela regra acima.
CREATE POLICY site ON public.mov_jb_sorteio TO zooloo_site USING (EXISTS (SELECT 1 FROM public.mov_jb j WHERE j.jb_id = mov_jb_sorteio.jb_id));
-- Palpite pelo item, e não só pelo bilhete: a apuração soma pelo item.
CREATE POLICY site ON public.mov_jb_sort_palpite TO zooloo_site USING (EXISTS (SELECT 1 FROM public.mov_jb_sorteio i
    WHERE i.jb_sorteio_id = mov_jb_sort_palpite.jb_sorteio_id AND i.jb_id = mov_jb_sort_palpite.jb_id AND i.sorteio_id = mov_jb_sort_palpite.sorteio_id));

-- Venda nova só com o cadastro SITE inteiro: área de outro mudaria o relatório e o descarrego dela.
DROP POLICY IF EXISTS site_cadastro ON public.mov_jb;
CREATE POLICY site_cadastro ON public.mov_jb AS RESTRICTIVE FOR INSERT TO zooloo_site
    WITH CHECK ((vendedor_id, area_id, coletor_id, terminal_id) IN (SELECT v.vendedor_id, v.area_id, v.coletor_id, v.terminal_id FROM site.vendedor() v));

-- A chave estrangeira não passa pela segurança por linha: sem isto, o site ligaria uma pessoa ao bilhete de outro vendedor.
ALTER TABLE site.aposta_usuario ENABLE ROW LEVEL SECURITY;
ALTER TABLE site.aposta_premio ENABLE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS banca ON site.aposta_usuario;
DROP POLICY IF EXISTS banca ON site.aposta_premio;
DROP POLICY IF EXISTS site ON site.aposta_usuario;
DROP POLICY IF EXISTS site ON site.aposta_premio;
CREATE POLICY banca ON site.aposta_usuario USING (NOT pg_has_role(current_user, 'zooloo_site', 'MEMBER'));
CREATE POLICY banca ON site.aposta_premio USING (NOT pg_has_role(current_user, 'zooloo_site', 'MEMBER'));
CREATE POLICY site ON site.aposta_usuario TO zooloo_site USING (true) WITH CHECK (EXISTS (SELECT 1 FROM public.mov_jb j WHERE j.jb_id = aposta_usuario.jb_id));
CREATE POLICY site ON site.aposta_premio TO zooloo_site USING (true)
    WITH CHECK (EXISTS (SELECT 1 FROM public.mov_jb_sorteio i WHERE i.jb_sorteio_id = aposta_premio.jb_sorteio_id));

COMMIT;
