-- B81: a apuração regular só confere terno e duque de dezena (TD3*, DD3*) quando há aposta
-- dessas modalidades no sorteio. Sem aposta, os dois UPDATEs não atualizam linha nenhuma, mas
-- com o planejador estimando 1 linha o do terno levava segundos, dez vezes por apuração.
-- O corpo atual vem do banco (pg_get_functiondef) e recebe uma troca de texto conferida.
BEGIN;

DO $$
DECLARE
    v_def    text;
    v_ini    integer;
    v_fim    integer;
    v_guarda text := $g$IF EXISTS (SELECT 1 FROM mov_jb_sort_palpite p
                     JOIN cad_modalidade m ON m.modalidade_id = p.modalidade_id
                     JOIN int_jogo j ON j.jogo_id = m.jogo_id
                    WHERE p.sorteio_id = new.sorteio_id
                      AND trim(j.abreviacao) IN ('TD3Li','TD3L','TD3La','DD3Li','DD3L','DD3La')) THEN
        $g$;
BEGIN
    v_def := pg_get_functiondef('public.func_trg_mv_sorteio_regular'::regproc);
    -- Já aplicada só se a guarda inteira está junto do laço (ignora espaços e CRLF).
    IF position(regexp_replace(v_guarda || 'FOR i IN 1..10 LOOP', '\s', '', 'g')
                in regexp_replace(v_def, '\s', '', 'g')) > 0 THEN
        RETURN;
    END IF;
    IF position($x$IN ('TD3Li'$x$ in v_def) > 0 THEN
        RAISE EXCEPTION 'func_trg_mv_sorteio_regular: guarda de terno e duque diferente da esperada';
    END IF;

    -- O segundo "FOR i IN 1..10" (depois do TG1/10) é o bloco de terno e duque.
    v_ini := position($x$= 'TG1/10'$x$ in v_def);
    IF v_ini = 0 THEN
        RAISE EXCEPTION 'func_trg_mv_sorteio_regular: bloco TG1/10 não encontrado';
    END IF;
    v_ini := v_ini + position('FOR i IN 1..10 LOOP' in substr(v_def, v_ini)) - 1;
    v_fim := v_ini + position('END LOOP;' in substr(v_def, v_ini)) - 1 + length('END LOOP;');
    IF position('TD3Li' in substr(v_def, v_ini, v_fim - v_ini)) = 0
       OR position('DD3La' in substr(v_def, v_ini, v_fim - v_ini)) = 0 THEN
        RAISE EXCEPTION 'func_trg_mv_sorteio_regular: laço de terno e duque não encontrado';
    END IF;

    EXECUTE substr(v_def, 1, v_ini - 1) || v_guarda || substr(v_def, v_ini, v_fim - v_ini)
            || E'\n        END IF;' || substr(v_def, v_fim);
END $$;

COMMIT;
