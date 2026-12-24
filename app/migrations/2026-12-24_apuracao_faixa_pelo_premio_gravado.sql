-- B29: na Quininha e na Seninha, a 2ª e a 3ª faixa passam a valer pelo prêmio gravado na venda
-- (mov_jb_sort_palpite.premio_colocacao_02/03), não pelo multiplicador vigente em cad_modalidade.
-- Editar a faixa só alcança venda nova, inclusive na correção de resultado. O valor pago não muda.
-- Plano: docs/exec-plans/completed/2026-12-22-dt-cartelas.md
--
-- O corpo atual vem do banco (pg_get_functiondef) e recebe duas trocas de texto conferidas.
-- Apostas em aberto já têm o prêmio gravado: não há dado a converter.
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-24_apuracao_faixa_pelo_premio_gravado.sql

DO $$
DECLARE
    v_def    text := pg_get_functiondef('public.func_trg_mv_sorteio_qui_sen'::regproc);
    v_faixa  text;
    v_ancora text;
    v_troca  text;
BEGIN
    FOREACH v_faixa IN ARRAY ARRAY['02', '03'] LOOP
        v_ancora := 'cmod.multiplicador_colocacao_' || v_faixa || ' > 0';
        v_troca  := 'mov_jb_sort_palpite.premio_colocacao_' || v_faixa || ' > 0';
        CONTINUE WHEN position(v_troca in v_def) > 0 AND position(v_ancora in v_def) = 0;
        IF array_length(string_to_array(v_def, v_ancora), 1) IS DISTINCT FROM 2 THEN
            RAISE EXCEPTION 'func_trg_mv_sorteio_qui_sen: condição da faixa % não encontrada uma única vez', v_faixa;
        END IF;
        v_def := replace(v_def, v_ancora, v_troca);
    END LOOP;
    EXECUTE v_def;
END $$;
