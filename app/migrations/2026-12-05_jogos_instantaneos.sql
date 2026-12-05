-- Jogos instantâneos: Milhar (MINST, do allsystem), Centena (CINST), Dezena (DINST) e Grupo
-- (GINST). As triggers da MINST (mudanca_05_milhar_instantanea) passam a valer para os quatro.
--
-- Igual ao legado: um sorteio fechado ('F') por item vendido, na extração instantânea; apuração normal do JB (M/C/D/G); trava da banca refaz o sorteio enquanto a soma
-- de prêmios do dia passar do "máximo de prêmios diários" ou a previsão do item passar do "máximo
-- de prêmio por poule" (limite nulo = 0 = nunca paga).
--
-- Muda em relação ao legado (só o que evita erro ou vem da tela nova):
--   * data e hora do sorteio em America/Sao_Paulo (o banco roda em UTC);
--   * lock transacional: duas vendas simultâneas não furam a soma do dia;
--   * teto de 100 tentativas (o laço do legado podia não terminar; cada tentativa apura o
--     sorteio inteiro, ~0,1 s): erro e a venda não grava;
--   * sorteio_numero = jb_sorteio_id (o legado usava jb_id e quebrava a unique
--     (extracao_id, sorteio_numero) com dois itens no mesmo bilhete);
--   * quantidade de milhares sorteadas = cad_modalidade.qtd_premios (o legado sorteava 10);
--   * milhares de 0000 a 9999 (o legado sorteava de 0001 a 9999; decisão do usuário em 2026-12-05);
--   * mov_jb.sorteios_ids vira text: cada item instantâneo tem o próprio sorteio e o varchar(100)
--     estourava com uns 15 itens;
--   * a extração instantânea não nasce mais com a modalidade: é marcada no cadastro de extração
--     (toggle) e só pode existir uma (índice único parcial);
--   * os quatro jogos viram o tipo de jogo 5 ("Mod. Instantânea"); a extração fica em 1.
--
-- Plano: docs/exec-plans/completed/2026-12-03-milhar-instantanea.md
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- docker exec -i applications_db psql -U postgres -d teste -v ON_ERROR_STOP=1 < app/migrations/2026-12-05_jogos_instantaneos.sql

BEGIN;

-- 1. Jogos novos (ids fixos 38, 39, 40) -------------------------------------------------------
DO $$
DECLARE
    r record;
BEGIN
    FOR r IN SELECT * FROM (VALUES
        (38, 'CINST', 'CENTENA INSTANTANEA', 'CENTENA', 3),
        (39, 'DINST', 'DEZENA INSTANTANEA',  'DEZENA',  2),
        (40, 'GINST', 'GRUPO INSTANTANEO',   'GRUPO',   2)) v(id, sigla, descricao, grupo, tamanho)
    LOOP
        IF EXISTS (SELECT 1 FROM int_jogo WHERE jogo_id = r.id AND trim(abreviacao) <> r.sigla) THEN
            RAISE EXCEPTION 'int_jogo % já é usado por outro jogo', r.id;
        END IF;
        INSERT INTO int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max,
                              ativo, qtd_colocacao_premio, informar_valores_modalidade, habilitar_edicao_regular)
        SELECT r.id, 5, r.grupo, r.descricao, r.sigla, r.tamanho,
               'S', j.qtd_colocacao_premio, 'S', j.habilitar_edicao_regular
          FROM int_jogo j WHERE j.jogo_id = 22
        ON CONFLICT (jogo_id) DO NOTHING;
    END LOOP;
    PERFORM setval('int_jogo_jogo_id_seq', (SELECT max(jogo_id) FROM int_jogo));
END $$;

-- Tipo de jogo próprio, "Mod. Instantânea" (5). O multiplicador é o prêmio: o painel não pode
-- desabilitá-lo.
UPDATE int_jogo SET filtro_banca = 5, informar_valores_modalidade = 'S'
 WHERE jogo_id IN (22, 38, 39, 40) AND (filtro_banca <> 5 OR informar_valores_modalidade <> 'S');

-- 2. Modalidade: quantidade de prêmios e de palpites por item --------------------------------
ALTER TABLE cad_modalidade ADD COLUMN IF NOT EXISTS qtd_premios smallint NOT NULL DEFAULT 5;
ALTER TABLE cad_modalidade ADD COLUMN IF NOT EXISTS qtd_max_palpites smallint;
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ck_modalidade_qtd_premios') THEN
        ALTER TABLE cad_modalidade ADD CONSTRAINT ck_modalidade_qtd_premios CHECK (qtd_premios BETWEEN 1 AND 10);
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ck_modalidade_qtd_max_palpites') THEN
        ALTER TABLE cad_modalidade ADD CONSTRAINT ck_modalidade_qtd_max_palpites CHECK (qtd_max_palpites IS NULL OR qtd_max_palpites >= 1);
    END IF;
