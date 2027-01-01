-- Tirar um dia da semana da extração apagava o sorteio futuro sem aposta e, com ele, os palpites do site (dívida S43 do site-zooloo).
-- Agora o palpite segura o sorteio, como a aposta já segurava. Para mudar o dia, o painel usa Vendas por Sorteio, Alterar Data: o
-- sorteio é o mesmo, e as apostas e os palpites vão com ele. Só a condição do DELETE muda em relação a 2026-11-15_sorteios_abertos.sql.
--
-- Rodar depois de 2027-01-02_site_comunidade.sql, que cria site.palpite. Idempotente.

BEGIN;

CREATE OR REPLACE FUNCTION public.func_trg_cad_extracao_criar_sorteio()
 RETURNS trigger
 LANGUAGE plpgsql
AS $function$
DECLARE
    v_hoje        date := (now() AT TIME ZONE 'America/Sao_Paulo')::date;
    v_dias_old    char(1)[];
    v_dias_new    char(1)[];
    v_mudou_dias  boolean := false;
    v_mudou_hora  boolean := false;
BEGIN
    IF new.extracao_instantanea = 'S' THEN
        RETURN new;
    END IF;

    v_dias_new := array[new.domingo, new.segunda, new.terca, new.quarta, new.quinta, new.sexta, new.sabado];

    IF TG_OP = 'UPDATE' THEN
        v_dias_old := array[old.domingo, old.segunda, old.terca, old.quarta, old.quinta, old.sexta, old.sabado];
        v_mudou_dias := v_dias_old IS DISTINCT FROM v_dias_new;
        v_mudou_hora := old.hora_limite IS DISTINCT FROM new.hora_limite;

        IF NOT (v_mudou_dias OR v_mudou_hora OR (old.ativo IS DISTINCT FROM 'S' AND new.ativo = 'S')) THEN
            RETURN new;
        END IF;
    END IF;

    IF new.ativo IS DISTINCT FROM 'S' THEN
        RETURN new;
    END IF;

    IF v_mudou_dias THEN
        -- remove sorteios futuros sem aposta nem palpite do site que caíam num dia desmarcado
        DELETE FROM mov_sorteio ms
         WHERE ms.extracao_id = new.extracao_id
           AND ms.situacao = 'A'
           AND ms.data_sorteio >= v_hoje
           AND v_dias_old[extract(dow FROM ms.data_sorteio)::integer + 1] = 'S'
           AND v_dias_new[extract(dow FROM ms.data_sorteio)::integer + 1] = 'N'
           AND NOT EXISTS (SELECT 1 FROM mov_jb_sorteio js WHERE js.sorteio_id = ms.sorteio_id)
           AND NOT EXISTS (SELECT 1 FROM mov_bilhetinho_sorteio bs WHERE bs.sorteio_id = ms.sorteio_id)
           AND NOT EXISTS (SELECT 1 FROM site.palpite p WHERE p.sorteio_id = ms.sorteio_id AND p.excluido_em IS NULL);
    END IF;

    IF v_mudou_hora THEN
        UPDATE mov_sorteio
           SET hora_sorteio = new.hora_limite
         WHERE extracao_id = new.extracao_id
           AND situacao = 'A'
           AND data_sorteio >= v_hoje;
    END IF;

    PERFORM func_mantem_sorteios_abertos(new.extracao_id);
    RETURN new;
END;
$function$;

COMMIT;
