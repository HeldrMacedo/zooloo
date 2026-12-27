-- Retira estruturas que nenhuma trigger, view ou PHP usa (B08 a B11 e B52):
-- - tabelas system_user_area, cfg_grade_comissao_itens, cfg_grade_comissao e cfg_area_comissao_modalidade;
-- - cad_coletor.outras_areas (as áreas do gerente vêm de cfg_coletor_area);
-- - cad_extracao.limite_palpite, também em vw_sorteio, e cfg_parametros.limite_extracao. Os limites da
--   venda continuam em cad_modalidade.limite_palpite e cfg_area_limite.
-- Para sem mudar nada se houver dado sem destino. cfg_parametros.limite_extracao (S/N sem efeito) se perde.
-- Idempotente. Fazer backup antes e rodar DEPOIS de publicar o código: o código anterior lê as colunas.

BEGIN;

DO $$
DECLARE
    v_tabela text;
    v_tem_dados boolean;
BEGIN
    -- Trava antes de conferir: ninguém grava entre a conferência e o DROP.
    LOCK TABLE public.cad_extracao, public.cad_coletor, public.cfg_coletor_area, public.cfg_parametros IN ACCESS EXCLUSIVE MODE;

    FOREACH v_tabela IN ARRAY ARRAY['system_user_area', 'cfg_grade_comissao_itens', 'cfg_grade_comissao', 'cfg_area_comissao_modalidade'] LOOP
        IF to_regclass('public.' || v_tabela) IS NOT NULL THEN
            EXECUTE format('LOCK TABLE public.%I IN ACCESS EXCLUSIVE MODE', v_tabela);
            EXECUTE format('SELECT EXISTS (SELECT 1 FROM public.%I)', v_tabela) INTO v_tem_dados;
            IF v_tem_dados THEN
                RAISE EXCEPTION '% tem dados; confira o destino antes de apagar.', v_tabela;
            END IF;
        END IF;
    END LOOP;

    IF EXISTS (SELECT 1 FROM information_schema.columns
               WHERE table_schema = 'public' AND table_name = 'cad_extracao' AND column_name = 'limite_palpite') THEN
        EXECUTE 'SELECT EXISTS (SELECT 1 FROM public.cad_extracao WHERE limite_palpite IS NOT NULL)' INTO v_tem_dados;
        IF v_tem_dados THEN
            RAISE EXCEPTION 'cad_extracao.limite_palpite tem dados; confira o destino antes de apagar.';
        END IF;
    END IF;

    IF EXISTS (SELECT 1 FROM information_schema.columns
               WHERE table_schema = 'public' AND table_name = 'cad_coletor' AND column_name = 'outras_areas') THEN
        EXECUTE $q$SELECT EXISTS (SELECT 1 FROM public.cad_coletor c
                                  WHERE c.outras_areas = 'S' AND c.ativo = 'S'
                                    AND NOT EXISTS (SELECT 1 FROM public.cfg_coletor_area ca
                                                    WHERE ca.coletor_id = c.coletor_id AND ca.ativo AND ca.area_id IS NOT NULL))$q$ INTO v_tem_dados;
        IF v_tem_dados THEN
            RAISE EXCEPTION 'Gerente ativo com outras_areas = S sem vínculo em cfg_coletor_area; confira as áreas dele antes.';
        END IF;
    END IF;
END $$;

-- Sem CASCADE: dependência desconhecida faz a migration falhar.
DROP TABLE IF EXISTS public.system_user_area;
DROP TABLE IF EXISTS public.cfg_grade_comissao_itens;
DROP TABLE IF EXISTS public.cfg_grade_comissao;
DROP TABLE IF EXISTS public.cfg_area_comissao_modalidade;

-- Só recria a view se ela ainda tiver a coluna: refazer perderia os GRANTs.
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM information_schema.columns
               WHERE table_schema = 'public' AND table_name = 'vw_sorteio' AND column_name = 'limite_palpite') THEN
        DROP VIEW public.vw_sorteio;
        CREATE VIEW public.vw_sorteio AS
         SELECT mov_sorteio.sorteio_id,
            mov_sorteio.extracao_id,
            cad_extracao.descricao_mobile,
            mov_sorteio.sorteio_numero,
            mov_sorteio.data_sorteio,
            mov_sorteio.hora_sorteio,
            mov_sorteio.situacao,
            mov_sorteio.numeros_sorteados,
            cad_extracao.descricao,
            cad_extracao.premiacao_maxima,
            cad_extracao.ativo AS ativo_extracao,
            cad_extracao.filtro_banca
           FROM public.mov_sorteio
             JOIN public.cad_extracao ON cad_extracao.extracao_id = mov_sorteio.extracao_id;
    END IF;
END $$;

ALTER TABLE public.cad_extracao DROP COLUMN IF EXISTS limite_palpite;
ALTER TABLE public.cad_coletor DROP COLUMN IF EXISTS outras_areas;
ALTER TABLE public.cfg_parametros DROP COLUMN IF EXISTS limite_extracao;

COMMIT;
