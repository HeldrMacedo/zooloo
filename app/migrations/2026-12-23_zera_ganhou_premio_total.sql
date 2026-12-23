-- B58: ao reapurar um sorteio, as três funções de apuração voltavam ganhou_colocacao_01..10 para 'N',
-- mas deixavam em mov_jb_sort_palpite.ganhou_premio_total o prêmio de quem deixou de ganhar.
-- Zera o total no mesmo UPDATE. O resto da apuração não muda.
-- Plano: docs/exec-plans/completed/2026-12-22-dt-resultados.md
--
-- O corpo atual vem do banco (pg_get_functiondef) e recebe uma troca de texto conferida.
-- Não corrige linhas antigas: o valor é acertado na próxima apuração do sorteio.
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-23_zera_ganhou_premio_total.sql

DO $$
DECLARE
    v_ancora constant text := $x$GANHOU_COLOCACAO_09 = 'N', GANHOU_COLOCACAO_10 = 'N'$x$;
    v_troca  constant text := v_ancora || ', GANHOU_PREMIO_TOTAL = 0';
    v_funcao text;
    v_def    text;
BEGIN
    FOREACH v_funcao IN ARRAY ARRAY['func_trg_mv_sorteio_regular', 'func_trg_mv_sorteio_qui_sen', 'func_trg_mv_sorteio_lotinha'] LOOP
        v_def := pg_get_functiondef(('public.' || v_funcao)::regproc);
        CONTINUE WHEN position(v_troca in v_def) > 0;
        IF array_length(string_to_array(v_def, v_ancora), 1) IS DISTINCT FROM 2 THEN
            RAISE EXCEPTION '%: UPDATE que zera as colocações não encontrado uma única vez', v_funcao;
        END IF;
        EXECUTE replace(v_def, v_ancora, v_troca);
    END LOOP;
END $$;
