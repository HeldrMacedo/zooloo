-- DEF-005 (homologação R1): previsao_premio passa a considerar o palpite cotado (cfg_palpite_cotado). Antes, a
-- milhar cotada a 50% mostrava a previsão cheia e pagava a metade.
-- Vale o maior prêmio possível entre os palpites do item. Nos jogos compostos, a soma dos componentes do mesmo
-- palpite (MC 1234 = milhar 1234 + centena 234). Centena repetida (1234 e 5234) conta as duas linhas, como a apuração. Roda antes do sorteio do instantâneo, que usa a previsão na trava.
-- Só alcança venda nova; o prêmio pago não muda.
-- Plano: docs/exec-plans/active/2026-12-27-homologacao-campo-zooloo-app.md
--
-- O corpo atual vem do banco (pg_get_functiondef) e recebe uma troca de texto conferida.
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-27_previsao_palpite_cotado.sql

DO $migracao$
DECLARE
    v_def    text := replace(pg_get_functiondef('public.func_trg_mv_jb_sorteio_atualiza_palpites'::regproc), E'\r', '');
    v_ancora text := 'MOV_JB_SORT_PALPITE.modalidade_id = cfg_palpite_cotado.modalidade_id ;';
    v_novo   text := $novo$

    -- previsão do item com palpite cotado: o maior prêmio de um palpite, somando os componentes dele
    if found then
       update mov_jb_sorteio
          set previsao_premio = (
            with linhas as (
               select modalidade_id, palpite, length(palpite) as tamanho, sum(premio_colocacao_01) as premio
                 from mov_jb_sort_palpite where jb_sorteio_id = new.jb_sorteio_id
                group by modalidade_id, palpite
            )
            select max(soma) from (
               select sum(c.premio) as soma
                 from linhas p
                cross join (select distinct tamanho from linhas) t
                 join linhas c on c.tamanho = t.tamanho and c.palpite = right(p.palpite, t.tamanho)
                group by p.modalidade_id, p.palpite
            ) somas)
        where jb_sorteio_id = new.jb_sorteio_id;
    end if;
$novo$;
BEGIN
    IF position('previsão do item com palpite cotado' in v_def) > 0 THEN
        RETURN;
    END IF;
    IF array_length(string_to_array(v_def, v_ancora), 1) IS DISTINCT FROM 2 THEN
        RAISE EXCEPTION 'func_trg_mv_jb_sorteio_atualiza_palpites: aplicação do palpite cotado não encontrada uma única vez';
    END IF;
    EXECUTE replace(v_def, v_ancora, v_ancora || v_novo);
END $migracao$;