END $$;
COMMENT ON COLUMN cad_modalidade.qtd_premios IS 'Jogos instantâneos: milhares sorteadas por item (1 a 10); limita a colocação.';
COMMENT ON COLUMN cad_modalidade.qtd_max_palpites IS 'Jogos instantâneos: máximo de palpites por item; nulo = sem limite.';

-- Um sorteio por item instantâneo: a lista de sorteios do bilhete não cabe em varchar(100).
DO $$
BEGIN
    IF (SELECT data_type FROM information_schema.columns
         WHERE table_schema = 'public' AND table_name = 'mov_jb' AND column_name = 'sorteios_ids') <> 'text' THEN
        ALTER TABLE mov_jb ALTER COLUMN sorteios_ids TYPE text;
    END IF;
END $$;

-- 3. Extração instantânea: marcada no cadastro, só uma ------------------------------------------
DROP TRIGGER IF EXISTS trg_cad_modalidade_mist ON cad_modalidade;
DROP FUNCTION IF EXISTS public.func_trg_cad_modalidade_mist();
DO $$
BEGIN
    IF (SELECT count(*) FROM cad_extracao WHERE extracao_instantanea = 'S') > 1 THEN
        RAISE EXCEPTION 'Há mais de uma extração instantânea (cad_extracao.extracao_instantanea = ''S''). Deixe só uma antes de rodar esta migration.';
    END IF;
END $$;
CREATE UNIQUE INDEX IF NOT EXISTS uq_cad_extracao_instantanea
    ON cad_extracao (extracao_instantanea) WHERE extracao_instantanea = 'S';

-- 4. Funções ----------------------------------------------------------------------------------
CREATE OR REPLACE FUNCTION public.func_jogo_instantaneo(sigla text)
 RETURNS boolean
 LANGUAGE sql
 IMMUTABLE
AS $function$
    SELECT coalesce(trim(sigla) IN ('MINST', 'CINST', 'DINST', 'GINST'), false)
$function$;

-- BEFORE INSERT em mov_jb_sorteio: o item instantâneo ganha o próprio sorteio, já fechado.
CREATE OR REPLACE FUNCTION public.func_trg_mov_jb_sorteio_instantaneo()
 RETURNS trigger
 LANGUAGE plpgsql
AS $function$
DECLARE
    v_extracao_id integer;
    v_sorteio_id  integer;
    v_agora       timestamp := now() AT TIME ZONE 'America/Sao_Paulo';
BEGIN
    IF TG_OP = 'INSERT' AND EXISTS (
        SELECT 1 FROM cad_modalidade m JOIN int_jogo j ON j.jogo_id = m.jogo_id
         WHERE m.modalidade_id = new.modalidade_id AND func_jogo_instantaneo(j.abreviacao)) THEN

        SELECT min(extracao_id) FROM cad_extracao WHERE extracao_instantanea = 'S' INTO v_extracao_id;
        IF v_extracao_id IS NULL THEN
            RAISE EXCEPTION 'Jogos instantâneos não estão configurados: cadastre a extração instantânea.';
        END IF;

        INSERT INTO public.mov_sorteio
            (extracao_id, sorteio_numero, data_sorteio, hora_sorteio, situacao, numeros_sorteados)
        VALUES (v_extracao_id, new.jb_sorteio_id, v_agora::date, v_agora::time, 'F', '')
        RETURNING sorteio_id INTO v_sorteio_id;

        UPDATE public.mov_jb SET sorteios_ids = v_sorteio_id::text WHERE jb_id = new.jb_id;
        new.sorteio_id = v_sorteio_id;
    END IF;
    RETURN new;
END;
$function$;

-- Nome herdado do legado (a trigger de palpites chama por ele); sorteia para os quatro jogos.
CREATE OR REPLACE FUNCTION public.func_sorteio_milhar_instanaea(varjbsortid integer)
 RETURNS character varying
 LANGUAGE plpgsql
AS $function$
DECLARE
    v_sorteio_id   integer;
    v_jogo_id      integer;
    v_premios      integer;
    v_limite_dia   numeric;
    v_limite_col   numeric;
    v_previsao     numeric;
    v_hoje         date := (now() AT TIME ZONE 'America/Sao_Paulo')::date;
    v_soma_ini     numeric;
    v_soma         numeric;
    v_numeros      varchar;
    v_ganhador     varchar := '';
    v_tentativas   integer := 0;
