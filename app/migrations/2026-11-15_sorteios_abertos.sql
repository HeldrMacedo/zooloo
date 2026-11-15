-- Venda antecipada: cada extração ativa (não instantânea) mantém sempre 7 sorteios abertos,
-- gerados só nos dias da semana configurados, com hora_sorteio = hora_limite da extração.
-- Design: docs/design-docs/2026-11-15-sorteios-futuros-calendario.md
--
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-11-15_sorteios_abertos.sql

BEGIN;

-- 1. Não pode haver dois sorteios abertos da mesma extração na mesma data.
DO $$
DECLARE
    v_duplicados text;
BEGIN
    SELECT string_agg(extracao_id || '/' || data_sorteio, ', ')
      FROM (SELECT extracao_id, data_sorteio
              FROM mov_sorteio
             WHERE situacao = 'A'
             GROUP BY extracao_id, data_sorteio
            HAVING count(*) > 1) d
      INTO v_duplicados;

    IF v_duplicados IS NOT NULL THEN
        RAISE EXCEPTION 'Sorteios abertos duplicados (extracao_id/data): %', v_duplicados;
    END IF;
END $$;

CREATE UNIQUE INDEX IF NOT EXISTS uq_mov_sorteio_aberto_extracao_data
    ON mov_sorteio (extracao_id, data_sorteio)
 WHERE situacao = 'A';

-- 2. Completa os sorteios abertos da extração até 7. Devolve quantos criou.
CREATE OR REPLACE FUNCTION public.func_mantem_sorteios_abertos(p_extracao_id integer)
 RETURNS integer
 LANGUAGE plpgsql
AS $function$
DECLARE
    c_qtde_abertos CONSTANT integer := 7;
    c_max_voltas   CONSTANT integer := 14;

    v_ext      cad_extracao%ROWTYPE;
    v_dias     char(1)[];
    v_hoje     date := (now() AT TIME ZONE 'America/Sao_Paulo')::date;
    v_agora    time := (now() AT TIME ZONE 'America/Sao_Paulo')::time;
    v_abertos  integer;
    v_numero   integer;
    v_data     date;
    v_voltas   integer;
    v_criados  integer := 0;
BEGIN
    -- serializa geração concorrente da mesma extração (ex.: dois resultados lançados juntos)
    SELECT * FROM cad_extracao WHERE extracao_id = p_extracao_id FOR UPDATE INTO v_ext;

    IF NOT FOUND OR v_ext.ativo IS DISTINCT FROM 'S' OR v_ext.extracao_instantanea = 'S' THEN
        RETURN 0;
    END IF;

    v_dias := array[v_ext.domingo, v_ext.segunda, v_ext.terca, v_ext.quarta,
                    v_ext.quinta, v_ext.sexta, v_ext.sabado];
    IF NOT ('S' = ANY (v_dias)) THEN
        RETURN 0;
    END IF;

    SELECT count(*) FILTER (WHERE situacao = 'A'),
           GREATEST(COALESCE(v_ext.ultimo_sorteio_numero, 0), COALESCE(max(sorteio_numero), 0)),
           GREATEST(max(data_sorteio) + 1, v_ext.dia_sorteio_inicial, v_hoje)
      FROM mov_sorteio
     WHERE extracao_id = p_extracao_id
      INTO v_abertos, v_numero, v_data;

    WHILE v_abertos < c_qtde_abertos LOOP
        v_voltas := 0;
        WHILE v_dias[extract(dow FROM v_data)::integer + 1] <> 'S'
              OR (v_data = v_hoje AND v_ext.hora_limite <= v_agora) LOOP
            v_data := v_data + 1;
            v_voltas := v_voltas + 1;
            IF v_voltas > c_max_voltas THEN
                EXIT;
            END IF;
        END LOOP;
        EXIT WHEN v_voltas > c_max_voltas;

        v_numero := v_numero + 1;
        INSERT INTO mov_sorteio (extracao_id, data_sorteio, hora_sorteio, sorteio_numero, situacao, numeros_sorteados)
             VALUES (p_extracao_id, v_data, v_ext.hora_limite, v_numero, 'A', '');

        v_abertos := v_abertos + 1;
        v_criados := v_criados + 1;
        v_data := v_data + 1;
    END LOOP;

    IF v_criados > 0 THEN
        UPDATE cad_extracao SET ultimo_sorteio_numero = v_numero WHERE extracao_id = p_extracao_id;
    END IF;

    RETURN v_criados;
END;
$function$;

-- 3. Cadastro da extração: cria os 7 ao nascer/ativar; reage a mudança de dias e de hora limite.
--    Não reage a mudança só de ultimo_sorteio_numero (evita recursão com a função acima).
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
        -- remove sorteios futuros sem aposta que caíam num dia desmarcado
        DELETE FROM mov_sorteio ms
         WHERE ms.extracao_id = new.extracao_id
           AND ms.situacao = 'A'
           AND ms.data_sorteio >= v_hoje
           AND v_dias_old[extract(dow FROM ms.data_sorteio)::integer + 1] = 'S'
           AND v_dias_new[extract(dow FROM ms.data_sorteio)::integer + 1] = 'N'
           AND NOT EXISTS (SELECT 1 FROM mov_jb_sorteio js WHERE js.sorteio_id = ms.sorteio_id)
           AND NOT EXISTS (SELECT 1 FROM mov_bilhetinho_sorteio bs WHERE bs.sorteio_id = ms.sorteio_id);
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

-- 4. Encerrou um sorteio (resultado lançado): repõe para manter 7 abertos.
CREATE OR REPLACE FUNCTION public.func_trg_mv_sorteio_cria_novo_sorteio_aberto()
 RETURNS trigger
 LANGUAGE plpgsql
AS $function$
BEGIN
    IF TG_OP = 'UPDATE' AND old.situacao = 'A' AND new.situacao = 'F' THEN
        PERFORM func_mantem_sorteios_abertos(new.extracao_id);
    END IF;

    IF TG_OP = 'DELETE' THEN
        RETURN old;
    END IF;
    RETURN new;
END;
$function$;

-- 5. Completa as extrações que já existem.
SELECT extracao_id, func_mantem_sorteios_abertos(extracao_id) AS criados
  FROM cad_extracao
 WHERE ativo = 'S' AND extracao_instantanea = 'N'
 ORDER BY extracao_id;

COMMIT;