BEGIN
    SELECT mjs.sorteio_id, cm.jogo_id, least(cm.qtd_premios, coalesce(e.premiacao_maxima, 10), 10),
           coalesce(cm.limite_min_sorteio_diario, 0),
           coalesce(cm.limite_min_sorteio_colocacao_diario, 0), coalesce(mjs.previsao_premio, 0)
      FROM mov_jb_sorteio mjs
      JOIN cad_modalidade cm ON cm.modalidade_id = mjs.modalidade_id
      JOIN int_jogo ij ON ij.jogo_id = cm.jogo_id AND func_jogo_instantaneo(ij.abreviacao)
      JOIN mov_sorteio ms ON ms.sorteio_id = mjs.sorteio_id
      JOIN cad_extracao e ON e.extracao_id = ms.extracao_id
     WHERE mjs.jb_sorteio_id = varjbsortid
      INTO v_sorteio_id, v_jogo_id, v_premios, v_limite_dia, v_limite_col, v_previsao;

    IF v_sorteio_id IS NULL THEN
        RETURN v_ganhador;
    END IF;

    -- Uma venda instantânea por vez: a soma de prêmios do dia é a trava da banca.
    PERFORM pg_advisory_xact_lock(hashtext('func_sorteio_milhar_instanaea'));

    -- Soma do dia do mesmo jogo (no legado: todas as MINST do dia).
    SELECT coalesce(sum(mjs.sorteado_valor), 0)
      FROM mov_jb_sorteio mjs
      JOIN cad_modalidade cm ON cm.modalidade_id = mjs.modalidade_id AND cm.jogo_id = v_jogo_id
      JOIN mov_sorteio ms ON ms.sorteio_id = mjs.sorteio_id
     WHERE ms.data_sorteio = v_hoje
      INTO v_soma_ini;

    LOOP
        v_tentativas := v_tentativas + 1;
        IF v_tentativas > 100 THEN
            RAISE EXCEPTION 'Jogo instantâneo: não foi possível sortear dentro do limite da banca.';
        END IF;

        -- Milhares de 0000 a 9999 (o legado ia de 0001 a 9999).
        SELECT string_agg(lpad(floor(random() * 10000)::int::text, 4, '0'), ',')
          FROM generate_series(1, v_premios) INTO v_numeros;
        -- Dispara func_trg_mv_sorteio_regular, que apura as vendas deste sorteio.
        UPDATE mov_sorteio SET numeros_sorteados = v_numeros WHERE sorteio_id = v_sorteio_id;

        SELECT coalesce(sum(mjs.sorteado_valor), 0)
          FROM mov_jb_sorteio mjs
          JOIN cad_modalidade cm ON cm.modalidade_id = mjs.modalidade_id AND cm.jogo_id = v_jogo_id
          JOIN mov_sorteio ms ON ms.sorteio_id = mjs.sorteio_id
         WHERE ms.data_sorteio = v_hoje
          INTO v_soma;

        -- Trava do legado: prêmio novo só se a soma do dia e a previsão do item cabem nos limites.
        IF v_soma <> v_soma_ini AND (v_soma > v_limite_dia OR v_previsao > v_limite_col) THEN
            -- Zera os números: a apuração volta o item para não sorteado.
            UPDATE mov_sorteio SET numeros_sorteados = '' WHERE sorteio_id = v_sorteio_id;
        ELSE
            SELECT sorteado FROM mov_jb_sorteio WHERE jb_sorteio_id = varjbsortid INTO v_ganhador;
            RETURN v_ganhador;
        END IF;
    END LOOP;
END;
$function$;

-- 5. Triggers grandes: só as linhas dos jogos instantâneos -----------------------------------
-- O corpo atual vem do banco (pg_get_functiondef) e recebe uma troca de texto conferida.
DO $$
DECLARE
    v_def text;
    v_novo text;
BEGIN
    -- Palpites: o sorteio instantâneo vale para os quatro jogos (ramo genérico de palpites).
    v_def := pg_get_functiondef('public.func_trg_mv_jb_sorteio_atualiza_palpites'::regproc);
    IF position('func_jogo_instantaneo' in v_def) = 0 THEN
        v_novo := replace(v_def, $x$if (jogo_abrev = 'MINST') then$x$,
                                 $x$if (public.func_jogo_instantaneo(jogo_abrev)) then$x$);
        IF v_novo = v_def THEN
            RAISE EXCEPTION 'func_trg_mv_jb_sorteio_atualiza_palpites: ramo MINST não encontrado';
        END IF;
        EXECUTE v_novo;
    END IF;

    -- Apuração do JB: Centena, Dezena e Grupo instantâneos conferem como C, D e G.
    v_def := pg_get_functiondef('public.func_trg_mv_sorteio_regular'::regproc);
    IF position('CINST' in v_def) = 0 THEN
        v_novo := replace(v_def,
            $x$or (trim(ijog.abreviacao) = 'MINST' and nsorteado.elem = mov_jb_sort_palpite.palpite::text)$x$,
            $x$or (trim(ijog.abreviacao) = 'MINST' and nsorteado.elem = mov_jb_sort_palpite.palpite::text)
                   or (trim(ijog.abreviacao) = 'CINST' and substring(nsorteado.elem from 2 FOR 3) = mov_jb_sort_palpite.palpite::text)
                   or (trim(ijog.abreviacao) = 'DINST' and substring(nsorteado.elem from 3 FOR 2) = mov_jb_sort_palpite.palpite::text)
                   or (trim(ijog.abreviacao) = 'GINST' and nsorteado.grupo::text = mov_jb_sort_palpite.palpite::text)$x$);
        IF v_novo = v_def THEN
            RAISE EXCEPTION 'func_trg_mv_sorteio_regular: linha MINST não encontrada';
        END IF;
        EXECUTE v_novo;
    END IF;
END $$;

COMMIT;
