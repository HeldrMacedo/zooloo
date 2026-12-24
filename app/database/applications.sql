-- =============================================================================
-- Zooloo: banco "applications" (schema completo + dados mínimos)
--
-- Gerado com pg_dump do banco de desenvolvimento em 2026-12-07. Depois dele,
-- aplicar as migrations de app/migrations/ (idempotentes) na ordem do nome.
--
-- Dados incluídos:
--   * framework Adianti: system_program, system_group, system_group_program,
--     usuário admin (id 1, grupos Master e Template - Users)
--   * referência do sistema: int_jogo, int_grupo, int_calculo_sorteio,
--     mov_caixa_operacao, cfg_parametros (linha única)
--   * extrações e modalidades da Quininha, Seninha e Lotinha
-- Vazios: áreas, gerentes, vendedores, terminais, demais extrações e
-- modalidades, configurações por área, movimento, logs.
--
-- Uso (banco vazio):
--   createdb -U postgres applications
--   psql -U postgres -d applications -v ON_ERROR_STOP=1 -f applications.sql
--   for f in app/migrations/*.sql; do
--     psql -U postgres -d applications -v ON_ERROR_STOP=1 -f "$f" || break; done
-- =============================================================================

--
-- PostgreSQL database dump
--

\restrict V0hwasfXn5MG9XyEti0x9hD60623DcPhe2N6y7kgcvHYk3cUbuorAFNhgbhSj1G

-- Dumped from database version 15.20 (Debian 15.20-1.pgdg13+1)
-- Dumped by pg_dump version 15.20 (Debian 15.20-1.pgdg13+1)

SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SELECT pg_catalog.set_config('search_path', '', false);
SET check_function_bodies = false;
SET xmloption = content;
SET client_min_messages = warning;
SET row_security = off;

--
-- Name: public; Type: SCHEMA; Schema: -; Owner: -
--

-- *not* creating schema, since initdb creates it


--
-- Name: extraidigitosdireitaarray(text, integer); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.extraidigitosdireitaarray(entrada text, n integer) RETURNS text
    LANGUAGE plpgsql
    AS $$
declare
    saida text;
BEGIN
   select string_agg(right(x, n), ',') into saida from unnest(string_to_array(replace(entrada, ' ', ''), ',')) x ;  
   RETURN saida;
END;
$$;


--
-- Name: func_jogo_instantaneo(text); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_jogo_instantaneo(sigla text) RETURNS boolean
    LANGUAGE sql IMMUTABLE
    AS $$
    SELECT coalesce(trim(sigla) IN ('MINST', 'CINST', 'DINST', 'GINST'), false)
$$;


--
-- Name: func_mantem_sorteios_abertos(integer); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_mantem_sorteios_abertos(p_extracao_id integer) RETURNS integer
    LANGUAGE plpgsql
    AS $$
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
$$;


--
-- Name: func_sorteio_milhar_instanaea(integer); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_sorteio_milhar_instanaea(varjbsortid integer) RETURNS character varying
    LANGUAGE plpgsql
    AS $$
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
$$;


--
-- Name: func_trg_ai1_mov_caixa_lancamentos(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_ai1_mov_caixa_lancamentos() RETURNS trigger
    LANGUAGE plpgsql
    AS $$ 
declare 
 ENT      Numeric(15,2); 
 SAI      Numeric(15,2); 
 CODCX    Integer; 
 ULTCX    Integer; 
 SALDOANT Numeric(15,2); 
begin 
  ENT = 0; 
  SAI = 0; 
/* Computo os valores de entrada e de saida */ 
  if(new.TIPO_DC = 'C')then /* se for CREDITO */ 
    ENT = new.VALOR; 
  else 
    SAI = new.VALOR; 
  end if; 
  /* Pego o Codigo do caixa se existir */ 
  select c.caixa_id 
  from MOV_CAIXA c 
  where c.DATA  = new.DATA 
    and c.VENDEDOR_ID = new.VENDEDOR_ID 
  into CODCX; 
   
  /* Se nao encontrou nehuma linha nesse caixa desse sorteio e cliente, adiciona-a */ 
  if (CODCX is null) then 
   
    /* pega o ultimo caixa desse vendedor */ 
    select coalesce(max(c.caixa_id), 0) 
    from MOV_CAIXA c 
    where c.VENDEDOR_ID = new.VENDEDOR_ID 
      and c.DATA = new.DATA 
    into ULTCX; 
   
    /* Pega o saldo anterior */ 
    select c.SALDO 
    from MOV_CAIXA c 
    where c.caixa_id = ULTCX 
    into SALDOANT; 
   
    /* Se nao encontrou ultimo saldo, retorna ZERO */ 
    SALDOANT = coalesce(SALDOANT, 0); 
   
    /* realiza a insercao do novo registro em CXDIARIO */ 
    insert into MOV_CAIXA 
      (DATA, VENDEDOR_ID, ANTERIOR, ENTRADA, SAIDA, FECHADO) 
    values 
      (new.data, new.VENDEDOR_ID, SALDOANT, Abs(ENT), Abs(SAI), 'N'); 
   
  else /* Se encontrou a linha nesse cliente e sorteio, altera-a */ 
    
      update MOV_CAIXA 
        set ENTRADA = ENTRADA + ENT, 
            SAIDA   = SAIDA   + SAI 
      where (caixa_id = CODCX); 
     
   end if; 
   
  return new; 
end; 
$$;


--
-- Name: func_trg_bilhetinho_bilhete(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_bilhetinho_bilhete() RETURNS trigger
    LANGUAGE plpgsql
    AS $$ 
DECLARE  
  
  qtdCentena integer; 
  posCentena integer; 
  strCentena char(3); 
  valPremio_01 numeric(15,2); 
  valPremio_02 numeric(15,2); 
  valPremio_03 numeric(15,2); 
  valPremio_04 numeric(15,2); 
  valPremio_05 numeric(15,2); 
begin 
  /* Atualizar tabela MOV_BILHETINHO_SORT_PALPITE */ 
  qtdCentena := 1; 
  posCentena := 1; 
  while (qtdCentena <= new.palpites_quantidade) loop 
   
    if (qtdCentena > 1) then 
      posCentena := posCentena + 4; 
    end if; 


    strCentena = substring(new.palpites, posCentena, 3); 


    select m.multiplicador from cad_modalidade_bilhetinho m where m.colocacao = 1 into valPremio_01; 
    select m.multiplicador from cad_modalidade_bilhetinho m where m.colocacao = 2 into valPremio_02; 
    select m.multiplicador from cad_modalidade_bilhetinho m where m.colocacao = 3 into valPremio_03; 
    select m.multiplicador from cad_modalidade_bilhetinho m where m.colocacao = 4 into valPremio_04; 
    select m.multiplicador from cad_modalidade_bilhetinho m where m.colocacao = 5 into valPremio_05; 


    valPremio_01 := (valPremio_01 * new.valor_palpites); 
    valPremio_02 := (valPremio_02 * new.valor_palpites); 
    valPremio_03 := (valPremio_03 * new.valor_palpites); 
    valPremio_04 := (valPremio_04 * new.valor_palpites); 
    valPremio_05 := (valPremio_05 * new.valor_palpites); 


    insert into mov_bilhetinho_sort_palpite 
      ( 
       bilhetinho_id, sorteio_id, modalidade_id, palpite, valor_palpite, 
       premio_colocacao_01, premio_colocacao_02, premio_colocacao_03, premio_colocacao_04, premio_colocacao_05 
       ) 
    values 
      ( 
       new.bilhetinho_id, new.sorteio_id, new.modalidade_id, strCentena, new.valor_palpites, 
       valPremio_01, valPremio_02, valPremio_03, valPremio_04, valPremio_05 
      ); 


    qtdCentena := qtdCentena + 1; 
  end loop; 
  
 return new; 
END; 
$$;


--
-- Name: func_trg_cad_extracao_criar_sorteio(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_cad_extracao_criar_sorteio() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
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
$$;


--
-- Name: func_trg_cad_extracao_validacao(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_cad_extracao_validacao() RETURNS trigger
    LANGUAGE plpgsql
    AS $$ 


DECLARE   


   qtd_sorteios_fechados integer; 
   qtd_palpites_sorteios integer; 
   prxData    DATE; 
   diaSemana  integer; 
   tentativas integer; 
begin 
    /* Validacoes iniciais sobre a situacao da extracao, ultimo número ou sobre quando é possível remover uma extração. */ 




    if ((TG_OP = 'INSERT' OR TG_OP = 'UPDATE') and  
        (new.domingo = 'N' and new.segunda = 'N' and new.terca = 'N' and new.quarta = 'N' and new.quinta = 'N' and new.sexta = 'N' and new.sabado = 'N')) then 
        new.ativo := 'N'; 
    end if; 


    if ((TG_OP = 'INSERT' OR TG_OP = 'UPDATE') and (new.ultimo_sorteio_numero is null or new.ultimo_sorteio_numero < 0)) then 
        select COALESCE( max(sorteio_numero),0) 
        from mov_sorteio 
        where extracao_id = new.extracao_id 
        into new.ultimo_sorteio_numero;         
    end if; 


    if ((TG_OP = 'UPDATE' and old.ativo = 'S' and new.ativo = 'N' and new.filtro_banca = 1) OR 
        (TG_OP = 'DELETE' and old.filtro_banca = 1)) then 
        /* Verificar se mudou para inativo e apaga sorteios em aberto que não possuam palpites [apenas JB] */ 


        delete from mov_sorteio where mov_sorteio.situacao = 'A' and mov_sorteio.extracao_id = old.extracao_id and not exists (select 1 from mov_jb_sorteio where mov_sorteio.sorteio_id = mov_jb_sorteio.sorteio_id); 
    end if; 


    if (TG_OP = 'DELETE' and old.filtro_banca = 1) then 
         /* Não permitir a exclusao se houverem sorteios fechados ou jogos realizados */ 
          
        select count(*) from mov_sorteio ms 
         where ms.extracao_id = old.extracao_id 
         into qtd_sorteios_fechados; 


         select count(*) from mov_sorteio ms, mov_jb_sorteio mjs 
         where ms.extracao_id = old.extracao_id and ms.sorteio_id = mjs.sorteio_id 
         into qtd_palpites_sorteios; 


        if (qtd_palpites_sorteios > 0 or qtd_sorteios_fechados > 0) then 
            return null; 
        else  
            return old; 
        end if; 
    else  
        return new; 
    end if; 


END; 


$$;


--
-- Name: func_trg_mov_caixa_calcula_saldo(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_mov_caixa_calcula_saldo() RETURNS trigger
    LANGUAGE plpgsql SECURITY DEFINER
    AS $$ 
BEGIN 
    IF (TG_OP = 'INSERT' OR TG_OP = 'UPDATE') THEN  
        NEW.SALDO = NEW.ANTERIOR + NEW.ENTRADA - NEW.SAIDA; 
        RETURN NEW; 
    ELSE 
        RETURN OLD; 
    END IF; 
END 
$$;


--
-- Name: func_trg_mov_caixa_lancamentos(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_mov_caixa_lancamentos() RETURNS trigger
    LANGUAGE plpgsql
    AS $$ 
declare 
	CODCX integer; 
	ENT numeric(15,5) = 0; 
	SAI numeric(15,5) = 0; 
begin 
	  /* Computo os valores de entrada e de sa\EDda */ 
  if(old.TIPO_DC = 'C')then /* se for CREDITO */ 
    ENT = old.VALOR; 
  else 
    SAI = old.VALOR; 
   end if; 
   
  /* Pego o Codigo do registro */ 
  select caixa_id 
  from mov_caixa 
  where (DATA  = old.DATA) 
    and (VENDEDOR_ID = old.VENDEDOR_ID) 
  into CODCX; 
   
  update mov_caixa 
    set ENTRADA = ENTRADA - ENT, 
        SAIDA   = SAIDA   - SAI 
  where (caixa_id = CODCX);  
  
return old; 
end; 
$$;


--
-- Name: func_trg_mov_jb_sorteio_instantaneo(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_mov_jb_sorteio_instantaneo() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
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
$$;


--
-- Name: func_trg_mov_jb_sorteio_previsao(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_mov_jb_sorteio_previsao() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
 declare
   valTotalBilhete  numeric(15,2) = 0 ;
   mtpc_modalidade numeric(15,2);
   mtpc_col01_modalidade numeric(15,2);
   vlr_palpite numeric(15,2);
   valCotacao         numeric(15,2) = 0 ;
   mtpc_milhar numeric(15,2);
   mtpc_centena numeric(15,2);
   mtpc_dezena numeric(15,2);
  varjogo_id    integer;

 begin
   /* Inicializar campo Multiplicador da Modalidade */
   select coalesce(cad.multiplicador, 0), coalesce(multiplicador_colocacao_01, 0), jogo_id, mov_jb.total_bilhete
   from cad_modalidade cad, mov_jb
   where cad.modalidade_id = new.modalidade_id and mov_jb.jb_id = new.jb_id
   into mtpc_modalidade, mtpc_col01_modalidade, varjogo_id, valTotalBilhete ;


   select coalesce(cad.multiplicador, 0)
   from cad_modalidade cad
   where cad.jogo_id = 2
   order by cad.modalidade_id limit 1
   into mtpc_milhar;

   select coalesce(cad.multiplicador, 0)
   from cad_modalidade cad
   where cad.jogo_id = 4
   order by cad.modalidade_id limit 1
   into mtpc_centena;

   select coalesce(cad.multiplicador, 0)
   from cad_modalidade cad
   where cad.jogo_id = 8
   order by cad.modalidade_id limit 1
   into mtpc_dezena;

    select * from
        (select coalesce(coalesce(cfg.multiplicador, cad.multiplicador), 0)
         from cfg_area_cotacao cfg, mov_jb, mov_sorteio, cad_modalidade cad
         where cfg.area_id = mov_jb.area_id and (cfg.extracao_id = mov_sorteio.extracao_id or cfg.extracao_id is null) and
               mov_jb.jb_id = new.jb_id and new.sorteio_id = mov_sorteio.sorteio_id and cfg.modalidade_id = cad.modalidade_id and cad.jogo_id = 2
         order by cfg.extracao_id asc nulls first, cad.modalidade_id limit 1) w
    into valCotacao;
    if valCotacao is not null then
        mtpc_milhar = valCotacao;
    end if;

   valCotacao = null;
    select * from
        (select coalesce(coalesce(cfg.multiplicador, cad.multiplicador), 0)
         from cfg_area_cotacao cfg, mov_jb, mov_sorteio, cad_modalidade cad
         where cfg.area_id = mov_jb.area_id and (cfg.extracao_id = mov_sorteio.extracao_id or cfg.extracao_id is null) and
               mov_jb.jb_id = new.jb_id and new.sorteio_id = mov_sorteio.sorteio_id and cfg.modalidade_id = cad.modalidade_id and cad.jogo_id = 4
         order by cfg.extracao_id asc nulls first, cad.modalidade_id limit 1) w
    into valCotacao;
    if valCotacao is not null then
        mtpc_centena = valCotacao;
    end if;

   valCotacao = null;
    select * from
        (select coalesce(coalesce(cfg.multiplicador, cad.multiplicador), 0)
         from cfg_area_cotacao cfg, mov_jb, mov_sorteio, cad_modalidade cad
         where cfg.area_id = mov_jb.area_id and (cfg.extracao_id = mov_sorteio.extracao_id or cfg.extracao_id is null) and
               mov_jb.jb_id = new.jb_id and new.sorteio_id = mov_sorteio.sorteio_id and cfg.modalidade_id = cad.modalidade_id and cad.jogo_id = 8
         order by cfg.extracao_id asc nulls first, cad.modalidade_id limit 1) w
    into valCotacao;
    if valCotacao is not null then
        mtpc_dezena = valCotacao;
    end if;

   -- altera multiplicador para milhar caso seja da milhar invertida
   if varjogo_id in (3)  then
      mtpc_modalidade = mtpc_milhar;
   end if;
   -- altera multiplicador para milhar+centena caso seja da milhar e centena, milhar centena invertida
   if varjogo_id in (9, 10)  then
      mtpc_modalidade = (mtpc_milhar + mtpc_centena);
   end if;
   -- altera multiplicador para centena+dezena caso seja da centena dezena
   if varjogo_id in (19)  then
      mtpc_modalidade = (mtpc_centena + mtpc_dezena);
   end if;
   -- altera multiplicador para centena+dezena caso seja da milhar centena dezena
   if varjogo_id in (18)  then
      mtpc_modalidade = (mtpc_milhar + mtpc_centena + mtpc_dezena);
   end if;
   -- altera multiplicador para centena caso seja centena invertida
   if varjogo_id in (5) then
      mtpc_modalidade = mtpc_centena;
   end if;


    -- tenta atualizar o multiplicador do premio, caso exista uma cotação para esta área/modalidade (não ocorre mas as modalidades especiais citadas acima)
   valCotacao = null;
    select * from
        (select coalesce(coalesce(cfg.multiplicador, cad.multiplicador), 0)
         from cfg_area_cotacao cfg, mov_jb, mov_sorteio, cad_modalidade cad
         where cfg.area_id = mov_jb.area_id and (cfg.extracao_id = mov_sorteio.extracao_id or cfg.extracao_id is null) and
               mov_jb.jb_id = new.jb_id and new.sorteio_id = mov_sorteio.sorteio_id and cfg.modalidade_id = cad.modalidade_id and cad.modalidade_id = new.modalidade_id
         order by cfg.extracao_id asc nulls first limit 1) w
    into valCotacao;
    if valCotacao is not null then
        mtpc_modalidade = valCotacao;
    end if;


   -- altera multiplicador utilizado caso seja da modalidade bilhetinho, quininha ou seninha ou lotinha
   if (varjogo_id = 1 or varjogo_id = 25 or varjogo_id = 27 or varjogo_id = 37) then
      mtpc_modalidade = mtpc_col01_modalidade;
   end if;


   -- altera o valor do palpite caso seja um valor nulo, zero ou seja da modalidade milhar brinde
   vlr_palpite = new.valor_palpites;
   if (vlr_palpite is null or vlr_palpite = 0 or varjogo_id = 20) then
     vlr_palpite = 1;
   end if;

   if (varjogo_id = 28) then
     vlr_palpite = least(floor(valTotalBilhete)::integer, 10);
   end if;

   -- Atualizar o valor da Previs\E3o do Premio
   new.previsao_premio = (mtpc_modalidade * vlr_palpite);

  return new;
 END;

 $$;


--
-- Name: func_trg_mv_jb_datahora(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_mv_jb_datahora() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE 
   qtdrecentes     integer;
begin

    new.data_hora_servidor = now();

    return new;

END;

$$;


--
-- Name: func_trg_mv_jb_sorteio_atualiza_palpites(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_mv_jb_sorteio_atualiza_palpites() RETURNS trigger
    LANGUAGE plpgsql
    AS $$ 
DECLARE  
  varjogo_id    integer; 
  varMilhar_id  integer; 
  varCentena_id  integer; 
  varDezena_id  integer; 
  var_extracao integer;  
  var_area integer; 
  jogo_abrev varchar(10); 
  tam_max    integer; 
  qtdPalpite integer; 
  posPalpite integer; 
  strPalpite varchar(10); 
  valTotalBilhete  numeric(15,2) = 0 ;
  valPremioPadrao  numeric(15,2) = 0 ; 
  valCotacao         numeric(15,2) = 0 ;   
  valPremioPadrao01  numeric(15,2) = 0 ; 
  valPremioPadrao02  numeric(15,2) = 0 ; 
  valPremioPadrao03  numeric(15,2) = 0 ; 
  valPremioPadrao04  numeric(15,2) = 0 ; 
  valPremioPadrao05  numeric(15,2) = 0 ; 
  valPremioPadrao06  numeric(15,2) = 0 ; 
  valPremioPadrao07  numeric(15,2) = 0 ; 
  valPremioPadrao08  numeric(15,2) = 0 ; 
  valPremioPadrao09  numeric(15,2) = 0 ; 
  valPremioPadrao10  numeric(15,2) = 0 ; 
  valPremioMilhar  numeric(15,2) = 0 ; 
  valPremioCentena  numeric(15,2) = 0 ; 
  valPremioDezena  numeric(15,2) = 0 ; 
  jogP01     char(1); 
  jogP02     char(1); 
  jogP03     char(1); 
  jogP04     char(1); 
  jogP05     char(1); 
  jogP06     char(1); 
  jogP07     char(1); 
  jogP08     char(1); 
  jogP09     char(1); 
  jogP10     char(1); 
  intCont    integer; 

begin 
  if ((TG_OP = 'DELETE') or (TG_OP = 'UPDATE'  
                            and (new.modalidade_id <> old.modalidade_id or new.valor_palpites <> old.valor_palpites or new.colocao_inicial <> old.colocao_inicial or 
                            new.colocao_final <> old.colocao_final or new.palpites <> old.palpites or new.jb_sorteio_id <> old.jb_sorteio_id or 
                            new.jb_id <> old.jb_id or new.sorteio_id <> old.sorteio_id))) then 
     raise notice ' atualiza palpites passo 1 clean ';                        
    delete from MOV_JB_SORT_PALPITE where jb_sorteio_id = old.jb_sorteio_id; 
  end if; 
	 
  if (TG_OP = 'INSERT' or  
     (TG_OP = 'UPDATE' and (new.modalidade_id <> old.modalidade_id or new.valor_palpites <> old.valor_palpites or new.colocao_inicial <> old.colocao_inicial or 
                    new.colocao_final <> old.colocao_final or new.palpites <> old.palpites or new.jb_sorteio_id <> old.jb_sorteio_id or 
                    new.jb_id <> old.jb_id or new.sorteio_id <> old.sorteio_id))) then	 
     raise notice ' atualiza palpites passo 2 cria palpites';       

    select mov_jb.area_id, mov_sorteio.extracao_id, mov_jb.total_bilhete
    from mov_jb , mov_sorteio 
    where mov_jb.jb_id = new.jb_id and mov_sorteio.sorteio_id = new.sorteio_id 
    into var_area, var_extracao, valTotalBilhete; 
          
    --Seleciona o Jogo da Modalidade (Tabela Interna) 
    -- E o Nome do jogo e o tamanho de cada palpite 
    select j.jogo_id, coalesce(m.multiplicador,0), trim(j.abreviacao), j.tamanho_max  
    from CAD_MODALIDADE m join INT_JOGO j on j.jogo_id = m.jogo_id 
    where m.modalidade_id = new.modalidade_id 
    into varjogo_id, valPremioPadrao, jogo_abrev, tam_max; 
    -- tenta atualizar o multiplicador do premio, caso exista uma cotação para esta área/modalidade 
    select * from 
        (select cfg.multiplicador 
         from cfg_area_cotacao cfg, mov_jb, mov_sorteio 
         where cfg.area_id = mov_jb.area_id and (cfg.extracao_id = mov_sorteio.extracao_id or cfg.extracao_id is null) and 
               mov_jb.jb_id = new.jb_id and new.sorteio_id = mov_sorteio.sorteio_id and cfg.modalidade_id = new.modalidade_id  
         order by cfg.extracao_id asc nulls first limit 1) w 
    into valCotacao; 
    if valCotacao is not null then 
        valPremioPadrao = valCotacao; 
    end if; 

 
    -- Se Milhar Brinde fica com o valor do multiplicador 
    -- Se Milhar progressiva o multiplicador e o valor jogado será utilizado para o calculo da premiacao
    if (jogo_abrev = 'MBP') then
        valPremioPadrao = (valPremioPadrao * least(floor(valTotalBilhete)::integer, 10));
    elsif (jogo_abrev <> 'MB') then 
       valPremioPadrao = (valPremioPadrao * new.valor_palpites); 
    end if; 

    -- se for bilhetinho busca os multiplicadores na tabela cad_modalidade 
    if (varjogo_id = 1 or varjogo_id = 25 or varjogo_id = 27 or varjogo_id = 37) then 
       SELECT coalesce(mod.multiplicador_colocacao_01, 0), coalesce(mod.multiplicador_colocacao_02, 0),  
              coalesce(mod.multiplicador_colocacao_03, 0), coalesce(mod.multiplicador_colocacao_04, 0), 
              coalesce(mod.multiplicador_colocacao_05, 0)    
       from CAD_MODALIDADE mod where mod.modalidade_id = new.modalidade_id
       into valPremioPadrao01,valPremioPadrao02, valPremioPadrao03, valPremioPadrao04, valPremioPadrao05; 
       valPremioPadrao01 = valPremioPadrao01 * new.valor_palpites; 
       valPremioPadrao02 = valPremioPadrao02 * new.valor_palpites; 
       valPremioPadrao03 = valPremioPadrao03 * new.valor_palpites; 
       valPremioPadrao04 = valPremioPadrao04 * new.valor_palpites; 
       valPremioPadrao05 = valPremioPadrao05 * new.valor_palpites; 
    else  
       valPremioPadrao01 = valPremioPadrao; 
       valPremioPadrao02 = valPremioPadrao; 
       valPremioPadrao03 = valPremioPadrao; 
       valPremioPadrao04 = valPremioPadrao; 
       valPremioPadrao05 = valPremioPadrao; 
       valPremioPadrao06 = valPremioPadrao; 
       valPremioPadrao07 = valPremioPadrao; 
       valPremioPadrao08 = valPremioPadrao; 
       valPremioPadrao09 = valPremioPadrao; 
       valPremioPadrao10 = valPremioPadrao;  
    end if; 

    --Seleciona o Jogo da Modalidade Milhar (Tabela Interna) 
    select m.modalidade_id, coalesce(m.multiplicador, 0)  
    from INT_JOGO j left join CAD_MODALIDADE m on j.jogo_id = m.jogo_id 
    where trim(j.abreviacao) = 'M' and (j.jogo_id = 2)
    order by m.modalidade_id limit 1
    into varMilhar_id, valPremioMilhar; 
    -- tenta atualizar o multiplicador do premio, caso exista uma cotação para esta área/modalidade 
    select * from 
        (select cfg.multiplicador  
         from cfg_area_cotacao cfg, mov_jb, mov_sorteio 
         where cfg.area_id = mov_jb.area_id and (cfg.extracao_id = mov_sorteio.extracao_id or cfg.extracao_id is null) and 
               mov_jb.jb_id = new.jb_id and new.sorteio_id = mov_sorteio.sorteio_id and cfg.modalidade_id = varMilhar_id  
         order by cfg.extracao_id asc nulls first limit 1) w 
    into valCotacao; 
    if valCotacao is not null then 
        valPremioMilhar = valCotacao; 
    end if; 
    valPremioMilhar = (valPremioMilhar * new.valor_palpites); 

    --Seleciona o Jogo da Modalidade Centena (Tabela Interna) 
    select m.modalidade_id, coalesce(m.multiplicador, 0)  
    from INT_JOGO j left join CAD_MODALIDADE m on j.jogo_id = m.jogo_id 
    where trim(j.abreviacao) = 'C'
    order by m.modalidade_id limit 1
    into varCentena_id, valPremioCentena; 
    -- tenta atualizar o multiplicador do premio, caso exista uma cotação para esta área/modalidade 
    select * from 
        (select cfg.multiplicador  
         from cfg_area_cotacao cfg, mov_jb, mov_sorteio 
         where cfg.area_id = mov_jb.area_id and (cfg.extracao_id = mov_sorteio.extracao_id or cfg.extracao_id is null) and 
               mov_jb.jb_id = new.jb_id and new.sorteio_id = mov_sorteio.sorteio_id and cfg.modalidade_id = varCentena_id  
         order by cfg.extracao_id asc nulls first limit 1) w 
    into valCotacao; 
    if valCotacao is not null then 
        valPremioCentena = valCotacao; 
    end if; 
    valPremioCentena = (valPremioCentena * new.valor_palpites); 

    --Seleciona o Jogo da Modalidade Dezena (Tabela Interna) 
    select m.modalidade_id, coalesce(m.multiplicador, 0)  
    from INT_JOGO j left join CAD_MODALIDADE m on j.jogo_id = m.jogo_id 
    where trim(j.abreviacao) = 'D'
    order by m.modalidade_id limit 1
    into varDezena_id, valPremioDezena; 

    -- tenta atualizar o multiplicador do premio, caso exista uma cotação para esta área/modalidade 
    select * from 
        (select cfg.multiplicador  
         from cfg_area_cotacao cfg, mov_jb, mov_sorteio 
         where cfg.area_id = mov_jb.area_id and (cfg.extracao_id = mov_sorteio.extracao_id or cfg.extracao_id is null) and 
               mov_jb.jb_id = new.jb_id and new.sorteio_id = mov_sorteio.sorteio_id and cfg.modalidade_id = varDezena_id  
         order by cfg.extracao_id asc nulls first limit 1) w 
    into valCotacao; 
    if valCotacao is not null then 
        valPremioDezena = valCotacao; 
    end if; 
    valPremioDezena = (valPremioDezena * new.valor_palpites); 

    --Laço para secionar em quais posições jogou 
    jogP01 = 'N'; jogP02 = 'N'; jogP03 = 'N'; jogP04 = 'N'; jogP05 = 'N'; 
    jogP06 = 'N'; jogP07 = 'N'; jogP08 = 'N'; jogP09 = 'N'; jogP10 = 'N'; 
    intCont = new.colocao_inicial; 

    while (intCont <= new.colocao_final) loop 
      if (intCont =  1) then jogP01 = 'S'; end if; 
      if (intCont =  2) then jogP02 = 'S'; end if; 
      if (intCont =  3) then jogP03 = 'S'; end if; 
      if (intCont =  4) then jogP04 = 'S'; end if; 
      if (intCont =  5) then jogP05 = 'S'; end if; 
      if (intCont =  6) then jogP06 = 'S'; end if; 
      if (intCont =  7) then jogP07 = 'S'; end if; 
      if (intCont =  8) then jogP08 = 'S'; end if; 
      if (intCont =  9) then jogP09 = 'S'; end if; 
      if (intCont = 10) then jogP10 = 'S'; end if; 
      intCont = intCont + 1; 
    end loop; 

    --Se não é Modalidade dos jogos com inversão (Milhar, Centena e Milhar com Centena), 
    --inclui os palpites dos jogos de forma normal 
    
    if ((jogo_abrev = 'MI') or (jogo_abrev = 'MCI')) then 
        insert into MOV_JB_SORT_PALPITE 
        ( 
         jb_sorteio_id, jb_id, sorteio_id, modalidade_id, palpite, valor_palpite, 
         jogou_colocacao_01, jogou_colocacao_02, jogou_colocacao_03, jogou_colocacao_04, jogou_colocacao_05, 
         jogou_colocacao_06, jogou_colocacao_07, jogou_colocacao_08, jogou_colocacao_09, jogou_colocacao_10, 
         premio_colocacao_01, premio_colocacao_02, premio_colocacao_03, premio_colocacao_04, premio_colocacao_05, 
         premio_colocacao_06, premio_colocacao_07, premio_colocacao_08, premio_colocacao_09, premio_colocacao_10 
         ) 
         (
           with dig as (select idx, k, substring(termo FROM k FOR 1) as d 
             from unnest(string_to_array(new.palpites, ',')) with ordinality as x(termo, idx), generate_series(1, char_length(termo)) k)   
           select distinct  
              new.jb_sorteio_id, new.jb_id, new.sorteio_id, varMilhar_id, concat(m1.d, m2.d, m3.d, m4.d) as strPalpite, new.valor_palpites, 
                 jogP01, jogP02, jogP03, jogP04, jogP05, jogP06, jogP07, jogP08, jogP09, jogP10, 
                 valPremioMilhar, valPremioMilhar, valPremioMilhar, valPremioMilhar, valPremioMilhar, 
                 valPremioMilhar, valPremioMilhar, valPremioMilhar, valPremioMilhar, valPremioMilhar 
           from dig m1, dig m2, dig m3, dig m4 
           where (select count(idx) from (select m1.idx union select m2.idx union select m3.idx union select m4.idx) unik) = 1 and
                 (select count(k) from (select m1.k union select m2.k union select m3.k union select m4.k) unik) = 4

         );       
    end if; 
    if ((jogo_abrev = 'CI') or (jogo_abrev = 'MCI')) then 
        insert into MOV_JB_SORT_PALPITE 
        ( 
         jb_sorteio_id, jb_id, sorteio_id, modalidade_id, palpite, valor_palpite, 
         jogou_colocacao_01, jogou_colocacao_02, jogou_colocacao_03, jogou_colocacao_04, jogou_colocacao_05, 
         jogou_colocacao_06, jogou_colocacao_07, jogou_colocacao_08, jogou_colocacao_09, jogou_colocacao_10, 
         premio_colocacao_01, premio_colocacao_02, premio_colocacao_03, premio_colocacao_04, premio_colocacao_05, 
         premio_colocacao_06, premio_colocacao_07, premio_colocacao_08, premio_colocacao_09, premio_colocacao_10 
         ) 
        (
         with dig as (select idx, k, substring(termo FROM k FOR 1) as d 
              from unnest(string_to_array(new.palpites, ',')) with ordinality as x(termo, idx), generate_series(1, char_length(termo)) k)  
         select distinct  
          new.jb_sorteio_id, new.jb_id, new.sorteio_id, varCentena_id, concat(m1.d, m2.d, m3.d) as strPalpite, new.valor_palpites, 
             jogP01, jogP02, jogP03, jogP04, jogP05, jogP06, jogP07, jogP08, jogP09, jogP10, 
             valPremioCentena, valPremioCentena, valPremioCentena, valPremioCentena, valPremioCentena, 
             valPremioCentena, valPremioCentena, valPremioCentena, valPremioCentena, valPremioCentena 
         from dig m1, dig m2, dig m3 
         where (select count(idx) from (select m1.idx union select m2.idx union select m3.idx) unik) = 1 and
               (select count(k) from (select m1.k union select m2.k union select m3.k) unik) = 3
        ) ;      
    end if;   
   
    if ((jogo_abrev = 'MC') or (jogo_abrev = 'MCD')) then 
        insert into MOV_JB_SORT_PALPITE 
        ( 
         jb_sorteio_id, jb_id, sorteio_id, modalidade_id, palpite, valor_palpite, 
         jogou_colocacao_01, jogou_colocacao_02, jogou_colocacao_03, jogou_colocacao_04, jogou_colocacao_05, 
         jogou_colocacao_06, jogou_colocacao_07, jogou_colocacao_08, jogou_colocacao_09, jogou_colocacao_10, 
         premio_colocacao_01, premio_colocacao_02, premio_colocacao_03, premio_colocacao_04, premio_colocacao_05, 
         premio_colocacao_06, premio_colocacao_07, premio_colocacao_08, premio_colocacao_09, premio_colocacao_10 
         ) 
        SELECT  
          new.jb_sorteio_id, new.jb_id, new.sorteio_id, varMilhar_id, substring(trim(x.substr) FROM char_length(trim(x.substr))-3 FOR 4),   
             new.valor_palpites, 
             jogP01, jogP02, jogP03, jogP04, jogP05, jogP06, jogP07, jogP08, jogP09, jogP10, 
             valPremioMilhar, valPremioMilhar, valPremioMilhar, valPremioMilhar, valPremioMilhar, 
             valPremioMilhar, valPremioMilhar, valPremioMilhar, valPremioMilhar, valPremioMilhar 
          FROM (select unnest(string_to_array(new.palpites, ',')) as substr) x 
        ;      
    end if; 
    if ((jogo_abrev = 'MC') or (jogo_abrev = 'CD') or (jogo_abrev = 'MCD')) then 
        insert into MOV_JB_SORT_PALPITE 
        ( 
         jb_sorteio_id, jb_id, sorteio_id, modalidade_id, palpite, valor_palpite, 
         jogou_colocacao_01, jogou_colocacao_02, jogou_colocacao_03, jogou_colocacao_04, jogou_colocacao_05, 
         jogou_colocacao_06, jogou_colocacao_07, jogou_colocacao_08, jogou_colocacao_09, jogou_colocacao_10, 
         premio_colocacao_01, premio_colocacao_02, premio_colocacao_03, premio_colocacao_04, premio_colocacao_05, 
         premio_colocacao_06, premio_colocacao_07, premio_colocacao_08, premio_colocacao_09, premio_colocacao_10 
         ) 
        SELECT  
           new.jb_sorteio_id, new.jb_id, new.sorteio_id, varCentena_id, substring(trim(x.substr) FROM char_length(trim(x.substr))-2 FOR 3),   
             new.valor_palpites, 
             jogP01, jogP02, jogP03, jogP04, jogP05, jogP06, jogP07, jogP08, jogP09, jogP10, 
             valPremioCentena, valPremioCentena, valPremioCentena, valPremioCentena, valPremioCentena, 
             valPremioCentena, valPremioCentena, valPremioCentena, valPremioCentena, valPremioCentena 
        FROM (select unnest(string_to_array(new.palpites, ',')) as substr) x 
        ;      
    end if; 
    if ((jogo_abrev = 'CD') or (jogo_abrev = 'MCD')) then 
        insert into MOV_JB_SORT_PALPITE 
        ( 
         jb_sorteio_id, jb_id, sorteio_id, modalidade_id, palpite, valor_palpite, 
         jogou_colocacao_01, jogou_colocacao_02, jogou_colocacao_03, jogou_colocacao_04, jogou_colocacao_05, 
         jogou_colocacao_06, jogou_colocacao_07, jogou_colocacao_08, jogou_colocacao_09, jogou_colocacao_10, 
         premio_colocacao_01, premio_colocacao_02, premio_colocacao_03, premio_colocacao_04, premio_colocacao_05, 
         premio_colocacao_06, premio_colocacao_07, premio_colocacao_08, premio_colocacao_09, premio_colocacao_10 
         ) 
        SELECT 
          new.jb_sorteio_id, new.jb_id, new.sorteio_id, varDezena_id, substring(trim(x.substr) FROM char_length(trim(x.substr))-1 FOR 2),   
             new.valor_palpites, 
             jogP01, jogP02, jogP03, jogP04, jogP05, jogP06, jogP07, jogP08, jogP09, jogP10, 
             valPremioDezena, valPremioDezena, valPremioDezena, valPremioDezena, valPremioDezena, 
             valPremioDezena, valPremioDezena, valPremioDezena, valPremioDezena, valPremioDezena 
        FROM (select unnest(string_to_array(new.palpites, ',')) as substr) x 
        ;      
    end if; 

    if ((jogo_abrev = 'QUI') or (jogo_abrev = 'SEN') or (jogo_abrev = 'LOT')) then 
          insert into MOV_JB_SORT_PALPITE 
            ( 
             jb_sorteio_id, jb_id, sorteio_id, modalidade_id, palpite, valor_palpite, 
             jogou_colocacao_01, jogou_colocacao_02, jogou_colocacao_03, jogou_colocacao_04, jogou_colocacao_05, 
             jogou_colocacao_06, jogou_colocacao_07, jogou_colocacao_08, jogou_colocacao_09, jogou_colocacao_10, 
             premio_colocacao_01, premio_colocacao_02, premio_colocacao_03, premio_colocacao_04, premio_colocacao_05, 
             premio_colocacao_06, premio_colocacao_07, premio_colocacao_08, premio_colocacao_09, premio_colocacao_10 
             ) 
          values 
            ( 
             new.jb_sorteio_id, new.jb_id, new.sorteio_id, new.modalidade_id, new.palpites, new.valor_palpites, 
             jogP01, jogP02, jogP03, jogP04, jogP05, 
             jogP06, jogP07, jogP08, jogP09, jogP10, 
             valPremioPadrao01, valPremioPadrao02, valPremioPadrao03, valPremioPadrao04, valPremioPadrao05, 
             valPremioPadrao06, valPremioPadrao07, valPremioPadrao08, valPremioPadrao09, valPremioPadrao10 
            );
    end if;

    if ((jogo_abrev <> 'MI') and 
      (jogo_abrev <> 'CI') and 
      (jogo_abrev <> 'MCI') and 
      (jogo_abrev <> 'MC') and 
      (jogo_abrev <> 'MCD') and 
      (jogo_abrev <> 'CD') and 
      (jogo_abrev <> 'QUI') and 
      (jogo_abrev <> 'SEN') and 
      (jogo_abrev <> 'LOT') ) then 

        --Recorta cada Palpite de acordo com o seu tamanho 
        --Salvo para Invertidas que tem tamanho variável até 10 
        qtdPalpite = 1; 
        posPalpite = 1; 
        while (qtdPalpite <= new.palpites_quantidade) loop 

          if (qtdPalpite > 1) then 
             posPalpite = posPalpite + (tam_max + 1); 
          end if; 

          strPalpite = substring(new.palpites from posPalpite for tam_max); 

          insert into MOV_JB_SORT_PALPITE 
            ( 
             jb_sorteio_id, jb_id, sorteio_id, modalidade_id, palpite, valor_palpite, 
             jogou_colocacao_01, jogou_colocacao_02, jogou_colocacao_03, jogou_colocacao_04, jogou_colocacao_05, 
             jogou_colocacao_06, jogou_colocacao_07, jogou_colocacao_08, jogou_colocacao_09, jogou_colocacao_10, 
             premio_colocacao_01, premio_colocacao_02, premio_colocacao_03, premio_colocacao_04, premio_colocacao_05, 
             premio_colocacao_06, premio_colocacao_07, premio_colocacao_08, premio_colocacao_09, premio_colocacao_10 
             ) 
          values 
            ( 
             new.jb_sorteio_id, new.jb_id, new.sorteio_id, new.modalidade_id, strPalpite, new.valor_palpites, 
             jogP01, jogP02, jogP03, jogP04, jogP05, 
             jogP06, jogP07, jogP08, jogP09, jogP10, 
             valPremioPadrao01, valPremioPadrao02, valPremioPadrao03, valPremioPadrao04, valPremioPadrao05, 
             valPremioPadrao06, valPremioPadrao07, valPremioPadrao08, valPremioPadrao09, valPremioPadrao10 
            ); 

          qtdPalpite = qtdPalpite + 1; 
        end loop; 
    end if; 

    -- aplica porcentagem do palpite cotado 
    update MOV_JB_SORT_PALPITE 
      set   premio_colocacao_01 = premio_colocacao_01 * cfg_palpite_cotado.cotacao/100, 
            premio_colocacao_02 = premio_colocacao_02 * cfg_palpite_cotado.cotacao/100, 
            premio_colocacao_03 = premio_colocacao_03 * cfg_palpite_cotado.cotacao/100, 
            premio_colocacao_04 = premio_colocacao_04 * cfg_palpite_cotado.cotacao/100, 
            premio_colocacao_05 = premio_colocacao_05 * cfg_palpite_cotado.cotacao/100, 
            premio_colocacao_06 = premio_colocacao_06 * cfg_palpite_cotado.cotacao/100, 
            premio_colocacao_07 = premio_colocacao_07 * cfg_palpite_cotado.cotacao/100, 
            premio_colocacao_08 = premio_colocacao_08 * cfg_palpite_cotado.cotacao/100, 
            premio_colocacao_09 = premio_colocacao_09 * cfg_palpite_cotado.cotacao/100, 
            premio_colocacao_10 = premio_colocacao_10 * cfg_palpite_cotado.cotacao/100 
    from cfg_palpite_cotado  
    where cfg_palpite_cotado.ativo = 'S' and MOV_JB_SORT_PALPITE.jb_sorteio_id = new.jb_sorteio_id and 
          MOV_JB_SORT_PALPITE.palpite = cfg_palpite_cotado.palpite and MOV_JB_SORT_PALPITE.modalidade_id = cfg_palpite_cotado.modalidade_id ; 

   if (public.func_jogo_instantaneo(jogo_abrev)) then 
      -- simula um sorteio caso seja um milhar instantanea
      perform public.func_sorteio_milhar_instanaea( new.jb_sorteio_id);
   end if;
  end if; 

  if (TG_OP = 'DELETE') then 
    return old; 
  else 
    return new; 
  end if; 
END; 
$$;


--
-- Name: func_trg_mv_jb_sorteio_comissao(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_mv_jb_sorteio_comissao() RETURNS trigger
    LANGUAGE plpgsql
    AS $$ 
declare 
    varcomissao numeric; 
begin 
  if (TG_OP = 'INSERT' ) then 
    select comissao  
    from cfg_vendedor_mod_comissao cfg, mov_jb 
    where mov_jb.jb_id = new.jb_id and cfg.area_id = mov_jb.area_id and cfg.modalidade_id is null and cfg.vendedor_id is null 
    into varcomissao; 
   
    if varcomissao is null then  
        select comissao  
        from cfg_vendedor_mod_comissao cfg, mov_jb 
        where mov_jb.jb_id = new.jb_id and cfg.area_id = mov_jb.area_id and cfg.modalidade_id = new.modalidade_id and cfg.vendedor_id is null 
        into varcomissao;        
    end if; 
  
    if varcomissao is null then  
        select comissao  
        from cfg_vendedor_mod_comissao cfg, mov_jb 
        where mov_jb.jb_id = new.jb_id and cfg.modalidade_id = new.modalidade_id and cfg.area_id is null and cfg.vendedor_id is null 
        into varcomissao;        
    end if; 

    if varcomissao is null then  
        select comissao  
        from cfg_vendedor_mod_comissao cfg, mov_jb 
        where mov_jb.jb_id = new.jb_id and cfg.area_id = mov_jb.area_id and cfg.modalidade_id is null and cfg.vendedor_id = mov_jb.vendedor_id 
        into varcomissao;         
    end if;    


    if varcomissao is null then  
        select comissao  
        from cfg_vendedor_mod_comissao cfg, mov_jb 
        where mov_jb.jb_id = new.jb_id and cfg.area_id = mov_jb.area_id and cfg.modalidade_id = new.modalidade_id and cfg.vendedor_id = mov_jb.vendedor_id 
        into varcomissao;        
    end if;    


    if varcomissao is null then  
        select comissao  
        from cad_vendedor cad, mov_jb 
        where mov_jb.jb_id = new.jb_id and cad.vendedor_id = mov_jb.vendedor_id 
        into varcomissao;        
    end if;    


    new.comissao_sorteio = (varcomissao/100) * new.total_sorteio; 
     
    update mov_jb 
    set comissao_valor = coalesce((select sum(comissao_sorteio) from mov_jb_sorteio where mov_jb_sorteio.jb_id = new.jb_id), 0) + new.comissao_sorteio 
    where jb_id = new.jb_id ; 


  end if; 


  return new; 
END; 




$$;


--
-- Name: func_trg_mv_jb_sorteio_pagamento(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_mv_jb_sorteio_pagamento() RETURNS trigger
    LANGUAGE plpgsql
    AS $$ 
BEGIN 
  -- Apenas para JB 
  if (TG_OP = 'UPDATE' and (new.pago_colocacao_01 <> old.pago_colocacao_01 or new.pago_colocacao_02 <> old.pago_colocacao_02 or 
        new.pago_colocacao_03 <> old.pago_colocacao_03 or new.pago_colocacao_04 <> old.pago_colocacao_04 or 
        new.pago_colocacao_05 <> old.pago_colocacao_05 or new.pago_colocacao_06 <> old.pago_colocacao_06 or 
        new.pago_colocacao_07 <> old.pago_colocacao_07 or new.pago_colocacao_08 <> old.pago_colocacao_08 or 
        new.pago_colocacao_09 <> old.pago_colocacao_09 or new.pago_colocacao_10 <> old.pago_colocacao_10)) then 
       
    update mov_jb_sorteio  
    set sorteado_valor_pago = sorteado_valor_pago + ((case when new.ganhou_colocacao_01 = 'S' and new.pago_colocacao_01 = 'S' then new.premio_colocacao_01 else 0.0 end) + 
            (case when new.ganhou_colocacao_02 = 'S' and new.pago_colocacao_02 = 'S' then new.premio_colocacao_02 else 0.0 end) + 
            (case when new.ganhou_colocacao_03 = 'S' and new.pago_colocacao_03 = 'S' then new.premio_colocacao_03 else 0.0 end) + 
            (case when new.ganhou_colocacao_04 = 'S' and new.pago_colocacao_04 = 'S' then new.premio_colocacao_04 else 0.0 end) + 
            (case when new.ganhou_colocacao_05 = 'S' and new.pago_colocacao_05 = 'S' then new.premio_colocacao_05 else 0.0 end) + 
            (case when new.ganhou_colocacao_06 = 'S' and new.pago_colocacao_06 = 'S' then new.premio_colocacao_06 else 0.0 end) + 
            (case when new.ganhou_colocacao_07 = 'S' and new.pago_colocacao_07 = 'S' then new.premio_colocacao_07 else 0.0 end) + 
            (case when new.ganhou_colocacao_08 = 'S' and new.pago_colocacao_08 = 'S' then new.premio_colocacao_08 else 0.0 end) + 
            (case when new.ganhou_colocacao_09 = 'S' and new.pago_colocacao_09 = 'S' then new.premio_colocacao_09 else 0.0 end) + 
            (case when new.ganhou_colocacao_10 = 'S' and new.pago_colocacao_10 = 'S' then new.premio_colocacao_10 else 0.0 end))/ijogo.qtd_colocacao_premio 
    from  cad_modalidade cadm, int_jogo ijogo  
    where ( new.ganhou_colocacao_01 = 'S' or new.ganhou_colocacao_02 = 'S' or new.ganhou_colocacao_03 = 'S' or    
            new.ganhou_colocacao_04 = 'S' or new.ganhou_colocacao_05 = 'S' or new.ganhou_colocacao_06 = 'S' or  
            new.ganhou_colocacao_07 = 'S' or new.ganhou_colocacao_08 = 'S' or new.ganhou_colocacao_09 = 'S' or  
            new.ganhou_colocacao_10 = 'S') and  new.jb_sorteio_id = mov_jb_sorteio.jb_sorteio_id and  
          cadm.modalidade_id = new.modalidade_id and ijogo.jogo_id = cadm.jogo_id and sorteado = 'S'; 


    update mov_jb_sorteio  
        set sorteado_pago = (case when sorteado_valor_pago >= sorteado_valor then 'S' else 'N' end) 
    where new.jb_sorteio_id = mov_jb_sorteio.jb_sorteio_id; 
  end if;   


  return new; 
   
END; 
$$;


--
-- Name: func_trg_mv_sorteio_ANTIGO(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public."func_trg_mv_sorteio_ANTIGO"() RETURNS trigger
    LANGUAGE plpgsql
    AS $$ 
DECLARE  
   cen01      char(3); 
   cen02      char(3); 
   cen03      char(3); 
   cen04      char(3); 
   cen05      char(3); 
   var        RECORD; 
   --varpalpite_ID D_INTEIRO; 
   --varbilhete_ID D_INTEIRO; 
   --val01      D_VALOR; 
   --val02      D_VALOR; 
   --val03      D_VALOR; 
   --val04      D_VALOR; 
   --val05      D_VALOR; 
   varcolocacao  varchar(30); 
   varfiltro     integer; 
begin 
  select e.filtro_banca from cad_extracao e 
  where e.extracao_id = new.extracao_id 
  into varfiltro; 


  -- Apenas para Bilhetinho 
  if (varfiltro = 1) then 
    if ((old.NUMEROS_SORTEADOS = '') and (new.NUMEROS_SORTEADOS <> '')) then 
      cen01 := substring(new.NUMEROS_SORTEADOS, 1, 3); 
      cen02 := substring(new.NUMEROS_SORTEADOS, 5, 3); 
      cen03 := substring(new.NUMEROS_SORTEADOS, 9, 3); 
      cen04 := substring(new.NUMEROS_SORTEADOS, 13, 3); 
      cen05 := substring(new.NUMEROS_SORTEADOS, 17, 3); 
   
      --Seta 1o. Pr\EAmio 
      for var in (select 
        p.BILHETINHO_PALPITES_ID as palpite_ID, p.BILHETINHO_ID as bilhete_ID, p.PREMIO_COLOCACAO_01 as val01 
      from MOV_BILHETINHO_SORT_PALPITE p 
      where (p.SORTEIO_ID = new.SORTEIO_ID) 
        and (p.PALPITE = var.cen01) 
        and (p.JOGOU_COLOCACAO_01 = 'S')) LOOP 
         -- palpite_ID, varbilhete_ID, :val01 do 


        update MOV_BILHETINHO_SORT_PALPITE b 
        set b.GANHOU_COLOCACAO_01 = 'S' 
        where b.BILHETINHO_PALPITES_ID = var.palpite_ID; 
   
        varcolocacao = ''; 
        select s.SORTEADO_COLOCACAO 
        from MOV_BILHETINHO_SORTEIO s 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID 
        into varcolocacao; 
         
        if (varcolocacao <> '') then 
          varcolocacao := varcolocacao || ',1'; 
        else 
          varcolocacao := '1'; 
        end if; 
        update MOV_BILHETINHO_SORTEIO s 
        set s.SORTEADO = 'S', 
            s.SORTEADO_COLOCACAO = varcolocacao, 
            s.SORTEADO_VALOR = s.SORTEADO_VALOR + var.val01 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID; 
      end loop; 
      --Seta 2o. Pr\EAmio 
      for var in select 
        p.BILHETINHO_PALPITES_ID as palpite_id, p.BILHETINHO_ID as bilhete_id, p.PREMIO_COLOCACAO_02 as val02 
      from MOV_BILHETINHO_SORT_PALPITE p 
      where (p.SORTEIO_ID = new.SORTEIO_ID) 
        and (p.PALPITE = varcen02) 
        and (p.JOGOU_COLOCACAO_02 = 'S') LOOP 
      -- into varpalpite_ID, varbilhete_ID, :val02 do 
       
        update MOV_BILHETINHO_SORT_PALPITE b 
        set b.GANHOU_COLOCACAO_02 = 'S' 
        where b.BILHETINHO_PALPITES_ID = var.palpite_ID; 
   
        varcolocacao = ''; 
        select s.SORTEADO_COLOCACAO 
        from MOV_BILHETINHO_SORTEIO s 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID 
        into varcolocacao; 
        if (varcolocacao <> '') then 
          varcolocacao := varcolocacao || ',2'; 
        else 
          varcolocacao := '2'; 
        end if; 
        update MOV_BILHETINHO_SORTEIO s 
        set s.SORTEADO = 'S', 
            s.SORTEADO_COLOCACAO = varcolocacao, 
            s.SORTEADO_VALOR = s.SORTEADO_VALOR + var.val02 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID; 
      end loop; 
      --Seta 3o. Pr\EAmio 
      for var in select 
        p.BILHETINHO_PALPITES_ID palpite_id, p.BILHETINHO_ID as bilhete_id, p.PREMIO_COLOCACAO_03 as val03 
      from MOV_BILHETINHO_SORT_PALPITE p 
      where (p.SORTEIO_ID = new.SORTEIO_ID) 
        and (p.PALPITE = varcen03) 
        and (p.JOGOU_COLOCACAO_03 = 'S') LOOP 
      -- into varpalpite_ID, varbilhete_ID, :val03 do 
       
        update MOV_BILHETINHO_SORT_PALPITE b 
        set b.GANHOU_COLOCACAO_03 = 'S' 
        where b.BILHETINHO_PALPITES_ID = var.palpite_ID; 
   
        varcolocacao := ''; 
        select s.SORTEADO_COLOCACAO 
        from MOV_BILHETINHO_SORTEIO s 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID 
        into varcolocacao; 
        if (varcolocacao <> '') then 
          varcolocacao := varcolocacao || ',3'; 
        else 
          varcolocacao := '3'; 
        end if; 


        update MOV_BILHETINHO_SORTEIO s 
        set s.SORTEADO = 'S', 
            s.SORTEADO_COLOCACAO = varcolocacao, 
            s.SORTEADO_VALOR = s.SORTEADO_VALOR + var.val03 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID; 
      end loop; 
      --Seta 4o. Pr\EAmio 
      for var in select 
        p.BILHETINHO_PALPITES_ID as palpite_id, p.BILHETINHO_ID as bilhete_id, p.PREMIO_COLOCACAO_04 as val04 
      from MOV_BILHETINHO_SORT_PALPITE p 
      where (p.SORTEIO_ID = new.SORTEIO_ID) 
        and (p.PALPITE = varcen04) 
        and (p.JOGOU_COLOCACAO_04 = 'S') LOOP 
      -- into varpalpite_ID, varbilhete_ID, :val04 do 
       
        update MOV_BILHETINHO_SORT_PALPITE b 
        set b.GANHOU_COLOCACAO_04 = 'S' 
        where b.BILHETINHO_PALPITES_ID = var.palpite_ID; 
   
        varcolocacao = ''; 
        select s.SORTEADO_COLOCACAO 
        from MOV_BILHETINHO_SORTEIO s 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID 
        into varcolocacao; 
        if (varcolocacao <> '') then 
           varcolocacao := varcolocacao || ',4'; 
        else 
          varcolocacao := '4'; 
        end if; 
        update MOV_BILHETINHO_SORTEIO s 
        set s.SORTEADO = 'S', 
            s.SORTEADO_COLOCACAO = varcolocacao, 
            s.SORTEADO_VALOR = s.SORTEADO_VALOR + var.val04 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID; 
      end loop; 
      --Seta 5o. Pr\EAmio 
      for var in select 
        p.BILHETINHO_PALPITES_ID as palpite_id, p.BILHETINHO_ID as bilhete_id, p.PREMIO_COLOCACAO_05 as val05 
      from MOV_BILHETINHO_SORT_PALPITE p 
      where (p.SORTEIO_ID = new.SORTEIO_ID) 
        and (p.PALPITE = varcen05) 
        and (p.JOGOU_COLOCACAO_05 = 'S') LOOP 
      -- into varpalpite_ID, varbilhete_ID, :val05 do 
       
        update MOV_BILHETINHO_SORT_PALPITE b 
        set b.GANHOU_COLOCACAO_05 = 'S' 
        where b.BILHETINHO_PALPITES_ID = var.palpite_ID; 
   
        varcolocacao := ''; 
        select s.SORTEADO_COLOCACAO 
        from MOV_BILHETINHO_SORTEIO s 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID 
        into varcolocacao; 
        if (varcolocacao <> '') then 
           varcolocacao := varcolocacao || ',5'; 
        else 
          varcolocacao := '5'; 
        end if; 
        update MOV_BILHETINHO_SORTEIO s 
        set s.SORTEADO = 'S', 
            s.SORTEADO_COLOCACAO = varcolocacao, 
            s.SORTEADO_VALOR = s.SORTEADO_VALOR + var.val05 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID; 
       end loop; 
    elseif ((old.NUMEROS_SORTEADOS <> '') and (new.NUMEROS_SORTEADOS = '')) then 
     
      --Inicializa 1o. pr\EAmio 
      update MOV_BILHETINHO_SORT_PALPITE b 
      set b.GANHOU_COLOCACAO_01 = 'N' 
      where b.GANHOU_COLOCACAO_01 = 'S' 
        and b.SORTEIO_ID = new.SORTEIO_ID; 
   
      --Inicializa 2o. pr\EAmio 
      update MOV_BILHETINHO_SORT_PALPITE b 
      set b.GANHOU_COLOCACAO_02 = 'N' 
      where b.GANHOU_COLOCACAO_02 = 'S' 
        and b.SORTEIO_ID = new.SORTEIO_ID; 
   
      --Inicializa 3o. pr\EAmio 
      update MOV_BILHETINHO_SORT_PALPITE b 
      set b.GANHOU_COLOCACAO_03 = 'N' 
      where b.GANHOU_COLOCACAO_03 = 'S' 
        and b.SORTEIO_ID = new.SORTEIO_ID; 
   
      --Inicializa 4o. pr\EAmio 
      update MOV_BILHETINHO_SORT_PALPITE b 
      set b.GANHOU_COLOCACAO_04 = 'N' 
      where b.GANHOU_COLOCACAO_04 = 'S' 
        and b.SORTEIO_ID = new.SORTEIO_ID; 
   
      --Inicializa 5o. pr\EAmio 
      update MOV_BILHETINHO_SORT_PALPITE b 
      set b.GANHOU_COLOCACAO_05 = 'N' 
      where b.GANHOU_COLOCACAO_05 = 'S' 
        and b.SORTEIO_ID = new.SORTEIO_ID; 
         
      --Todos os Bilhetes 
      update MOV_BILHETINHO_SORTEIO s 
      set s.SORTEADO = 'N', 
            s.SORTEADO_COLOCACAO = '', 
            s.SORTEADO_VALOR = 0 
      where s.SORTEADO = 'S' 
        and s.SORTEIO_ID = new.SORTEIO_ID; 
    end if; 
  end if; 


  -- Apenas para JB 
  if (varfiltro = 3) then 
    --Inicializa 1o. pr\EAmio 
    update MOV_JB_SORT_PALPITE p 
    set p.GANHOU_COLOCACAO_01 = 'N' 
    where p.GANHOU_COLOCACAO_01 = 'S' 
      and p.SORTEIO_ID = new.SORTEIO_ID; 


    --Inicializa 2o. pr\EAmio 
    update MOV_JB_SORT_PALPITE p 
    set p.GANHOU_COLOCACAO_02 = 'N' 
    where p.GANHOU_COLOCACAO_02 = 'S' 
      and p.SORTEIO_ID = new.SORTEIO_ID; 


    --Inicializa 3o. pr\EAmio 
    update MOV_JB_SORT_PALPITE p 
    set p.GANHOU_COLOCACAO_03 = 'N' 
    where p.GANHOU_COLOCACAO_03 = 'S' 
      and p.SORTEIO_ID = new.SORTEIO_ID; 


    --Inicializa 4o. pr\EAmio 
    update MOV_JB_SORT_PALPITE p 
    set p.GANHOU_COLOCACAO_04 = 'N' 
    where p.GANHOU_COLOCACAO_04 = 'S' 
      and p.SORTEIO_ID = new.SORTEIO_ID; 


    --Inicializa 5o. pr\EAmio 
    update MOV_JB_SORT_PALPITE p 
    set p.GANHOU_COLOCACAO_05 = 'N' 
    where p.GANHOU_COLOCACAO_05 = 'S' 
      and p.SORTEIO_ID = new.SORTEIO_ID; 


    --Inicializa 6o. pr\EAmio 
    update MOV_JB_SORT_PALPITE p 
    set p.GANHOU_COLOCACAO_06 = 'N' 
    where p.GANHOU_COLOCACAO_06 = 'S' 
      and p.SORTEIO_ID = new.SORTEIO_ID; 


    --Inicializa 7o. pr\EAmio 
    update MOV_JB_SORT_PALPITE p 
    set p.GANHOU_COLOCACAO_07 = 'N' 
    where p.GANHOU_COLOCACAO_07 = 'S' 
      and p.SORTEIO_ID = new.SORTEIO_ID; 


    --Inicializa 8o. pr\EAmio 
    update MOV_JB_SORT_PALPITE p 
    set p.GANHOU_COLOCACAO_08 = 'N' 
    where p.GANHOU_COLOCACAO_08 = 'S' 
      and p.SORTEIO_ID = new.SORTEIO_ID; 


    --Inicializa 9o. pr\EAmio 
    update MOV_JB_SORT_PALPITE p 
    set p.GANHOU_COLOCACAO_09 = 'N' 
    where p.GANHOU_COLOCACAO_09 = 'S' 
      and p.SORTEIO_ID = new.SORTEIO_ID; 


    --Inicializa 10o. pr\EAmio 
    update MOV_JB_SORT_PALPITE p 
    set p.GANHOU_COLOCACAO_10 = 'N' 
    where p.GANHOU_COLOCACAO_10 = 'S' 
      and p.SORTEIO_ID = new.SORTEIO_ID; 
       
    --Todos os Bilhetes 
    update MOV_JB_SORTEIO s 
    set s.SORTEADO = 'N', 
          s.SORTEADO_COLOCACAO = '', 
          s.SORTEADO_VALOR = 0 
    where s.SORTEADO = 'S' 
      and s.SORTEIO_ID = new.SORTEIO_ID; 
  end if; 
  
  return new; 
END; 
$$;


--
-- Name: func_trg_mv_sorteio_bilhetinho(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_mv_sorteio_bilhetinho() RETURNS trigger
    LANGUAGE plpgsql
    AS $$ 
DECLARE  
   cen01      char(3); 
   cen02      char(3); 
   cen03      char(3); 
   cen04      char(3); 
   cen05      char(3); 
   var        RECORD; 
   --varpalpite_ID D_INTEIRO; 
   --varbilhete_ID D_INTEIRO; 
   --val01      D_VALOR; 
   --val02      D_VALOR; 
   --val03      D_VALOR; 
   --val04      D_VALOR; 
   --val05      D_VALOR; 
   varcolocacao  varchar(30); 
   varfiltro     integer; 
begin 
  select e.filtro_banca from cad_extracao e 
  where e.extracao_id = new.extracao_id 
  into varfiltro; 


  -- Apenas para Bilhetinho 
  if (varfiltro = 1) then 
    if ((old.NUMEROS_SORTEADOS = '') and (new.NUMEROS_SORTEADOS <> '')) then 
      cen01 := substring(new.NUMEROS_SORTEADOS, 1, 3); 
      cen02 := substring(new.NUMEROS_SORTEADOS, 5, 3); 
      cen03 := substring(new.NUMEROS_SORTEADOS, 9, 3); 
      cen04 := substring(new.NUMEROS_SORTEADOS, 13, 3); 
      cen05 := substring(new.NUMEROS_SORTEADOS, 17, 3); 
   
      --Seta 1o. Pr\EAmio 
      for var in (select 
        p.BILHETINHO_PALPITES_ID as palpite_ID, p.BILHETINHO_ID as bilhete_ID, p.PREMIO_COLOCACAO_01 as val01 
      from MOV_BILHETINHO_SORT_PALPITE p 
      where (p.SORTEIO_ID = new.SORTEIO_ID) 
        and (p.PALPITE = var.cen01) 
        and (p.JOGOU_COLOCACAO_01 = 'S')) LOOP 
         -- palpite_ID, varbilhete_ID, :val01 do 


        update MOV_BILHETINHO_SORT_PALPITE b 
        set b.GANHOU_COLOCACAO_01 = 'S' 
        where b.BILHETINHO_PALPITES_ID = var.palpite_ID; 
   
        varcolocacao = ''; 
        select s.SORTEADO_COLOCACAO 
        from MOV_BILHETINHO_SORTEIO s 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID 
        into varcolocacao; 
         
        if (varcolocacao <> '') then 
          varcolocacao := varcolocacao || ',1'; 
        else 
          varcolocacao := '1'; 
        end if; 
        update MOV_BILHETINHO_SORTEIO s 
        set s.SORTEADO = 'S', 
            s.SORTEADO_COLOCACAO = varcolocacao, 
            s.SORTEADO_VALOR = s.SORTEADO_VALOR + var.val01 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID; 
      end loop; 
      --Seta 2o. Pr\EAmio 
      for var in select 
        p.BILHETINHO_PALPITES_ID as palpite_id, p.BILHETINHO_ID as bilhete_id, p.PREMIO_COLOCACAO_02 as val02 
      from MOV_BILHETINHO_SORT_PALPITE p 
      where (p.SORTEIO_ID = new.SORTEIO_ID) 
        and (p.PALPITE = varcen02) 
        and (p.JOGOU_COLOCACAO_02 = 'S') LOOP 
      -- into varpalpite_ID, varbilhete_ID, :val02 do 
       
        update MOV_BILHETINHO_SORT_PALPITE b 
        set b.GANHOU_COLOCACAO_02 = 'S' 
        where b.BILHETINHO_PALPITES_ID = var.palpite_ID; 
   
        varcolocacao = ''; 
        select s.SORTEADO_COLOCACAO 
        from MOV_BILHETINHO_SORTEIO s 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID 
        into varcolocacao; 
        if (varcolocacao <> '') then 
          varcolocacao := varcolocacao || ',2'; 
        else 
          varcolocacao := '2'; 
        end if; 
        update MOV_BILHETINHO_SORTEIO s 
        set s.SORTEADO = 'S', 
            s.SORTEADO_COLOCACAO = varcolocacao, 
            s.SORTEADO_VALOR = s.SORTEADO_VALOR + var.val02 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID; 
      end loop; 
      --Seta 3o. Pr\EAmio 
      for var in select 
        p.BILHETINHO_PALPITES_ID palpite_id, p.BILHETINHO_ID as bilhete_id, p.PREMIO_COLOCACAO_03 as val03 
      from MOV_BILHETINHO_SORT_PALPITE p 
      where (p.SORTEIO_ID = new.SORTEIO_ID) 
        and (p.PALPITE = varcen03) 
        and (p.JOGOU_COLOCACAO_03 = 'S') LOOP 
      -- into varpalpite_ID, varbilhete_ID, :val03 do 
       
        update MOV_BILHETINHO_SORT_PALPITE b 
        set b.GANHOU_COLOCACAO_03 = 'S' 
        where b.BILHETINHO_PALPITES_ID = var.palpite_ID; 
   
        varcolocacao := ''; 
        select s.SORTEADO_COLOCACAO 
        from MOV_BILHETINHO_SORTEIO s 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID 
        into varcolocacao; 
        if (varcolocacao <> '') then 
          varcolocacao := varcolocacao || ',3'; 
        else 
          varcolocacao := '3'; 
        end if; 


        update MOV_BILHETINHO_SORTEIO s 
        set s.SORTEADO = 'S', 
            s.SORTEADO_COLOCACAO = varcolocacao, 
            s.SORTEADO_VALOR = s.SORTEADO_VALOR + var.val03 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID; 
      end loop; 
      --Seta 4o. Pr\EAmio 
      for var in select 
        p.BILHETINHO_PALPITES_ID as palpite_id, p.BILHETINHO_ID as bilhete_id, p.PREMIO_COLOCACAO_04 as val04 
      from MOV_BILHETINHO_SORT_PALPITE p 
      where (p.SORTEIO_ID = new.SORTEIO_ID) 
        and (p.PALPITE = varcen04) 
        and (p.JOGOU_COLOCACAO_04 = 'S') LOOP 
      -- into varpalpite_ID, varbilhete_ID, :val04 do 
       
        update MOV_BILHETINHO_SORT_PALPITE b 
        set b.GANHOU_COLOCACAO_04 = 'S' 
        where b.BILHETINHO_PALPITES_ID = var.palpite_ID; 
   
        varcolocacao = ''; 
        select s.SORTEADO_COLOCACAO 
        from MOV_BILHETINHO_SORTEIO s 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID 
        into varcolocacao; 
        if (varcolocacao <> '') then 
           varcolocacao := varcolocacao || ',4'; 
        else 
          varcolocacao := '4'; 
        end if; 
        update MOV_BILHETINHO_SORTEIO s 
        set s.SORTEADO = 'S', 
            s.SORTEADO_COLOCACAO = varcolocacao, 
            s.SORTEADO_VALOR = s.SORTEADO_VALOR + var.val04 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID; 
      end loop; 
      --Seta 5o. Pr\EAmio 
      for var in select 
        p.BILHETINHO_PALPITES_ID as palpite_id, p.BILHETINHO_ID as bilhete_id, p.PREMIO_COLOCACAO_05 as val05 
      from MOV_BILHETINHO_SORT_PALPITE p 
      where (p.SORTEIO_ID = new.SORTEIO_ID) 
        and (p.PALPITE = varcen05) 
        and (p.JOGOU_COLOCACAO_05 = 'S') LOOP 
      -- into varpalpite_ID, varbilhete_ID, :val05 do 
       
        update MOV_BILHETINHO_SORT_PALPITE b 
        set b.GANHOU_COLOCACAO_05 = 'S' 
        where b.BILHETINHO_PALPITES_ID = var.palpite_ID; 
   
        varcolocacao := ''; 
        select s.SORTEADO_COLOCACAO 
        from MOV_BILHETINHO_SORTEIO s 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID 
        into varcolocacao; 
        if (varcolocacao <> '') then 
           varcolocacao := varcolocacao || ',5'; 
        else 
          varcolocacao := '5'; 
        end if; 
        update MOV_BILHETINHO_SORTEIO s 
        set s.SORTEADO = 'S', 
            s.SORTEADO_COLOCACAO = varcolocacao, 
            s.SORTEADO_VALOR = s.SORTEADO_VALOR + var.val05 
        where s.SORTEIO_ID = new.SORTEIO_ID 
          and s.BILHETINHO_ID = var.bilhete_ID; 
       end loop; 
    elseif ((old.NUMEROS_SORTEADOS <> '') and (new.NUMEROS_SORTEADOS = '')) then 
     
      --Inicializa 1o. pr\EAmio 
      update MOV_BILHETINHO_SORT_PALPITE b 
      set b.GANHOU_COLOCACAO_01 = 'N' 
      where b.GANHOU_COLOCACAO_01 = 'S' 
        and b.SORTEIO_ID = new.SORTEIO_ID; 
   
      --Inicializa 2o. pr\EAmio 
      update MOV_BILHETINHO_SORT_PALPITE b 
      set b.GANHOU_COLOCACAO_02 = 'N' 
      where b.GANHOU_COLOCACAO_02 = 'S' 
        and b.SORTEIO_ID = new.SORTEIO_ID; 
   
      --Inicializa 3o. pr\EAmio 
      update MOV_BILHETINHO_SORT_PALPITE b 
      set b.GANHOU_COLOCACAO_03 = 'N' 
      where b.GANHOU_COLOCACAO_03 = 'S' 
        and b.SORTEIO_ID = new.SORTEIO_ID; 
   
      --Inicializa 4o. pr\EAmio 
      update MOV_BILHETINHO_SORT_PALPITE b 
      set b.GANHOU_COLOCACAO_04 = 'N' 
      where b.GANHOU_COLOCACAO_04 = 'S' 
        and b.SORTEIO_ID = new.SORTEIO_ID; 
   
      --Inicializa 5o. pr\EAmio 
      update MOV_BILHETINHO_SORT_PALPITE b 
      set b.GANHOU_COLOCACAO_05 = 'N' 
      where b.GANHOU_COLOCACAO_05 = 'S' 
        and b.SORTEIO_ID = new.SORTEIO_ID; 
         
      --Todos os Bilhetes 
      update MOV_BILHETINHO_SORTEIO s 
      set s.SORTEADO = 'N', 
            s.SORTEADO_COLOCACAO = '', 
            s.SORTEADO_VALOR = 0 
      where s.SORTEADO = 'S' 
        and s.SORTEIO_ID = new.SORTEIO_ID; 
    end if; 
  end if; 
  
  return new; 
END; 
$$;


--
-- Name: func_trg_mv_sorteio_cria_novo_sorteio_aberto(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_mv_sorteio_cria_novo_sorteio_aberto() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    IF TG_OP = 'UPDATE' AND old.situacao = 'A' AND new.situacao = 'F' THEN
        PERFORM func_mantem_sorteios_abertos(new.extracao_id);
    END IF;

    IF TG_OP = 'DELETE' THEN
        RETURN old;
    END IF;
    RETURN new;
END;
$$;


--
-- Name: func_trg_mv_sorteio_lotinha(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_mv_sorteio_lotinha() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
    DECLARE  
       varfiltro     integer;
       varpremax     integer; 
       varnumerossorteados text;
	BEGIN
      select e.filtro_banca, e.premiacao_maxima from cad_extracao e 
      where e.extracao_id = new.extracao_id 
      into varfiltro, varpremax; 

      if (varfiltro = 4) then
        if (TG_OP = 'DELETE' or (TG_OP = 'UPDATE' and trim(new.NUMEROS_SORTEADOS) <> trim(old.NUMEROS_SORTEADOS))) then 
          --Todos os Bilhetes 
          update MOV_JB_SORTEIO 
          set SORTEADO = 'N', 
              SORTEADO_COLOCACAO = '', 
              SORTEADO_VALOR = 0 
          where SORTEIO_ID = new.SORTEIO_ID; 


          update MOV_JB_SORT_PALPITE 
          set GANHOU_COLOCACAO_01 = 'N', GANHOU_COLOCACAO_02 = 'N', GANHOU_COLOCACAO_03 = 'N', GANHOU_COLOCACAO_04 = 'N', GANHOU_COLOCACAO_05 = 'N',  
              GANHOU_COLOCACAO_06 = 'N', GANHOU_COLOCACAO_07 = 'N', GANHOU_COLOCACAO_08 = 'N', GANHOU_COLOCACAO_09 = 'N', GANHOU_COLOCACAO_10 = 'N' 
          where SORTEIO_ID = new.SORTEIO_ID;    
        end if;  


        if ((TG_OP = 'INSERT' and trim(new.NUMEROS_SORTEADOS) <> '') or 
            (TG_OP = 'UPDATE' and trim(new.NUMEROS_SORTEADOS) <> '' and trim(new.NUMEROS_SORTEADOS) <> trim(old.NUMEROS_SORTEADOS)))  then 
          
           select extraiDigitosDireitaArray(new.numeros_sorteados, 2) into varnumerossorteados;

            -- Nos jogos LOT , para a 1 posicao, verifica se o array de palpites contem os números sorteados;
            -- na implementação abaixo, o operador @> veririca se um array contem outro array 
            UPDATE mov_jb_sort_palpite 
             SET GANHOU_COLOCACAO_01 = 'S' 
            FROM cad_modalidade cmod, int_jogo ijog, mov_jb, 
                 string_to_array(replace(varnumerossorteados, ' ', ''), ',') arrsort
            WHERE cmod.jogo_id = ijog.jogo_id  AND mov_jb_sort_palpite.sorteio_id = new.sorteio_id and 
                  cmod.modalidade_id = mov_jb_sort_palpite.modalidade_id and mov_jb.jb_id = mov_jb_sort_palpite.jb_id and
                  mov_jb.cancelado = 'N' and mov_jb_sort_palpite.JOGOU_COLOCACAO_01 = 'S' and
                  trim(ijog.abreviacao) in ('LOT') and -- tirado ('SEN','QUI')
                  string_to_array(replace(palpite, ' ', ''), ',') @> arrsort; 
                            

           UPDATE MOV_JB_SORT_PALPITE 
           SET GANHOU_PREMIO_TOTAL =  
               (case when ganhou_colocacao_01 = 'S' then premio_colocacao_01 else 0 end) 
           FROM cad_modalidade cmod, int_jogo ijog  
           WHERE cmod.jogo_id = ijog.jogo_id 
             and cmod.modalidade_id = MOV_JB_SORT_PALPITE.modalidade_id 
             and MOV_JB_SORT_PALPITE.sorteio_id = new.sorteio_id 
             and (ganhou_colocacao_01 = 'S' or ganhou_colocacao_02 = 'S' or ganhou_colocacao_03 = 'S'); 
                  

           UPDATE MOV_JB_SORTEIO  
           SET SORTEADO = 'S', SORTEADO_COLOCACAO = w.colocacoes,  
               SORTEADO_VALOR = premio_total 
           FROM (SELECT jb_sorteio_id, string_agg(palpite || '', ',')  as palpites_sorteados,string_agg(colocacao || '', ',') as colocacoes, sum(premio) premio_total  
                FROM  
                ( select jb_sorteio_id, '01' as colocacao, palpite, premio_colocacao_01 as premio from mov_jb_sort_palpite p 
                  where p.sorteio_id = new.sorteio_id and GANHOU_COLOCACAO_01 = 'S') 
            
                  x group by x.jb_sorteio_id) w, 
                  cad_modalidade cmod, int_jogo ijog, mov_jb 
           WHERE cmod.jogo_id = ijog.jogo_id and cmod.modalidade_id = mov_jb_sorteio.modalidade_id and w.jb_sorteio_id = mov_jb_sorteio.jb_sorteio_id
             and mov_jb.jb_id = mov_jb_sorteio.jb_id and mov_jb.cancelado = 'N'; 
        end if; 
      end if;
  
      if (TG_OP = 'INSERT' or TG_OP = 'UPDATE') then 
         return new; 
      else 
         return old; 
      end if; 
	END;
$$;


--
-- Name: func_trg_mv_sorteio_qui_sen(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_mv_sorteio_qui_sen() RETURNS trigger
    LANGUAGE plpgsql
    AS $$ 
    DECLARE  
       varfiltro     integer;
       varpremax     integer; 
       varnumerossorteados text;
    begin 
      select e.filtro_banca, e.premiacao_maxima from cad_extracao e 
      where e.extracao_id = new.extracao_id 
      into varfiltro, varpremax; 

    if (varfiltro = 2 or varfiltro = 3) then
      -- Apenas para JB 
      if (TG_OP = 'DELETE' or (TG_OP = 'UPDATE' and trim(new.NUMEROS_SORTEADOS) <> trim(old.NUMEROS_SORTEADOS))) then 
        --Todos os Bilhetes 
        update MOV_JB_SORTEIO 
        set SORTEADO = 'N', 
            SORTEADO_COLOCACAO = '', 
            SORTEADO_VALOR = 0 
        where SORTEIO_ID = new.SORTEIO_ID; 


        update MOV_JB_SORT_PALPITE 
        set GANHOU_COLOCACAO_01 = 'N', GANHOU_COLOCACAO_02 = 'N', GANHOU_COLOCACAO_03 = 'N', GANHOU_COLOCACAO_04 = 'N', GANHOU_COLOCACAO_05 = 'N',  
            GANHOU_COLOCACAO_06 = 'N', GANHOU_COLOCACAO_07 = 'N', GANHOU_COLOCACAO_08 = 'N', GANHOU_COLOCACAO_09 = 'N', GANHOU_COLOCACAO_10 = 'N' 
        where SORTEIO_ID = new.SORTEIO_ID;    
      end if;  


      if ((TG_OP = 'INSERT' and trim(new.NUMEROS_SORTEADOS) <> '') or 
          (TG_OP = 'UPDATE' and trim(new.NUMEROS_SORTEADOS) <> '' and trim(new.NUMEROS_SORTEADOS) <> trim(old.NUMEROS_SORTEADOS)))  then 
          
           select extraiDigitosDireitaArray(new.numeros_sorteados, 2) into varnumerossorteados;

            -- Nos jogos QUI e SEN, para a 1 posicao, verifica se o array de palpites contem os números sorteados;
            -- na implementação abaixo, o operador @> veririca se um array contem outro array 
            UPDATE mov_jb_sort_palpite 
             SET GANHOU_COLOCACAO_01 = 'S' 
            FROM cad_modalidade cmod, int_jogo ijog, mov_jb, 
                 string_to_array(replace(varnumerossorteados, ' ', ''), ',') arrsort
            WHERE cmod.jogo_id = ijog.jogo_id  AND mov_jb_sort_palpite.sorteio_id = new.sorteio_id and 
                  cmod.modalidade_id = mov_jb_sort_palpite.modalidade_id and mov_jb.jb_id = mov_jb_sort_palpite.jb_id and
                  mov_jb.cancelado = 'N' and mov_jb_sort_palpite.JOGOU_COLOCACAO_01 = 'S' and
                  trim(ijog.abreviacao) in ('QUI', 'SEN') and
                  string_to_array(replace(palpite, ' ', ''), ',') @> arrsort; 
            
            -- Nos jogos QUI e SEN, para a 2 posicao, verifica se o array de palpites contem os números sorteados menos 1 de seus elementos;
            -- na implementação abaixo, o operador @> veririca se um array contem outro array, 
            -- e 'a' representa cada possivel index do array de resultados
            UPDATE mov_jb_sort_palpite 
             SET GANHOU_COLOCACAO_02 = 'S' 
            FROM cad_modalidade cmod, int_jogo ijog, mov_jb,
                 string_to_array(replace(varnumerossorteados, ' ', ''), ',') arrsort,
                 generate_series(1, 6) a  
            WHERE cmod.jogo_id = ijog.jogo_id  AND mov_jb_sort_palpite.sorteio_id = new.sorteio_id and 
                  cmod.modalidade_id = mov_jb_sort_palpite.modalidade_id and mov_jb.jb_id = mov_jb_sort_palpite.jb_id and
                  mov_jb.cancelado = 'N' and mov_jb_sort_palpite.JOGOU_COLOCACAO_02 = 'S' and GANHOU_COLOCACAO_01 = 'N' and
                  cmod.multiplicador_colocacao_02 > 0 and
                  ( trim(ijog.abreviacao) = 'SEN' or (trim(ijog.abreviacao) = 'QUI' and a <= 5)) and
                  string_to_array(replace(palpite, ' ', ''), ',') @> array_remove(arrsort, arrsort[a]) ;

            -- Nos jogos QUI e SEN, para a 3 posicao, verifica se o array de palpites contem os números sorteados menos dois de seus elementos
            -- na implementação abaixo, o operador @> veririca se um array contem outro array, 
            -- e 'a' e 'b' representa cada possivel dois index do array de resultados (sem repetição)            
            UPDATE mov_jb_sort_palpite 
             SET GANHOU_COLOCACAO_03 = 'S' 
            FROM cad_modalidade cmod, int_jogo ijog, mov_jb,
                 string_to_array(replace(varnumerossorteados, ' ', ''), ',') arrsort,
                 generate_series(1, 6) a, generate_series(1, 6) b  
            WHERE cmod.jogo_id = ijog.jogo_id  AND mov_jb_sort_palpite.sorteio_id = new.sorteio_id and 
                  cmod.modalidade_id = mov_jb_sort_palpite.modalidade_id and mov_jb.jb_id = mov_jb_sort_palpite.jb_id and
                  mov_jb.cancelado = 'N' and mov_jb_sort_palpite.JOGOU_COLOCACAO_03 = 'S' and  
                  GANHOU_COLOCACAO_02 = 'N' and GANHOU_COLOCACAO_01 = 'N' and b > a and cmod.multiplicador_colocacao_03 > 0 and
                  ( trim(ijog.abreviacao) = 'SEN' or (trim(ijog.abreviacao) = 'QUI' and a <= 5 and b <= 5)) and
                  string_to_array(replace(palpite, ' ', ''), ',') @> array_remove(array_remove(arrsort, arrsort[a]), arrsort[b]) ; 
                  

      UPDATE MOV_JB_SORT_PALPITE 
       SET GANHOU_PREMIO_TOTAL =  
        ((case when ganhou_colocacao_01 = 'S' then premio_colocacao_01 else 0 end)+  
         (case when ganhou_colocacao_02 = 'S' then premio_colocacao_02 else 0 end)+  
         (case when ganhou_colocacao_03 = 'S' then premio_colocacao_03 else 0 end)) 
       FROM cad_modalidade cmod, int_jogo ijog  
       WHERE cmod.jogo_id = ijog.jogo_id and cmod.modalidade_id = MOV_JB_SORT_PALPITE.modalidade_id and MOV_JB_SORT_PALPITE.sorteio_id = new.sorteio_id and (ganhou_colocacao_01 = 'S' or ganhou_colocacao_02 = 'S' or ganhou_colocacao_03 = 'S'); 
                  


       UPDATE MOV_JB_SORTEIO  
       SET SORTEADO = 'S', SORTEADO_COLOCACAO = w.colocacoes,  
           SORTEADO_VALOR = premio_total 
       FROM (SELECT jb_sorteio_id, string_agg(palpite || '', ',')  as palpites_sorteados,string_agg(colocacao || '', ',') as colocacoes, sum(premio) premio_total  
            FROM  
            (( select jb_sorteio_id, '01' as colocacao, palpite, premio_colocacao_01 as premio from mov_jb_sort_palpite p 
               where p.sorteio_id = new.sorteio_id and GANHOU_COLOCACAO_01 = 'S') union all 
             ( select jb_sorteio_id, '02' as colocacao, palpite, premio_colocacao_02 as premio from mov_jb_sort_palpite p 
               where p.sorteio_id = new.sorteio_id and GANHOU_COLOCACAO_02 = 'S') union all 
             ( select jb_sorteio_id, '03' as colocacao, palpite, premio_colocacao_03 as premio from mov_jb_sort_palpite p 
               where p.sorteio_id = new.sorteio_id and GANHOU_COLOCACAO_03 = 'S')) x group by x.jb_sorteio_id) w, 
             cad_modalidade cmod, int_jogo ijog, mov_jb 
       WHERE cmod.jogo_id = ijog.jogo_id and cmod.modalidade_id = mov_jb_sorteio.modalidade_id and w.jb_sorteio_id = mov_jb_sorteio.jb_sorteio_id
             and mov_jb.jb_id = mov_jb_sorteio.jb_id and mov_jb.cancelado = 'N'; 
      end if; 
    end if;
  
      if (TG_OP = 'INSERT' or TG_OP = 'UPDATE') then 
         return new; 
      else 
         return old; 
      end if; 
    END; 
    $$;


--
-- Name: func_trg_mv_sorteio_regular(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_mv_sorteio_regular() RETURNS trigger
    LANGUAGE plpgsql
    AS $$ 
    DECLARE  
       varfiltro     integer;
       varpremax     integer;
       varnumerossorteados text; 
    begin 
      select e.filtro_banca, e.premiacao_maxima from cad_extracao e 
      where e.extracao_id = new.extracao_id 
      into varfiltro, varpremax; 

    if (varfiltro = 1) then
      -- Apenas para JB 
      if (TG_OP = 'DELETE' or (TG_OP = 'UPDATE' and trim(new.NUMEROS_SORTEADOS) <> trim(old.NUMEROS_SORTEADOS))) then 
        --Todos os Bilhetes 
        update MOV_JB_SORTEIO 
        set SORTEADO = 'N', 
            SORTEADO_COLOCACAO = '', 
            SORTEADO_VALOR = 0 
        where SORTEIO_ID = new.SORTEIO_ID; 


        update MOV_JB_SORT_PALPITE 
        set GANHOU_COLOCACAO_01 = 'N', GANHOU_COLOCACAO_02 = 'N', GANHOU_COLOCACAO_03 = 'N', GANHOU_COLOCACAO_04 = 'N', GANHOU_COLOCACAO_05 = 'N',  
            GANHOU_COLOCACAO_06 = 'N', GANHOU_COLOCACAO_07 = 'N', GANHOU_COLOCACAO_08 = 'N', GANHOU_COLOCACAO_09 = 'N', GANHOU_COLOCACAO_10 = 'N' 
        where SORTEIO_ID = new.SORTEIO_ID;    
      end if;  


      if ((TG_OP = 'INSERT' and trim(new.NUMEROS_SORTEADOS) <> '') or 
          (TG_OP = 'UPDATE' and trim(new.NUMEROS_SORTEADOS) <> '' and trim(new.NUMEROS_SORTEADOS) <> trim(old.NUMEROS_SORTEADOS)))  then 
       
       select extraiDigitosDireitaArray(new.numeros_sorteados, 4) into varnumerossorteados;
  
       FOR i IN 1..10 LOOP 
            UPDATE mov_jb_sort_palpite 
             SET GANHOU_COLOCACAO_01 = CASE WHEN (nsorteado.nr = 1 and GANHOU_COLOCACAO_01='N') THEN 'S' ELSE GANHOU_COLOCACAO_01 END, 
                 GANHOU_COLOCACAO_02 = CASE WHEN (nsorteado.nr = 2 and GANHOU_COLOCACAO_02='N') THEN 'S' ELSE GANHOU_COLOCACAO_02 END, 
                 GANHOU_COLOCACAO_03 = CASE WHEN (nsorteado.nr = 3 and GANHOU_COLOCACAO_03='N') THEN 'S' ELSE GANHOU_COLOCACAO_03 END, 
                 GANHOU_COLOCACAO_04 = CASE WHEN (nsorteado.nr = 4 and GANHOU_COLOCACAO_04='N') THEN 'S' ELSE GANHOU_COLOCACAO_04 END, 
                 GANHOU_COLOCACAO_05 = CASE WHEN (nsorteado.nr = 5 and GANHOU_COLOCACAO_05='N') THEN 'S' ELSE GANHOU_COLOCACAO_05 END, 
                 GANHOU_COLOCACAO_06 = CASE WHEN (nsorteado.nr = 6 and GANHOU_COLOCACAO_06='N') THEN 'S' ELSE GANHOU_COLOCACAO_06 END, 
                 GANHOU_COLOCACAO_07 = CASE WHEN (nsorteado.nr = 7 and GANHOU_COLOCACAO_07='N') THEN 'S' ELSE GANHOU_COLOCACAO_07 END, 
                 GANHOU_COLOCACAO_08 = CASE WHEN (nsorteado.nr = 8 and GANHOU_COLOCACAO_08='N') THEN 'S' ELSE GANHOU_COLOCACAO_08 END, 
                 GANHOU_COLOCACAO_09 = CASE WHEN (nsorteado.nr = 9 and GANHOU_COLOCACAO_09='N') THEN 'S' ELSE GANHOU_COLOCACAO_09 END, 
                 GANHOU_COLOCACAO_10 = CASE WHEN (nsorteado.nr = 10 and GANHOU_COLOCACAO_10='N') THEN 'S' ELSE GANHOU_COLOCACAO_10 END 
            FROM (select t.elem, igrub.grupo, row_number() OVER () as nr 
                    from (select trim(regexp_split_to_table(varnumerossorteados, ',')) as elem) t, int_grupo igrub  
                    where substring(t.elem from 3 FOR 2)::int4 = igrub.final_grupo_id) nsorteado, 
                 cad_modalidade cmod, int_jogo ijog, mov_jb 
            where cmod.jogo_id = ijog.jogo_id  AND mov_jb_sort_palpite.sorteio_id = new.sorteio_id and cmod.modalidade_id = mov_jb_sort_palpite.modalidade_id AND 
                  mov_jb.jb_id = mov_jb_sort_palpite.jb_id and mov_jb.cancelado = 'N' and 
                  (array[JOGOU_COLOCACAO_01,JOGOU_COLOCACAO_02,JOGOU_COLOCACAO_03,JOGOU_COLOCACAO_04,JOGOU_COLOCACAO_05, 
                      JOGOU_COLOCACAO_06,JOGOU_COLOCACAO_07,JOGOU_COLOCACAO_08,JOGOU_COLOCACAO_09,JOGOU_COLOCACAO_10])[nsorteado.nr] = 'S' AND 
                  (array[GANHOU_COLOCACAO_01,GANHOU_COLOCACAO_02,GANHOU_COLOCACAO_03,GANHOU_COLOCACAO_04,GANHOU_COLOCACAO_05, 
                     GANHOU_COLOCACAO_06,GANHOU_COLOCACAO_07,GANHOU_COLOCACAO_08,GANHOU_COLOCACAO_09,GANHOU_COLOCACAO_10])[nsorteado.nr ] = 'N' AND  
                  ((trim(ijog.abreviacao) = 'M' and nsorteado.elem = mov_jb_sort_palpite.palpite::text) 
                   or (trim(ijog.abreviacao) = 'MINST' and nsorteado.elem = mov_jb_sort_palpite.palpite::text)
                   or (trim(ijog.abreviacao) = 'CINST' and substring(nsorteado.elem from 2 FOR 3) = mov_jb_sort_palpite.palpite::text)
                   or (trim(ijog.abreviacao) = 'DINST' and substring(nsorteado.elem from 3 FOR 2) = mov_jb_sort_palpite.palpite::text)
                   or (trim(ijog.abreviacao) = 'GINST' and nsorteado.grupo::text = mov_jb_sort_palpite.palpite::text)   
                   or (trim(ijog.abreviacao) = 'MB' and nsorteado.elem = mov_jb_sort_palpite.palpite::text)
                   or (trim(ijog.abreviacao) = 'MBP' and nsorteado.elem = mov_jb_sort_palpite.palpite::text)
                   or (trim(ijog.abreviacao) = 'C' and substring(nsorteado.elem from 2 FOR 3) = mov_jb_sort_palpite.palpite::text) 
                   or (trim(ijog.abreviacao) = 'D' and substring(nsorteado.elem from 3 FOR 2) = mov_jb_sort_palpite.palpite::text) 
                   or (trim(ijog.abreviacao) = 'G' and nsorteado.grupo::text =  mov_jb_sort_palpite.palpite::text) 
                   or (ijog.jogo_id = 1 and substring(nsorteado.elem from 2 FOR 3) = mov_jb_sort_palpite.palpite::text) );  
                   -- bilhetinho deve ser verificado como uma centena, e possui o jogo_id = 1  

            -- A verificação de grupo combo deve ser feita separadamente, por existem entradas no formato '-123' para alguns resultados calculados
            UPDATE mov_jb_sort_palpite 
             SET GANHOU_COLOCACAO_01 = CASE WHEN (nsorteado.nr = 1 and GANHOU_COLOCACAO_01='N') THEN 'S' ELSE GANHOU_COLOCACAO_01 END, 
                 GANHOU_COLOCACAO_02 = CASE WHEN (nsorteado.nr = 2 and GANHOU_COLOCACAO_02='N') THEN 'S' ELSE GANHOU_COLOCACAO_02 END, 
                 GANHOU_COLOCACAO_03 = CASE WHEN (nsorteado.nr = 3 and GANHOU_COLOCACAO_03='N') THEN 'S' ELSE GANHOU_COLOCACAO_03 END, 
                 GANHOU_COLOCACAO_04 = CASE WHEN (nsorteado.nr = 4 and GANHOU_COLOCACAO_04='N') THEN 'S' ELSE GANHOU_COLOCACAO_04 END, 
                 GANHOU_COLOCACAO_05 = CASE WHEN (nsorteado.nr = 5 and GANHOU_COLOCACAO_05='N') THEN 'S' ELSE GANHOU_COLOCACAO_05 END, 
                 GANHOU_COLOCACAO_06 = CASE WHEN (nsorteado.nr = 6 and GANHOU_COLOCACAO_06='N') THEN 'S' ELSE GANHOU_COLOCACAO_06 END, 
                 GANHOU_COLOCACAO_07 = CASE WHEN (nsorteado.nr = 7 and GANHOU_COLOCACAO_07='N') THEN 'S' ELSE GANHOU_COLOCACAO_07 END, 
                 GANHOU_COLOCACAO_08 = CASE WHEN (nsorteado.nr = 8 and GANHOU_COLOCACAO_08='N') THEN 'S' ELSE GANHOU_COLOCACAO_08 END, 
                 GANHOU_COLOCACAO_09 = CASE WHEN (nsorteado.nr = 9 and GANHOU_COLOCACAO_09='N') THEN 'S' ELSE GANHOU_COLOCACAO_09 END, 
                 GANHOU_COLOCACAO_10 = CASE WHEN (nsorteado.nr = 10 and GANHOU_COLOCACAO_10='N') THEN 'S' ELSE GANHOU_COLOCACAO_10 END 
            FROM (select t.elem, igrub.grupo, igrua.grupo||'x'||igrub.grupo as gcomb, row_number() OVER () as nr 
                    from (select trim(regexp_split_to_table(varnumerossorteados, ',')) as elem) t,  int_grupo igrua, int_grupo igrub  
                    where substring(t.elem from 1 FOR 2)::int4 = igrua.final_grupo_id  and substring(t.elem from 3 FOR 2)::int4 = igrub.final_grupo_id) nsorteado, 
                 cad_modalidade cmod, int_jogo ijog, mov_jb 
            where cmod.jogo_id = ijog.jogo_id  AND mov_jb_sort_palpite.sorteio_id = new.sorteio_id and cmod.modalidade_id = mov_jb_sort_palpite.modalidade_id AND 
                  mov_jb.jb_id = mov_jb_sort_palpite.jb_id and mov_jb.cancelado = 'N' and 
                  (array[JOGOU_COLOCACAO_01,JOGOU_COLOCACAO_02,JOGOU_COLOCACAO_03,JOGOU_COLOCACAO_04,JOGOU_COLOCACAO_05, 
                      JOGOU_COLOCACAO_06,JOGOU_COLOCACAO_07,JOGOU_COLOCACAO_08,JOGOU_COLOCACAO_09,JOGOU_COLOCACAO_10])[nsorteado.nr] = 'S' AND 
                  (array[GANHOU_COLOCACAO_01,GANHOU_COLOCACAO_02,GANHOU_COLOCACAO_03,GANHOU_COLOCACAO_04,GANHOU_COLOCACAO_05, 
                     GANHOU_COLOCACAO_06,GANHOU_COLOCACAO_07,GANHOU_COLOCACAO_08,GANHOU_COLOCACAO_09,GANHOU_COLOCACAO_10])[nsorteado.nr ] = 'N' AND  
                   (trim(ijog.abreviacao) = 'GCOMB' and nsorteado.gcomb =  mov_jb_sort_palpite.palpite::text) ; 
        END LOOP; 
      
       FOR i IN 1..2 LOOP 
           UPDATE mov_jb_sort_palpite 
             SET GANHOU_COLOCACAO_01 = CASE WHEN (opt.a = 1 and GANHOU_COLOCACAO_01 = 'N') THEN 'S'  
                                            WHEN (opt.b = 1 and GANHOU_COLOCACAO_01 = 'N') THEN 'S' ELSE GANHOU_COLOCACAO_01 END, 
             GANHOU_COLOCACAO_02 = CASE WHEN (opt.a = 2 and GANHOU_COLOCACAO_02 = 'N') THEN 'S'  
                                        WHEN (opt.b = 2 and GANHOU_COLOCACAO_02 = 'N') THEN 'S' ELSE GANHOU_COLOCACAO_02 END, 
             GANHOU_COLOCACAO_03 = CASE WHEN (opt.a = 3 and GANHOU_COLOCACAO_03 = 'N') THEN 'S'  
                                        WHEN (opt.b = 3 and GANHOU_COLOCACAO_03 = 'N') THEN 'S' ELSE GANHOU_COLOCACAO_03 END, 
             GANHOU_COLOCACAO_04 = CASE WHEN (opt.a = 4 and GANHOU_COLOCACAO_04 = 'N') THEN 'S'  
                                        WHEN (opt.b = 4 and GANHOU_COLOCACAO_04 = 'N') THEN 'S' ELSE GANHOU_COLOCACAO_04 END, 
             GANHOU_COLOCACAO_05 = CASE WHEN (opt.a = 5 and GANHOU_COLOCACAO_05 = 'N') THEN 'S'  
                                        WHEN (opt.b = 5 and GANHOU_COLOCACAO_05 = 'N') THEN 'S' ELSE GANHOU_COLOCACAO_05 END, 
             GANHOU_COLOCACAO_06 = CASE WHEN (opt.a = 6 and GANHOU_COLOCACAO_06 = 'N') THEN 'S'  
                                        WHEN (opt.b = 6 and GANHOU_COLOCACAO_06 = 'N') THEN 'S' ELSE GANHOU_COLOCACAO_06 END, 
             GANHOU_COLOCACAO_07 = CASE WHEN (opt.a = 7 and GANHOU_COLOCACAO_07 = 'N') THEN 'S'  
                                        WHEN (opt.b = 7 and GANHOU_COLOCACAO_07 = 'N') THEN 'S' ELSE GANHOU_COLOCACAO_07 END, 
             GANHOU_COLOCACAO_08 = CASE WHEN (opt.a = 8 and GANHOU_COLOCACAO_08 = 'N') THEN 'S'  
                                        WHEN (opt.b = 8 and GANHOU_COLOCACAO_08 = 'N') THEN 'S' ELSE GANHOU_COLOCACAO_08 END, 
             GANHOU_COLOCACAO_09 = CASE WHEN (opt.a = 9 and GANHOU_COLOCACAO_09 = 'N') THEN 'S'  
                                        WHEN (opt.b = 9 and GANHOU_COLOCACAO_09 = 'N') THEN 'S' ELSE GANHOU_COLOCACAO_09 END, 
             GANHOU_COLOCACAO_10 = CASE WHEN (opt.a = 10 and GANHOU_COLOCACAO_10 = 'N') THEN 'S'  
                                        WHEN (opt.b = 10 and GANHOU_COLOCACAO_10 = 'N') THEN 'S' ELSE GANHOU_COLOCACAO_10 END 
           FROM (select a, b, x, substring(trim(x[a]),3,2)||'x'||substring(trim(x[b]),3,2) as num, igrua.grupo||'x'||igrub.grupo as gru  
             from generate_series(1,varpremax) a , generate_series(1,varpremax) b, string_to_array(varnumerossorteados, ',') x, 
                  int_grupo igrua, int_grupo igrub 
             where a <> b and substring(trim(x[a]),3,2)::int4 = igrua.final_grupo_id and substring(trim(x[b]),3,2)::int4 = igrub.final_grupo_id and    
                   (((a between 1 and 5) and (b between 1 and 5)) or ((a between 6 and 10) and (b between 6 and 10))) ) opt, 
                cad_modalidade cmod, int_jogo ijog, mov_jb 
          WHERE cmod.jogo_id = ijog.jogo_id and cmod.modalidade_id = mov_jb_sort_palpite.modalidade_id  AND mov_jb_sort_palpite.sorteio_id = new.sorteio_id AND 
                mov_jb.jb_id = mov_jb_sort_palpite.jb_id and mov_jb.cancelado = 'N' and 
                (array[JOGOU_COLOCACAO_01,JOGOU_COLOCACAO_02,JOGOU_COLOCACAO_03,JOGOU_COLOCACAO_04,JOGOU_COLOCACAO_05, 
                     JOGOU_COLOCACAO_06,JOGOU_COLOCACAO_07,JOGOU_COLOCACAO_08,JOGOU_COLOCACAO_09,JOGOU_COLOCACAO_10])[opt.a] = 'S' AND  
                 (array[JOGOU_COLOCACAO_01,JOGOU_COLOCACAO_02,JOGOU_COLOCACAO_03,JOGOU_COLOCACAO_04,JOGOU_COLOCACAO_05, 
                     JOGOU_COLOCACAO_06,JOGOU_COLOCACAO_07,JOGOU_COLOCACAO_08,JOGOU_COLOCACAO_09,JOGOU_COLOCACAO_10])[opt.b] = 'S' AND 
                (array[GANHOU_COLOCACAO_01,GANHOU_COLOCACAO_02,GANHOU_COLOCACAO_03,GANHOU_COLOCACAO_04,GANHOU_COLOCACAO_05, 
                     GANHOU_COLOCACAO_06,GANHOU_COLOCACAO_07,GANHOU_COLOCACAO_08,GANHOU_COLOCACAO_09,GANHOU_COLOCACAO_10])[opt.a] = 'N' AND  
                (array[GANHOU_COLOCACAO_01,GANHOU_COLOCACAO_02,GANHOU_COLOCACAO_03,GANHOU_COLOCACAO_04,GANHOU_COLOCACAO_05, 
                     GANHOU_COLOCACAO_06,GANHOU_COLOCACAO_07,GANHOU_COLOCACAO_08,GANHOU_COLOCACAO_09,GANHOU_COLOCACAO_10])[opt.b] = 'N' AND  
                ( 
                (trim(ijog.abreviacao) = 'DD' and lower(mov_jb_sort_palpite.palpite::text) = opt.num ) or 
                (trim(ijog.abreviacao) = 'DG1/5' and lower(mov_jb_sort_palpite.palpite::text) = opt.gru ) or  
                (trim(ijog.abreviacao) = 'DG1/2' and lower(mov_jb_sort_palpite.palpite::text) = opt.gru and (opt.a = (opt.b-1) or opt.b = (opt.a-1))) or  
                (trim(ijog.abreviacao) = 'PS1/2' and lower(mov_jb_sort_palpite.palpite::text) = opt.gru and opt.a = (opt.b-1)) or  
                (trim(ijog.abreviacao) = 'PS1/5' and lower(mov_jb_sort_palpite.palpite::text) = opt.gru and (opt.a = 1 or opt.a = 6)) ); 
       END LOOP;  
      
       UPDATE mov_jb_sort_palpite 
         SET  
          GANHOU_COLOCACAO_01 = CASE WHEN (opt.a = 1 or opt.b = 1 or opt.c = 1) THEN 'S' ELSE GANHOU_COLOCACAO_01 END, 
          GANHOU_COLOCACAO_02 = CASE WHEN (opt.a = 2 or opt.b = 2 or opt.c = 2) THEN 'S' ELSE GANHOU_COLOCACAO_02 END, 
          GANHOU_COLOCACAO_03 = CASE WHEN (opt.a = 3 or opt.b = 3 or opt.c = 3) THEN 'S' ELSE GANHOU_COLOCACAO_03 END, 
          GANHOU_COLOCACAO_04 = CASE WHEN (opt.a = 4 or opt.b = 4 or opt.c = 4) THEN 'S' ELSE GANHOU_COLOCACAO_04 END, 
          GANHOU_COLOCACAO_05 = CASE WHEN (opt.a = 5 or opt.b = 5 or opt.c = 5) THEN 'S' ELSE GANHOU_COLOCACAO_05 END, 
          GANHOU_COLOCACAO_06 = CASE WHEN (opt.a = 6 or opt.b = 6 or opt.c = 6) THEN 'S' ELSE GANHOU_COLOCACAO_06 END, 
          GANHOU_COLOCACAO_07 = CASE WHEN (opt.a = 7 or opt.b = 7 or opt.c = 7) THEN 'S' ELSE GANHOU_COLOCACAO_07 END, 
          GANHOU_COLOCACAO_08 = CASE WHEN (opt.a = 8 or opt.b = 8 or opt.c = 8) THEN 'S' ELSE GANHOU_COLOCACAO_08 END, 
          GANHOU_COLOCACAO_09 = CASE WHEN (opt.a = 9 or opt.b = 9 or opt.c = 9) THEN 'S' ELSE GANHOU_COLOCACAO_09 END, 
          GANHOU_COLOCACAO_10 = CASE WHEN (opt.a = 10 or opt.b = 10 or opt.c = 10) THEN 'S' ELSE GANHOU_COLOCACAO_10 END 
       FROM (select a, b, c, x, substring(trim(x[a]),3,2)||'x'||substring(trim(x[b]),3,2)||'x'||substring(trim(x[c]),3,2) as num, 
                    igrua.grupo||'x'||igrub.grupo||'x'||igruc.grupo as gru  
             from generate_series(1,varpremax) a , generate_series(1,varpremax) b, generate_series(1,varpremax) c, string_to_array(varnumerossorteados, ',') x, 
                  int_grupo igrua, int_grupo igrub, int_grupo igruc  
              where a <> b and b <> c and a <> c and  substring(trim(x[a]),3,2)::int4 = igrua.final_grupo_id and  
                     substring(trim(x[b]),3,2)::int4 = igrub.final_grupo_id and substring(trim(x[c]),3,2)::int4 = igruc.final_grupo_id  and    
                   (((a between 1 and 5) and (b between 1 and 5) and (c between 1 and 5)) or 
                    ((a between 6 and 10) and (b between 6 and 10) and (c between 6 and 10)) ) ) opt,  
           cad_modalidade cmod, int_jogo ijog, mov_jb 
      WHERE  cmod.jogo_id = ijog.jogo_id and cmod.modalidade_id = mov_jb_sort_palpite.modalidade_id  and mov_jb_sort_palpite.sorteio_id = new.sorteio_id and 
             mov_jb.jb_id = mov_jb_sort_palpite.jb_id and mov_jb.cancelado = 'N' and 
            (array[JOGOU_COLOCACAO_01,JOGOU_COLOCACAO_02,JOGOU_COLOCACAO_03,JOGOU_COLOCACAO_04,JOGOU_COLOCACAO_05, 
                 JOGOU_COLOCACAO_06,JOGOU_COLOCACAO_07,JOGOU_COLOCACAO_08,JOGOU_COLOCACAO_09,JOGOU_COLOCACAO_10])[opt.a] = 'S' and  
             (array[JOGOU_COLOCACAO_01,JOGOU_COLOCACAO_02,JOGOU_COLOCACAO_03,JOGOU_COLOCACAO_04,JOGOU_COLOCACAO_05, 
                 JOGOU_COLOCACAO_06,JOGOU_COLOCACAO_07,JOGOU_COLOCACAO_08,JOGOU_COLOCACAO_09,JOGOU_COLOCACAO_10])[opt.b] = 'S' AND  
             (array[JOGOU_COLOCACAO_01,JOGOU_COLOCACAO_02,JOGOU_COLOCACAO_03,JOGOU_COLOCACAO_04,JOGOU_COLOCACAO_05, 
                 JOGOU_COLOCACAO_06,JOGOU_COLOCACAO_07,JOGOU_COLOCACAO_08,JOGOU_COLOCACAO_09,JOGOU_COLOCACAO_10])[opt.c] = 'S' AND  
            ( 
            (trim(ijog.abreviacao) = 'TD' and lower(mov_jb_sort_palpite.palpite::text) = opt.num ) or 
            (trim(ijog.abreviacao) = 'TG1/5' and lower(mov_jb_sort_palpite.palpite::text) = opt.gru ) or
            (trim(ijog.abreviacao) = 'TG1/3' and lower(mov_jb_sort_palpite.palpite::text) = opt.gru and 
             ((opt.a = (opt.b-1) and opt.a = (opt.c-2)) or (opt.a = (opt.c-1) and opt.a = (opt.b-2)) or 
              (opt.b = (opt.a-1) and opt.b = (opt.c-2)) or (opt.b = (opt.c-1) and opt.b = (opt.a-2)) or 
              (opt.c = (opt.a-1) and opt.c = (opt.b-2)) or (opt.c = (opt.b-1) and opt.c = (opt.a-2))
             ))
            ); 
           
       UPDATE mov_jb_sort_palpite 
         SET  
          GANHOU_COLOCACAO_01 = CASE WHEN (opt.a = 1 or opt.b = 1 or opt.c = 1) THEN 'S' ELSE GANHOU_COLOCACAO_01 END, 
          GANHOU_COLOCACAO_02 = CASE WHEN (opt.a = 2 or opt.b = 2 or opt.c = 2) THEN 'S' ELSE GANHOU_COLOCACAO_02 END, 
          GANHOU_COLOCACAO_03 = CASE WHEN (opt.a = 3 or opt.b = 3 or opt.c = 3) THEN 'S' ELSE GANHOU_COLOCACAO_03 END, 
          GANHOU_COLOCACAO_04 = CASE WHEN (opt.a = 4 or opt.b = 4 or opt.c = 4) THEN 'S' ELSE GANHOU_COLOCACAO_04 END, 
          GANHOU_COLOCACAO_05 = CASE WHEN (opt.a = 5 or opt.b = 5 or opt.c = 5) THEN 'S' ELSE GANHOU_COLOCACAO_05 END, 
          GANHOU_COLOCACAO_06 = CASE WHEN (opt.a = 6 or opt.b = 6 or opt.c = 6) THEN 'S' ELSE GANHOU_COLOCACAO_06 END, 
          GANHOU_COLOCACAO_07 = CASE WHEN (opt.a = 7 or opt.b = 7 or opt.c = 7) THEN 'S' ELSE GANHOU_COLOCACAO_07 END, 
          GANHOU_COLOCACAO_08 = CASE WHEN (opt.a = 8 or opt.b = 8 or opt.c = 8) THEN 'S' ELSE GANHOU_COLOCACAO_08 END, 
          GANHOU_COLOCACAO_09 = CASE WHEN (opt.a = 9 or opt.b = 9 or opt.c = 9) THEN 'S' ELSE GANHOU_COLOCACAO_09 END, 
          GANHOU_COLOCACAO_10 = CASE WHEN (opt.a = 10 or opt.b = 10 or opt.c = 10) THEN 'S' ELSE GANHOU_COLOCACAO_10 END 
       FROM (select a, b, c, x, substring(trim(x[a]),3,2)||'x'||substring(trim(x[b]),3,2)||'x'||substring(trim(x[c]),3,2) as num, 
                    igrua.grupo||'x'||igrub.grupo||'x'||igruc.grupo as gru  
             from generate_series(1,varpremax) a , generate_series(1,varpremax) b, generate_series(1,varpremax) c, string_to_array(varnumerossorteados, ',') x, 
                  int_grupo igrua, int_grupo igrub, int_grupo igruc  
              where a <> b and b <> c and a <> c and  substring(trim(x[a]),3,2)::int4 = igrua.final_grupo_id and  
                     substring(trim(x[b]),3,2)::int4 = igrub.final_grupo_id and substring(trim(x[c]),3,2)::int4 = igruc.final_grupo_id  and    
                   (((a between 1 and 10) and (b between 1 and 10) and (c between 1 and 10)))) opt,  
           cad_modalidade cmod, int_jogo ijog, mov_jb 
      WHERE  cmod.jogo_id = ijog.jogo_id and cmod.modalidade_id = mov_jb_sort_palpite.modalidade_id  and mov_jb_sort_palpite.sorteio_id = new.sorteio_id and 
             mov_jb.jb_id = mov_jb_sort_palpite.jb_id and mov_jb.cancelado = 'N' and 
            (array[JOGOU_COLOCACAO_01,JOGOU_COLOCACAO_02,JOGOU_COLOCACAO_03,JOGOU_COLOCACAO_04,JOGOU_COLOCACAO_05, 
                 JOGOU_COLOCACAO_06,JOGOU_COLOCACAO_07,JOGOU_COLOCACAO_08,JOGOU_COLOCACAO_09,JOGOU_COLOCACAO_10])[opt.a] = 'S' and  
             (array[JOGOU_COLOCACAO_01,JOGOU_COLOCACAO_02,JOGOU_COLOCACAO_03,JOGOU_COLOCACAO_04,JOGOU_COLOCACAO_05, 
                 JOGOU_COLOCACAO_06,JOGOU_COLOCACAO_07,JOGOU_COLOCACAO_08,JOGOU_COLOCACAO_09,JOGOU_COLOCACAO_10])[opt.b] = 'S' AND  
             (array[JOGOU_COLOCACAO_01,JOGOU_COLOCACAO_02,JOGOU_COLOCACAO_03,JOGOU_COLOCACAO_04,JOGOU_COLOCACAO_05, 
                 JOGOU_COLOCACAO_06,JOGOU_COLOCACAO_07,JOGOU_COLOCACAO_08,JOGOU_COLOCACAO_09,JOGOU_COLOCACAO_10])[opt.c] = 'S' AND  
            ( trim(ijog.abreviacao) = 'TG1/10' and lower(mov_jb_sort_palpite.palpite::text) = opt.gru );    

       FOR i IN 1..10 LOOP
           UPDATE mov_jb_sort_palpite 
             SET  
              GANHOU_COLOCACAO_01 = CASE WHEN (opt.k = 1 or opt.q = 1 or opt.p = 1) THEN 'S' ELSE GANHOU_COLOCACAO_01 END, 
              GANHOU_COLOCACAO_02 = CASE WHEN (opt.k = 2 or opt.q = 2 or opt.p = 2) THEN 'S' ELSE GANHOU_COLOCACAO_02 END, 
              GANHOU_COLOCACAO_03 = CASE WHEN (opt.k = 3 or opt.q = 3 or opt.p = 3) THEN 'S' ELSE GANHOU_COLOCACAO_03 END, 
              GANHOU_COLOCACAO_04 = CASE WHEN (opt.k = 4 or opt.q = 4 or opt.p = 4) THEN 'S' ELSE GANHOU_COLOCACAO_04 END, 
              GANHOU_COLOCACAO_05 = CASE WHEN (opt.k = 5 or opt.q = 5 or opt.p = 5) THEN 'S' ELSE GANHOU_COLOCACAO_05 END, 
              GANHOU_COLOCACAO_06 = CASE WHEN (opt.k = 6 or opt.q = 6 or opt.p = 6) THEN 'S' ELSE GANHOU_COLOCACAO_06 END, 
              GANHOU_COLOCACAO_07 = CASE WHEN (opt.k = 7 or opt.q = 7 or opt.p = 7) THEN 'S' ELSE GANHOU_COLOCACAO_07 END, 
              GANHOU_COLOCACAO_08 = CASE WHEN (opt.k = 8 or opt.q = 8 or opt.p = 8) THEN 'S' ELSE GANHOU_COLOCACAO_08 END, 
              GANHOU_COLOCACAO_09 = CASE WHEN (opt.k = 9 or opt.q = 9 or opt.p = 9) THEN 'S' ELSE GANHOU_COLOCACAO_09 END, 
              GANHOU_COLOCACAO_10 = CASE WHEN (opt.k = 10 or opt.q = 10 or opt.p = 10) THEN 'S' ELSE GANHOU_COLOCACAO_10 END
           FROM (select a, b, c, k, q, p, x, substring(trim(x[k]),a,2)||'x'||substring(trim(x[q]),b,2)||'x'||substring(trim(x[p]),c,2) as num
                 from generate_series(1,3) a , generate_series(1,3) b, generate_series(1,3) c, 
                       generate_series(1,varpremax) k, generate_series(1,varpremax) q, generate_series(1,varpremax) p, 
                       string_to_array(varnumerossorteados, ',') x ) opt,  
               cad_modalidade cmod, int_jogo ijog, mov_jb 
          WHERE  cmod.jogo_id = ijog.jogo_id and cmod.modalidade_id = mov_jb_sort_palpite.modalidade_id  and mov_jb_sort_palpite.sorteio_id = new.sorteio_id and 
                 mov_jb.jb_id = mov_jb_sort_palpite.jb_id and mov_jb.cancelado = 'N' and 
                (array[JOGOU_COLOCACAO_01,JOGOU_COLOCACAO_02,JOGOU_COLOCACAO_03,JOGOU_COLOCACAO_04,JOGOU_COLOCACAO_05, 
                     JOGOU_COLOCACAO_06,JOGOU_COLOCACAO_07,JOGOU_COLOCACAO_08,JOGOU_COLOCACAO_09,JOGOU_COLOCACAO_10])[opt.k] = 'S' AND 
                (array[JOGOU_COLOCACAO_01,JOGOU_COLOCACAO_02,JOGOU_COLOCACAO_03,JOGOU_COLOCACAO_04,JOGOU_COLOCACAO_05, 
                     JOGOU_COLOCACAO_06,JOGOU_COLOCACAO_07,JOGOU_COLOCACAO_08,JOGOU_COLOCACAO_09,JOGOU_COLOCACAO_10])[opt.q] = 'S' AND  
                (array[JOGOU_COLOCACAO_01,JOGOU_COLOCACAO_02,JOGOU_COLOCACAO_03,JOGOU_COLOCACAO_04,JOGOU_COLOCACAO_05, 
                     JOGOU_COLOCACAO_06,JOGOU_COLOCACAO_07,JOGOU_COLOCACAO_08,JOGOU_COLOCACAO_09,JOGOU_COLOCACAO_10])[opt.p] = 'S' AND 
                (array[GANHOU_COLOCACAO_01,GANHOU_COLOCACAO_02,GANHOU_COLOCACAO_03,GANHOU_COLOCACAO_04,GANHOU_COLOCACAO_05, 
                     GANHOU_COLOCACAO_06,GANHOU_COLOCACAO_07,GANHOU_COLOCACAO_08,GANHOU_COLOCACAO_09,GANHOU_COLOCACAO_10])[opt.k] = 'N' AND
                (array[GANHOU_COLOCACAO_01,GANHOU_COLOCACAO_02,GANHOU_COLOCACAO_03,GANHOU_COLOCACAO_04,GANHOU_COLOCACAO_05, 
                     GANHOU_COLOCACAO_06,GANHOU_COLOCACAO_07,GANHOU_COLOCACAO_08,GANHOU_COLOCACAO_09,GANHOU_COLOCACAO_10])[opt.q] = 'N' AND
                (array[GANHOU_COLOCACAO_01,GANHOU_COLOCACAO_02,GANHOU_COLOCACAO_03,GANHOU_COLOCACAO_04,GANHOU_COLOCACAO_05, 
                     GANHOU_COLOCACAO_06,GANHOU_COLOCACAO_07,GANHOU_COLOCACAO_08,GANHOU_COLOCACAO_09,GANHOU_COLOCACAO_10])[opt.p] = 'N' AND
                ((trim(ijog.abreviacao) = 'TD3Li' and lower(mov_jb_sort_palpite.palpite::text) = opt.num and a <> b and b <> c and a <> c and p = q and k = p) or
                 (trim(ijog.abreviacao) = 'TD3L' and lower(mov_jb_sort_palpite.palpite::text) = opt.num and a = b and b = c and k <> q and p <> q and k <> p) or
                 (trim(ijog.abreviacao) = 'TD3La' and lower(mov_jb_sort_palpite.palpite::text) = opt.num and 
                      (a <> b and b <> c and a <> c) and (k <> q and p <> q and k <> p) ));

           UPDATE mov_jb_sort_palpite 
             SET  
              GANHOU_COLOCACAO_01 = CASE WHEN (opt.k = 1 or opt.q = 1) THEN 'S' ELSE GANHOU_COLOCACAO_01 END, 
              GANHOU_COLOCACAO_02 = CASE WHEN (opt.k = 2 or opt.q = 2) THEN 'S' ELSE GANHOU_COLOCACAO_02 END, 
              GANHOU_COLOCACAO_03 = CASE WHEN (opt.k = 3 or opt.q = 3) THEN 'S' ELSE GANHOU_COLOCACAO_03 END, 
              GANHOU_COLOCACAO_04 = CASE WHEN (opt.k = 4 or opt.q = 4) THEN 'S' ELSE GANHOU_COLOCACAO_04 END, 
              GANHOU_COLOCACAO_05 = CASE WHEN (opt.k = 5 or opt.q = 5) THEN 'S' ELSE GANHOU_COLOCACAO_05 END, 
              GANHOU_COLOCACAO_06 = CASE WHEN (opt.k = 6 or opt.q = 6) THEN 'S' ELSE GANHOU_COLOCACAO_06 END, 
              GANHOU_COLOCACAO_07 = CASE WHEN (opt.k = 7 or opt.q = 7) THEN 'S' ELSE GANHOU_COLOCACAO_07 END, 
              GANHOU_COLOCACAO_08 = CASE WHEN (opt.k = 8 or opt.q = 8) THEN 'S' ELSE GANHOU_COLOCACAO_08 END, 
              GANHOU_COLOCACAO_09 = CASE WHEN (opt.k = 9 or opt.q = 9) THEN 'S' ELSE GANHOU_COLOCACAO_09 END, 
              GANHOU_COLOCACAO_10 = CASE WHEN (opt.k = 10 or opt.q = 10) THEN 'S' ELSE GANHOU_COLOCACAO_10 END
           FROM (select a, b, k, q, x, substring(trim(x[k]),a,2)||'x'||substring(trim(x[q]),b,2) as num
                 from generate_series(1,3) a , generate_series(1,3) b, generate_series(1,varpremax) k, generate_series(1,varpremax) q, 
                       string_to_array(varnumerossorteados, ',') x ) opt,  
               cad_modalidade cmod, int_jogo ijog, mov_jb 
          WHERE  cmod.jogo_id = ijog.jogo_id and cmod.modalidade_id = mov_jb_sort_palpite.modalidade_id  and mov_jb_sort_palpite.sorteio_id = new.sorteio_id and 
                 mov_jb.jb_id = mov_jb_sort_palpite.jb_id and mov_jb.cancelado = 'N' and 
                (array[JOGOU_COLOCACAO_01,JOGOU_COLOCACAO_02,JOGOU_COLOCACAO_03,JOGOU_COLOCACAO_04,JOGOU_COLOCACAO_05, 
                     JOGOU_COLOCACAO_06,JOGOU_COLOCACAO_07,JOGOU_COLOCACAO_08,JOGOU_COLOCACAO_09,JOGOU_COLOCACAO_10])[opt.k] = 'S' AND 
                (array[JOGOU_COLOCACAO_01,JOGOU_COLOCACAO_02,JOGOU_COLOCACAO_03,JOGOU_COLOCACAO_04,JOGOU_COLOCACAO_05, 
                     JOGOU_COLOCACAO_06,JOGOU_COLOCACAO_07,JOGOU_COLOCACAO_08,JOGOU_COLOCACAO_09,JOGOU_COLOCACAO_10])[opt.q] = 'S' AND 
                (array[GANHOU_COLOCACAO_01,GANHOU_COLOCACAO_02,GANHOU_COLOCACAO_03,GANHOU_COLOCACAO_04,GANHOU_COLOCACAO_05, 
                     GANHOU_COLOCACAO_06,GANHOU_COLOCACAO_07,GANHOU_COLOCACAO_08,GANHOU_COLOCACAO_09,GANHOU_COLOCACAO_10])[opt.k] = 'N' AND
                (array[GANHOU_COLOCACAO_01,GANHOU_COLOCACAO_02,GANHOU_COLOCACAO_03,GANHOU_COLOCACAO_04,GANHOU_COLOCACAO_05, 
                     GANHOU_COLOCACAO_06,GANHOU_COLOCACAO_07,GANHOU_COLOCACAO_08,GANHOU_COLOCACAO_09,GANHOU_COLOCACAO_10])[opt.q] = 'N' AND
                ((trim(ijog.abreviacao) = 'DD3Li' and lower(mov_jb_sort_palpite.palpite::text) = opt.num and a <> b and k = q ) or
                 (trim(ijog.abreviacao) = 'DD3L' and lower(mov_jb_sort_palpite.palpite::text) = opt.num and a = b and k <> q ) or
                 (trim(ijog.abreviacao) = 'DD3La' and lower(mov_jb_sort_palpite.palpite::text) = opt.num and a <> b and k <> q ));

       END LOOP;  


      UPDATE MOV_JB_SORT_PALPITE 
       SET GANHOU_PREMIO_TOTAL =  
        ((case when ganhou_colocacao_01 = 'S' then premio_colocacao_01 else 0 end)+  
         (case when ganhou_colocacao_02 = 'S' then premio_colocacao_02 else 0 end)+  
         (case when ganhou_colocacao_03 = 'S' then premio_colocacao_03 else 0 end)+  
         (case when ganhou_colocacao_04 = 'S' then premio_colocacao_04 else 0 end)+  
         (case when ganhou_colocacao_05 = 'S' then premio_colocacao_05 else 0 end)+  
         (case when ganhou_colocacao_06 = 'S' then premio_colocacao_06 else 0 end)+  
         (case when ganhou_colocacao_07 = 'S' then premio_colocacao_07 else 0 end)+  
         (case when ganhou_colocacao_08 = 'S' then premio_colocacao_08 else 0 end)+  
         (case when ganhou_colocacao_09 = 'S' then premio_colocacao_09 else 0 end)+  
         (case when ganhou_colocacao_10 = 'S' then premio_colocacao_10 else 0 end))/ijog.qtd_colocacao_premio 
       FROM cad_modalidade cmod, int_jogo ijog  
       WHERE cmod.jogo_id = ijog.jogo_id and cmod.modalidade_id = MOV_JB_SORT_PALPITE.modalidade_id and MOV_JB_SORT_PALPITE.sorteio_id = new.sorteio_id and  
            (ganhou_colocacao_01 = 'S' or ganhou_colocacao_02 = 'S' or ganhou_colocacao_03 = 'S' or  
             ganhou_colocacao_04 = 'S' or ganhou_colocacao_05 = 'S' or ganhou_colocacao_06 = 'S' or  
             ganhou_colocacao_07 = 'S' or ganhou_colocacao_08 = 'S' or ganhou_colocacao_09 = 'S' or  
             ganhou_colocacao_10 = 'S'); 
                  


       UPDATE MOV_JB_SORTEIO  
       SET SORTEADO = 'S', SORTEADO_COLOCACAO = w.colocacoes,  
           SORTEADO_VALOR = premio_total/ijog.qtd_colocacao_premio 
       FROM (SELECT jb_sorteio_id, string_agg(palpite || '', ',')  as palpites_sorteados,string_agg(colocacao || '', ',') as colocacoes, sum(premio) premio_total  
            FROM  
            (( select jb_sorteio_id, '01' as colocacao, palpite, premio_colocacao_01 as premio from mov_jb_sort_palpite p 
               where p.sorteio_id = new.sorteio_id and GANHOU_COLOCACAO_01 = 'S') union all 
             ( select jb_sorteio_id, '02' as colocacao, palpite, premio_colocacao_02 as premio from mov_jb_sort_palpite p 
               where p.sorteio_id = new.sorteio_id and GANHOU_COLOCACAO_02 = 'S') union all 
             ( select jb_sorteio_id, '03' as colocacao, palpite, premio_colocacao_03 as premio from mov_jb_sort_palpite p 
               where p.sorteio_id = new.sorteio_id and GANHOU_COLOCACAO_03 = 'S') union all 
             ( select jb_sorteio_id, '04' as colocacao, palpite, premio_colocacao_04 as premio from mov_jb_sort_palpite p 
               where p.sorteio_id = new.sorteio_id and GANHOU_COLOCACAO_04 = 'S') union all 
             ( select jb_sorteio_id, '05' as colocacao, palpite, premio_colocacao_05 as premio from mov_jb_sort_palpite p 
               where p.sorteio_id = new.sorteio_id and GANHOU_COLOCACAO_05 = 'S') union all 
             ( select jb_sorteio_id, '06' as colocacao, palpite, premio_colocacao_06 as premio from mov_jb_sort_palpite p 
               where p.sorteio_id = new.sorteio_id and GANHOU_COLOCACAO_06 = 'S') union all 
             ( select jb_sorteio_id, '07' as colocacao, palpite, premio_colocacao_07 as premio from mov_jb_sort_palpite p 
               where p.sorteio_id = new.sorteio_id and GANHOU_COLOCACAO_07 = 'S') union all 
             ( select jb_sorteio_id, '08' as colocacao, palpite, premio_colocacao_08 as premio from mov_jb_sort_palpite p 
               where p.sorteio_id = new.sorteio_id and GANHOU_COLOCACAO_08 = 'S') union all 
             ( select jb_sorteio_id, '09' as colocacao, palpite, premio_colocacao_09 as premio from mov_jb_sort_palpite p 
               where p.sorteio_id = new.sorteio_id and GANHOU_COLOCACAO_09 = 'S') union all 
             ( select jb_sorteio_id, '10' as colocacao, palpite, premio_colocacao_10 as premio from mov_jb_sort_palpite p 
               where p.sorteio_id = new.sorteio_id and GANHOU_COLOCACAO_10 = 'S') ) x group by x.jb_sorteio_id) w, 
             cad_modalidade cmod, int_jogo ijog, mov_jb 
       WHERE cmod.jogo_id = ijog.jogo_id and cmod.modalidade_id = mov_jb_sorteio.modalidade_id and w.jb_sorteio_id = mov_jb_sorteio.jb_sorteio_id
             and mov_jb.jb_id = mov_jb_sorteio.jb_id and mov_jb.cancelado = 'N'; 
      end if; 
    end if;
  
      if (TG_OP = 'INSERT' or TG_OP = 'UPDATE') then 
         return new; 
      else 
         return old; 
      end if; 
    END; 
    $$;


--
-- Name: reset_sequence(text, text); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.reset_sequence(tablename text, columnname text) RETURNS void
    LANGUAGE plpgsql
    AS $$
DECLARE
BEGIN
    EXECUTE 'SELECT setval( pg_get_serial_sequence(''' || tablename || ''', ''' || columnname || '''),
    (SELECT COALESCE(MAX('||columnname ||')+1,1) FROM ' || tablename || '), false)';
END;
$$;


--
-- Name: reset_sequence1(text, text); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.reset_sequence1(tablename text, columnname text) RETURNS void
    LANGUAGE plpgsql
    AS $$ 
DECLARE 
BEGIN 
    EXECUTE 'SELECT setval( pg_get_serial_sequence(''' || tablename || ''', ''' || columnname || ''')||''1'', 
    (SELECT COALESCE(MAX('||columnname ||')+1,1) FROM ' || tablename || '), false)'; 
END; 
$$;


SET default_tablespace = '';

SET default_table_access_method = heap;

--
-- Name: cad_area; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cad_area (
    area_id integer NOT NULL,
    descricao character varying(100),
    complemento character varying(100),
    ativo character(1) DEFAULT 'S'::bpchar
);


--
-- Name: cad_area_area_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cad_area_area_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cad_area_area_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cad_area_area_id_seq OWNED BY public.cad_area.area_id;


--
-- Name: cad_coletor; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cad_coletor (
    coletor_id integer NOT NULL,
    area_id integer,
    nome character varying(100),
    usuario_id bigint,
    acesso_web character(1),
    outras_areas character(1),
    ativo character(1) DEFAULT 'S'::bpchar
);


--
-- Name: cad_coletor_coletor_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cad_coletor_coletor_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cad_coletor_coletor_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cad_coletor_coletor_id_seq OWNED BY public.cad_coletor.coletor_id;


--
-- Name: cad_extracao; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cad_extracao (
    extracao_id integer NOT NULL,
    filtro_banca integer NOT NULL,
    descricao character varying(100) NOT NULL,
    descricao_mobile character varying(10),
    hora_limite time without time zone NOT NULL,
    segunda character(1) NOT NULL,
    terca character(1) NOT NULL,
    quarta character(1) NOT NULL,
    quinta character(1) NOT NULL,
    sexta character(1) NOT NULL,
    sabado character(1) NOT NULL,
    domingo character(1) NOT NULL,
    premiacao_maxima integer NOT NULL,
    ultimo_sorteio_numero integer NOT NULL,
    gerar_restante character(1) DEFAULT 'N'::bpchar,
    ativo character(1) DEFAULT 'S'::bpchar,
    dia_sorteio_inicial date,
    extracao_instantanea character(1) DEFAULT 'N'::bpchar NOT NULL,
    calculo_id integer DEFAULT 1 NOT NULL,
    limite_palpite numeric(15,2)
);


--
-- Name: cad_extracao_extracao_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cad_extracao_extracao_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cad_extracao_extracao_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cad_extracao_extracao_id_seq OWNED BY public.cad_extracao.extracao_id;


--
-- Name: cad_modalidade; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cad_modalidade (
    modalidade_id integer NOT NULL,
    jogo_id integer NOT NULL,
    ordem integer NOT NULL,
    apresentacao character varying(60) NOT NULL,
    multiplicador numeric(15,2),
    limite_descarga numeric(15,2),
    limite_palpite numeric(15,2),
    limite_aceite numeric(15,2),
    ativo character(1) DEFAULT 'S'::bpchar,
    multiplicador_colocacao_01 numeric(15,2),
    multiplicador_colocacao_02 numeric(15,2),
    multiplicador_colocacao_03 numeric(15,2),
    multiplicador_colocacao_04 numeric(15,2),
    multiplicador_colocacao_05 numeric(15,2),
    limite_min_sorteio_diario numeric(15,2),
    limite_min_sorteio_colocacao_diario numeric(15,2),
    qtd_dezenas_grade integer DEFAULT 80 NOT NULL,
    qtd_premios smallint DEFAULT 5 NOT NULL,
    qtd_max_palpites smallint,
    CONSTRAINT ck_cad_modalidade_qtd_dezenas_grade CHECK (((qtd_dezenas_grade >= 1) AND (qtd_dezenas_grade <= 99))),
    CONSTRAINT ck_modalidade_qtd_max_palpites CHECK (((qtd_max_palpites IS NULL) OR (qtd_max_palpites >= 1))),
    CONSTRAINT ck_modalidade_qtd_premios CHECK (((qtd_premios >= 1) AND (qtd_premios <= 10)))
);


--
-- Name: COLUMN cad_modalidade.qtd_premios; Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON COLUMN public.cad_modalidade.qtd_premios IS 'Jogos instantâneos: milhares sorteadas por item (1 a 10); limita a colocação.';


--
-- Name: COLUMN cad_modalidade.qtd_max_palpites; Type: COMMENT; Schema: public; Owner: -
--

COMMENT ON COLUMN public.cad_modalidade.qtd_max_palpites IS 'Jogos instantâneos: máximo de palpites por item; nulo = sem limite.';


--
-- Name: cad_modalidade_bilhetinho; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cad_modalidade_bilhetinho (
    modalidade_id integer NOT NULL,
    colocacao integer NOT NULL,
    multiplicador numeric(15,2) NOT NULL,
    limite_descarga numeric(15,2) NOT NULL,
    limite_palpite numeric(15,2) NOT NULL,
    limite_aceite numeric(15,2) NOT NULL,
    ativo character(1) DEFAULT 'S'::bpchar
);


--
-- Name: cad_modalidade_bilhetinho_modalidade_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cad_modalidade_bilhetinho_modalidade_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cad_modalidade_bilhetinho_modalidade_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cad_modalidade_bilhetinho_modalidade_id_seq OWNED BY public.cad_modalidade_bilhetinho.modalidade_id;


--
-- Name: cad_modalidade_jb; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cad_modalidade_jb (
    modalidade_id integer NOT NULL,
    multiplicador numeric(15,2) NOT NULL,
    limite_descarga numeric(15,2) NOT NULL,
    limite_palpite_min numeric(15,2) NOT NULL,
    limite_palpite_max numeric(15,2) NOT NULL,
    limite_aceite numeric(15,2) NOT NULL,
    ativo character(1) DEFAULT 'S'::bpchar
);


--
-- Name: cad_modalidade_jb_modalidade_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cad_modalidade_jb_modalidade_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cad_modalidade_jb_modalidade_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cad_modalidade_jb_modalidade_id_seq OWNED BY public.cad_modalidade_jb.modalidade_id;


--
-- Name: cad_modalidade_modalidade_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cad_modalidade_modalidade_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cad_modalidade_modalidade_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cad_modalidade_modalidade_id_seq OWNED BY public.cad_modalidade.modalidade_id;


--
-- Name: cad_pessoas; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cad_pessoas (
    pessoa_id integer NOT NULL,
    fone character varying(15) NOT NULL,
    nome character varying(200) NOT NULL,
    cpf character varying(18),
    endereco character varying(200),
    email character varying(100)
);


--
-- Name: cad_pessoas_pessoa_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cad_pessoas_pessoa_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cad_pessoas_pessoa_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cad_pessoas_pessoa_id_seq OWNED BY public.cad_pessoas.pessoa_id;


--
-- Name: cad_terminal; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cad_terminal (
    terminal_id integer NOT NULL,
    vendedor_id integer NOT NULL,
    tipo character varying(10),
    serial character varying(60),
    multi_usuario character(1),
    ativo character(1) DEFAULT 'S'::bpchar
);


--
-- Name: cad_terminal_terminal_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cad_terminal_terminal_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cad_terminal_terminal_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cad_terminal_terminal_id_seq OWNED BY public.cad_terminal.terminal_id;


--
-- Name: cad_vendedor; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cad_vendedor (
    vendedor_id integer NOT NULL,
    area_id integer NOT NULL,
    coletor_id integer NOT NULL,
    nome character varying(100) NOT NULL,
    cep character varying(9),
    rua character varying(100),
    numero character varying(10),
    bairro character varying(60),
    cidade character varying(60),
    uf character(2),
    comissao numeric(5,2) NOT NULL,
    pode_cancelar character(1) NOT NULL,
    limite_venda numeric(15,2) NOT NULL,
    exibe_comissao character(1) NOT NULL,
    exibe_premiacao character(1) NOT NULL,
    tipo_limite character(1),
    treinamento character(1) NOT NULL,
    usuario_id bigint,
    observacao character varying(100),
    ativo character(1) DEFAULT 'S'::bpchar,
    pode_cancelar_tempo time without time zone DEFAULT '00:00:00'::time without time zone,
    pode_cancelar_qtde smallint DEFAULT 0,
    pode_pagar character(1) DEFAULT 'S'::bpchar,
    pode_pagar_outro character(1) DEFAULT 'N'::bpchar,
    pode_reimprimir character(1) DEFAULT 'N'::bpchar,
    pode_reimprimir_qtde smallint DEFAULT 0,
    pode_reimprimir_tempo time without time zone DEFAULT '00:00:00'::time without time zone,
    pode_reimprimir_sort_naopg character(1) DEFAULT 'N'::bpchar,
    pode_reimprimir_sort_pago character(1) DEFAULT 'N'::bpchar,
    pode_reimprimir_outro character(1) DEFAULT 'N'::bpchar,
    pode_reimprimir_sort_naopg_outro character(1) DEFAULT 'N'::bpchar,
    pode_reimprimir_sort_pago_outro character(1) DEFAULT 'N'::bpchar,
    reimprimir_data date,
    reimprimir_qtde smallint DEFAULT 0
);


--
-- Name: cad_vendedor_vendedor_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cad_vendedor_vendedor_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cad_vendedor_vendedor_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cad_vendedor_vendedor_id_seq OWNED BY public.cad_vendedor.vendedor_id;


--
-- Name: cfg_area_comissao_modalidade; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_area_comissao_modalidade (
    area_comissao_modalidade_id integer NOT NULL,
    comissao numeric(15,2),
    modalidade_id integer NOT NULL,
    area_id integer NOT NULL
);


--
-- Name: cfg_area_comissao_modalidade_area_comissao_modalidade_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_area_comissao_modalidade_area_comissao_modalidade_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cfg_area_comissao_modalidade_area_comissao_modalidade_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_area_comissao_modalidade_area_comissao_modalidade_id_seq OWNED BY public.cfg_area_comissao_modalidade.area_comissao_modalidade_id;


--
-- Name: cfg_area_cotacao; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_area_cotacao (
    area_cotacao_id integer NOT NULL,
    multiplicador numeric(15,2) NOT NULL,
    extracao_id integer,
    area_id integer NOT NULL,
    modalidade_id integer NOT NULL
);


--
-- Name: cfg_area_cotacao_area_cotacao_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_area_cotacao_area_cotacao_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cfg_area_cotacao_area_cotacao_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_area_cotacao_area_cotacao_id_seq OWNED BY public.cfg_area_cotacao.area_cotacao_id;


--
-- Name: cfg_area_extracao; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_area_extracao (
    area_extracao_id integer NOT NULL,
    area_id integer,
    extracao_id integer,
    ativo boolean NOT NULL
);


--
-- Name: cfg_area_extracao_area_extracao_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_area_extracao_area_extracao_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cfg_area_extracao_area_extracao_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_area_extracao_area_extracao_id_seq OWNED BY public.cfg_area_extracao.area_extracao_id;


--
-- Name: cfg_area_limite; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_area_limite (
    area_limite_id integer NOT NULL,
    limite_palpite numeric(15,2) NOT NULL,
    area_id integer NOT NULL,
    modalidade_id integer NOT NULL
);


--
-- Name: cfg_area_limite_area_limite_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_area_limite_area_limite_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cfg_area_limite_area_limite_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_area_limite_area_limite_id_seq OWNED BY public.cfg_area_limite.area_limite_id;


--
-- Name: cfg_coletor_area; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_coletor_area (
    coletor_area_id integer NOT NULL,
    coletor_id integer,
    area_id integer,
    ativo boolean DEFAULT false NOT NULL,
    nome character varying
);


--
-- Name: cfg_coletor_area_coletor_area_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_coletor_area_coletor_area_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cfg_coletor_area_coletor_area_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_coletor_area_coletor_area_id_seq OWNED BY public.cfg_coletor_area.coletor_area_id;


--
-- Name: cfg_extracao_descarga; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_extracao_descarga (
    extracao_descarga_id integer NOT NULL,
    limite_descarga numeric(15,2) NOT NULL,
    extracao_id integer NOT NULL,
    modalidade_id integer NOT NULL
);


--
-- Name: cfg_extracao_descarga_extracao_descarga_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_extracao_descarga_extracao_descarga_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cfg_extracao_descarga_extracao_descarga_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_extracao_descarga_extracao_descarga_id_seq OWNED BY public.cfg_extracao_descarga.extracao_descarga_id;


--
-- Name: cfg_extracao_modalidade; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_extracao_modalidade (
    extracao_modalidade_id integer NOT NULL,
    extracao_id integer NOT NULL,
    modalidade_id integer NOT NULL
);


--
-- Name: cfg_extracao_modalidade_extracao_modalidade_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_extracao_modalidade_extracao_modalidade_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cfg_extracao_modalidade_extracao_modalidade_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_extracao_modalidade_extracao_modalidade_id_seq OWNED BY public.cfg_extracao_modalidade.extracao_modalidade_id;


--
-- Name: cfg_grade_comissao; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_grade_comissao (
    grade_comissao_id integer NOT NULL,
    descricao character varying(100) NOT NULL
);


--
-- Name: cfg_grade_comissao_grade_comissao_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_grade_comissao_grade_comissao_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cfg_grade_comissao_grade_comissao_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_grade_comissao_grade_comissao_id_seq OWNED BY public.cfg_grade_comissao.grade_comissao_id;


--
-- Name: cfg_grade_comissao_itens; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_grade_comissao_itens (
    grade_comissao_itens_id integer NOT NULL,
    comissao numeric(5,2) NOT NULL,
    grade_comissao_id integer,
    modalidade_id integer
);


--
-- Name: cfg_grade_comissao_itens_grade_comissao_itens_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_grade_comissao_itens_grade_comissao_itens_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cfg_grade_comissao_itens_grade_comissao_itens_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_grade_comissao_itens_grade_comissao_itens_id_seq OWNED BY public.cfg_grade_comissao_itens.grade_comissao_itens_id;


--
-- Name: cfg_palpite_cotado; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_palpite_cotado (
    palpite_cotado_id integer NOT NULL,
    palpite character varying(10) NOT NULL,
    cotacao numeric(5,2) NOT NULL,
    ativo character(1) NOT NULL,
    modalidade_id integer NOT NULL
);


--
-- Name: cfg_palpite_cotado_palpite_cotado_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_palpite_cotado_palpite_cotado_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cfg_palpite_cotado_palpite_cotado_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_palpite_cotado_palpite_cotado_id_seq OWNED BY public.cfg_palpite_cotado.palpite_cotado_id;


--
-- Name: cfg_parametros; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_parametros (
    parametros_id integer NOT NULL,
    nome_banca character varying(100) NOT NULL,
    cnpj character varying(30),
    telefone character varying(30),
    cidade character varying(100),
    estado character(2),
    site character varying(100),
    email character varying(100),
    mensagem_01 character varying(120),
    mensagem_02 character varying(120),
    mensagem_03 character varying(120),
    mensagem_04 character varying(120),
    mensagem_05 character varying(120),
    multiplas_extracoes character(1),
    valor_milhar_brinde numeric(15,2) DEFAULT 0,
    valor_bilhetinho numeric(15,2) DEFAULT 0,
    ativo_bilhetinho character(1) DEFAULT 'N'::bpchar NOT NULL,
    ativo_modalidade character(1) DEFAULT 'N'::bpchar NOT NULL,
    qtde_num_mi smallint DEFAULT 10,
    qtde_num_ci smallint DEFAULT 10,
    qtde_num_mci smallint DEFAULT 10,
    ativo_instantaneo character(1) DEFAULT 'N'::bpchar,
    ativo_quininha character(1) DEFAULT 'N'::bpchar,
    ativo_seninha character(1) DEFAULT 'N'::bpchar,
    ativo_jb character(1) DEFAULT 'S'::bpchar,
    versao_id integer,
    versao_app character varying(30),
    sena_inc_quina character(1) DEFAULT 'N'::bpchar NOT NULL,
    sena_inc_quadra character(1) DEFAULT 'N'::bpchar NOT NULL,
    quina_inc_quadra character(1) DEFAULT 'N'::bpchar NOT NULL,
    quina_inc_terno character(1) DEFAULT 'N'::bpchar NOT NULL,
    limite_extracao character(1) DEFAULT 'N'::bpchar NOT NULL,
    ativo_milharpremiada character(1) DEFAULT 'N'::bpchar NOT NULL,
    valor_milharpremiada numeric(15,2),
    ativo_premio_guia character(1) DEFAULT 'N'::bpchar NOT NULL,
    ativo_lotinha character(1) DEFAULT 'N'::bpchar NOT NULL,
    ativo_trevo character(1) DEFAULT 'N'::bpchar NOT NULL,
    coleta_data_inicio date,
    app_versao_minima integer,
    app_versao_atual integer,
    app_url_apk character varying(255),
    dias_prazo_premio integer DEFAULT 6 NOT NULL
);


--
-- Name: cfg_parametros_parametros_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_parametros_parametros_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cfg_parametros_parametros_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_parametros_parametros_id_seq OWNED BY public.cfg_parametros.parametros_id;


--
-- Name: cfg_vendedor_mod_comissao; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_vendedor_mod_comissao (
    vendedor_mod_comissao_id integer NOT NULL,
    comissao numeric(5,2) NOT NULL,
    modalidade_id integer,
    area_id integer,
    vendedor_id integer
);


--
-- Name: cfg_vendedor_mod_comissao_vendedor_mod_comissao_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_vendedor_mod_comissao_vendedor_mod_comissao_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cfg_vendedor_mod_comissao_vendedor_mod_comissao_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_vendedor_mod_comissao_vendedor_mod_comissao_id_seq OWNED BY public.cfg_vendedor_mod_comissao.vendedor_mod_comissao_id;


--
-- Name: data_jb_sort_palpite; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.data_jb_sort_palpite (
    data_id integer NOT NULL,
    jb_palpites_id integer NOT NULL,
    data_hora timestamp without time zone NOT NULL,
    id_usuario integer NOT NULL,
    nome character varying NOT NULL
);


--
-- Name: data_jb_sort_palpite_data_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.data_jb_sort_palpite_data_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: data_jb_sort_palpite_data_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.data_jb_sort_palpite_data_id_seq OWNED BY public.data_jb_sort_palpite.data_id;


--
-- Name: int_calculo_sorteio; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.int_calculo_sorteio (
    calculo_id integer NOT NULL,
    descricao character varying NOT NULL,
    abreviacao character varying,
    orientacao character varying,
    premiacao_maxima integer DEFAULT 10 NOT NULL,
    ordem smallint,
    ativo character(1) DEFAULT 'S'::bpchar NOT NULL
);


--
-- Name: int_config; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.int_config (
    config_id integer NOT NULL,
    descricao character varying(60),
    nome_banca character varying(60),
    filtro_banca integer NOT NULL
);


--
-- Name: int_config_config_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.int_config_config_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: int_config_config_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.int_config_config_id_seq OWNED BY public.int_config.config_id;


--
-- Name: int_grupo; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.int_grupo (
    final_grupo_id integer NOT NULL,
    grupo character(2) NOT NULL,
    descricao character varying(60) NOT NULL,
    ativo character(1) DEFAULT 'S'::bpchar
);


--
-- Name: int_grupo_final_grupo_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.int_grupo_final_grupo_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: int_grupo_final_grupo_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.int_grupo_final_grupo_id_seq OWNED BY public.int_grupo.final_grupo_id;


--
-- Name: int_jogo; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.int_jogo (
    jogo_id integer NOT NULL,
    filtro_banca integer NOT NULL,
    descricao_grupo character varying(30),
    descricao character varying(60) NOT NULL,
    abreviacao character varying(10),
    tamanho_max integer NOT NULL,
    ativo character(1) DEFAULT 'S'::bpchar NOT NULL,
    qtd_colocacao_premio integer,
    informar_valores_modalidade character(1) DEFAULT 'S'::bpchar NOT NULL,
    orientacao character varying(200),
    habilitar_edicao_regular character(1) DEFAULT 'S'::bpchar NOT NULL
);


--
-- Name: int_jogo_jogo_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.int_jogo_jogo_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: int_jogo_jogo_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.int_jogo_jogo_id_seq OWNED BY public.int_jogo.jogo_id;


--
-- Name: mob_auth_token; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.mob_auth_token (
    jti character varying(64) NOT NULL,
    user_id integer NOT NULL,
    token_type character varying(10) NOT NULL,
    parent_jti character varying(64),
    issued_at timestamp without time zone DEFAULT now() NOT NULL,
    expires_at timestamp without time zone NOT NULL,
    revoked boolean DEFAULT false NOT NULL,
    revoked_at timestamp without time zone,
    revoked_reason character varying(40),
    user_agent character varying(255),
    ip_address character varying(45),
    CONSTRAINT mob_auth_token_token_type_check CHECK (((token_type)::text = ANY (ARRAY[('access'::character varying)::text, ('refresh'::character varying)::text])))
);


--
-- Name: mov_bilhetinho; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.mov_bilhetinho (
    bilhetinho_id integer NOT NULL,
    area_id integer NOT NULL,
    coletor_id integer NOT NULL,
    terminal_id integer NOT NULL,
    sorteios_ids character varying(30) NOT NULL,
    sorteios_quantidade integer DEFAULT 1 NOT NULL,
    vendedor_id integer NOT NULL,
    bilhete_numero integer NOT NULL,
    data_hora timestamp without time zone,
    nome_cliente character varying(60),
    fone_cliente character varying(30),
    total_bilhetinho numeric(15,2) NOT NULL,
    comissao_valor numeric(15,2) NOT NULL,
    comissao_pago character(1) DEFAULT 'N'::bpchar NOT NULL,
    string_autorizacao character varying(60),
    cancelado character(1) DEFAULT 'N'::bpchar NOT NULL,
    cancelado_motivo character varying(200),
    data_reimpressao timestamp without time zone,
    reimpressao integer DEFAULT 0 NOT NULL,
    data_cancelamento timestamp without time zone
);


--
-- Name: mov_bilhetinho_bilhetinho_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.mov_bilhetinho_bilhetinho_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: mov_bilhetinho_bilhetinho_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.mov_bilhetinho_bilhetinho_id_seq OWNED BY public.mov_bilhetinho.bilhetinho_id;


--
-- Name: mov_bilhetinho_sort_palpite; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.mov_bilhetinho_sort_palpite (
    bilhetinho_palpites_id integer NOT NULL,
    bilhetinho_id integer NOT NULL,
    sorteio_id integer NOT NULL,
    modalidade_id integer NOT NULL,
    palpite character(3) NOT NULL,
    valor_palpite numeric(15,2),
    jogou_colocacao_01 character(1) DEFAULT 'S'::bpchar NOT NULL,
    jogou_colocacao_02 character(1) DEFAULT 'S'::bpchar NOT NULL,
    jogou_colocacao_03 character(1) DEFAULT 'S'::bpchar NOT NULL,
    jogou_colocacao_04 character(1) DEFAULT 'S'::bpchar NOT NULL,
    jogou_colocacao_05 character(1) DEFAULT 'S'::bpchar NOT NULL,
    premio_colocacao_01 numeric(15,2) NOT NULL,
    premio_colocacao_02 numeric(15,2) NOT NULL,
    premio_colocacao_03 numeric(15,2) NOT NULL,
    premio_colocacao_04 numeric(15,2) NOT NULL,
    premio_colocacao_05 numeric(15,2) NOT NULL,
    ganhou_colocacao_01 character(1) DEFAULT 'N'::bpchar NOT NULL,
    ganhou_colocacao_02 character(1) DEFAULT 'N'::bpchar NOT NULL,
    ganhou_colocacao_03 character(1) DEFAULT 'N'::bpchar NOT NULL,
    ganhou_colocacao_04 character(1) DEFAULT 'N'::bpchar NOT NULL,
    ganhou_colocacao_05 character(1) DEFAULT 'N'::bpchar NOT NULL
);


--
-- Name: mov_bilhetinho_sort_palpite_bilhetinho_palpites_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.mov_bilhetinho_sort_palpite_bilhetinho_palpites_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: mov_bilhetinho_sort_palpite_bilhetinho_palpites_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.mov_bilhetinho_sort_palpite_bilhetinho_palpites_id_seq OWNED BY public.mov_bilhetinho_sort_palpite.bilhetinho_palpites_id;


--
-- Name: mov_bilhetinho_sorteio; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.mov_bilhetinho_sorteio (
    bilhetinho_id integer NOT NULL,
    sorteio_id integer NOT NULL,
    modalidade_id integer,
    palpites character varying(500) NOT NULL,
    palpites_quantidade integer DEFAULT 1 NOT NULL,
    colocao_inicial integer DEFAULT 1 NOT NULL,
    colocao_final integer DEFAULT 1 NOT NULL,
    valor_palpites numeric(15,2) NOT NULL,
    total_sorteio numeric(15,2) NOT NULL,
    comissao_sorteio numeric(15,2) NOT NULL,
    sorteado character(1) DEFAULT 'N'::bpchar NOT NULL,
    sorteado_colocacao character varying(30) DEFAULT '0'::character varying,
    sorteado_valor numeric(15,2) NOT NULL,
    sorteado_pago character(1) DEFAULT 'N'::bpchar NOT NULL,
    sorteado_pago_data timestamp without time zone
);


--
-- Name: mov_bilhetinho_sorteio_bilhetinho_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.mov_bilhetinho_sorteio_bilhetinho_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: mov_bilhetinho_sorteio_bilhetinho_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.mov_bilhetinho_sorteio_bilhetinho_id_seq OWNED BY public.mov_bilhetinho_sorteio.bilhetinho_id;


--
-- Name: mov_caixa; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.mov_caixa (
    caixa_id integer NOT NULL,
    data date DEFAULT CURRENT_DATE,
    vendedor_id integer NOT NULL,
    anterior numeric(15,2) DEFAULT 0 NOT NULL,
    entrada numeric(15,2) DEFAULT 0 NOT NULL,
    saida numeric(15,2) DEFAULT 0 NOT NULL,
    fechado character(1) NOT NULL,
    saldo numeric(15,2) NOT NULL,
    CONSTRAINT mov_caixa_check CHECK ((saldo = ((anterior + entrada) - saida))),
    CONSTRAINT mov_caixa_fechado_check CHECK (((fechado = 'S'::bpchar) OR (fechado = 'N'::bpchar)))
);


--
-- Name: mov_caixa_caixa_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.mov_caixa_caixa_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: mov_caixa_caixa_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.mov_caixa_caixa_id_seq OWNED BY public.mov_caixa.caixa_id;


--
-- Name: mov_caixa_lancamentos; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.mov_caixa_lancamentos (
    lancamento_id integer NOT NULL,
    data timestamp without time zone DEFAULT CURRENT_DATE,
    vendedor_id integer NOT NULL,
    operacao_id integer NOT NULL,
    historico character varying(1000),
    valor numeric(15,2) DEFAULT 0 NOT NULL,
    tipo_dc character(1) NOT NULL,
    lancado_usuario_id integer,
    data_hora timestamp without time zone DEFAULT now() NOT NULL,
    coletor_id integer,
    chave_idempotencia character varying(64),
    CONSTRAINT mov_caixa_lancamentos_tipo_dc_check CHECK (((tipo_dc = 'D'::bpchar) OR (tipo_dc = 'C'::bpchar)))
);


--
-- Name: mov_caixa_lancamentos_lancamento_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.mov_caixa_lancamentos_lancamento_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: mov_caixa_lancamentos_lancamento_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.mov_caixa_lancamentos_lancamento_id_seq OWNED BY public.mov_caixa_lancamentos.lancamento_id;


--
-- Name: mov_caixa_operacao; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.mov_caixa_operacao (
    operacao_id integer NOT NULL,
    descricao character varying(50) NOT NULL,
    tipo character varying(20) NOT NULL,
    ativo character(1) DEFAULT 'S'::bpchar NOT NULL,
    CONSTRAINT mov_caixa_operacao_ativo_check CHECK (((ativo = 'S'::bpchar) OR (ativo = 'N'::bpchar)))
);


--
-- Name: mov_caixa_operacao_operacao_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.mov_caixa_operacao_operacao_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: mov_caixa_operacao_operacao_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.mov_caixa_operacao_operacao_id_seq OWNED BY public.mov_caixa_operacao.operacao_id;


--
-- Name: mov_coleta_chave_excluida; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.mov_coleta_chave_excluida (
    coletor_id integer NOT NULL,
    chave_idempotencia character varying(64) NOT NULL,
    lancamento_id integer NOT NULL,
    vendedor_id integer NOT NULL,
    excluido_em timestamp without time zone DEFAULT now() NOT NULL
);


--
-- Name: mov_fechamento_dia; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.mov_fechamento_dia (
    fechamento_id integer NOT NULL,
    vendedor_id integer NOT NULL,
    data_referencia date NOT NULL,
    data_hora timestamp without time zone DEFAULT (now() AT TIME ZONE 'America/Sao_Paulo'::text) NOT NULL,
    resumo json
);


--
-- Name: mov_fechamento_dia_fechamento_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.mov_fechamento_dia_fechamento_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: mov_fechamento_dia_fechamento_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.mov_fechamento_dia_fechamento_id_seq OWNED BY public.mov_fechamento_dia.fechamento_id;


--
-- Name: mov_jb; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.mov_jb (
    jb_id integer NOT NULL,
    area_id integer NOT NULL,
    coletor_id integer NOT NULL,
    terminal_id integer NOT NULL,
    sorteios_ids text NOT NULL,
    sorteios_quantidade integer DEFAULT 1 NOT NULL,
    vendedor_id integer NOT NULL,
    bilhete_numero integer NOT NULL,
    data_hora timestamp without time zone,
    nome_cliente character varying(60),
    fone_cliente character varying(30),
    total_bilhete numeric(15,2),
    comissao_valor numeric(15,2),
    comissao_pago character(1) DEFAULT 'N'::bpchar NOT NULL,
    string_autorizacao character varying(60),
    cancelado character(1) DEFAULT 'N'::bpchar NOT NULL,
    cancelado_motivo character varying(200),
    data_reimpressao timestamp without time zone,
    reimpressao integer DEFAULT 0 NOT NULL,
    data_cancelamento timestamp without time zone,
    data_hora_servidor timestamp without time zone,
    chave_idempotencia character varying(64)
);


--
-- Name: mov_jb_jb_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.mov_jb_jb_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: mov_jb_jb_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.mov_jb_jb_id_seq OWNED BY public.mov_jb.jb_id;


--
-- Name: mov_jb_sort_palpite; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.mov_jb_sort_palpite (
    jb_palpites_id integer NOT NULL,
    jb_sorteio_id integer NOT NULL,
    jb_id integer NOT NULL,
    sorteio_id integer NOT NULL,
    modalidade_id integer NOT NULL,
    palpite character varying(200) NOT NULL,
    valor_palpite numeric(15,2),
    jogou_colocacao_01 character(1) DEFAULT 'N'::bpchar NOT NULL,
    jogou_colocacao_02 character(1) DEFAULT 'N'::bpchar NOT NULL,
    jogou_colocacao_03 character(1) DEFAULT 'N'::bpchar NOT NULL,
    jogou_colocacao_04 character(1) DEFAULT 'N'::bpchar NOT NULL,
    jogou_colocacao_05 character(1) DEFAULT 'N'::bpchar NOT NULL,
    jogou_colocacao_06 character(1) DEFAULT 'N'::bpchar NOT NULL,
    jogou_colocacao_07 character(1) DEFAULT 'N'::bpchar NOT NULL,
    jogou_colocacao_08 character(1) DEFAULT 'N'::bpchar NOT NULL,
    jogou_colocacao_09 character(1) DEFAULT 'N'::bpchar NOT NULL,
    jogou_colocacao_10 character(1) DEFAULT 'N'::bpchar NOT NULL,
    premio_colocacao_01 numeric(15,2) NOT NULL,
    premio_colocacao_02 numeric(15,2) NOT NULL,
    premio_colocacao_03 numeric(15,2) NOT NULL,
    premio_colocacao_04 numeric(15,2) NOT NULL,
    premio_colocacao_05 numeric(15,2) NOT NULL,
    premio_colocacao_06 numeric(15,2) NOT NULL,
    premio_colocacao_07 numeric(15,2) NOT NULL,
    premio_colocacao_08 numeric(15,2) NOT NULL,
    premio_colocacao_09 numeric(15,2) NOT NULL,
    premio_colocacao_10 numeric(15,2) NOT NULL,
    ganhou_colocacao_01 character(1) DEFAULT 'N'::bpchar NOT NULL,
    ganhou_colocacao_02 character(1) DEFAULT 'N'::bpchar NOT NULL,
    ganhou_colocacao_03 character(1) DEFAULT 'N'::bpchar NOT NULL,
    ganhou_colocacao_04 character(1) DEFAULT 'N'::bpchar NOT NULL,
    ganhou_colocacao_05 character(1) DEFAULT 'N'::bpchar NOT NULL,
    ganhou_colocacao_06 character(1) DEFAULT 'N'::bpchar NOT NULL,
    ganhou_colocacao_07 character(1) DEFAULT 'N'::bpchar NOT NULL,
    ganhou_colocacao_08 character(1) DEFAULT 'N'::bpchar NOT NULL,
    ganhou_colocacao_09 character(1) DEFAULT 'N'::bpchar NOT NULL,
    ganhou_colocacao_10 character(1) DEFAULT 'N'::bpchar NOT NULL,
    pago_colocacao_01 character(1) DEFAULT 'N'::bpchar NOT NULL,
    pago_colocacao_02 character(1) DEFAULT 'N'::bpchar NOT NULL,
    pago_colocacao_03 character(1) DEFAULT 'N'::bpchar NOT NULL,
    pago_colocacao_04 character(1) DEFAULT 'N'::bpchar NOT NULL,
    pago_colocacao_05 character(1) DEFAULT 'N'::bpchar NOT NULL,
    pago_colocacao_06 character(1) DEFAULT 'N'::bpchar NOT NULL,
    pago_colocacao_07 character(1) DEFAULT 'N'::bpchar NOT NULL,
    pago_colocacao_08 character(1) DEFAULT 'N'::bpchar NOT NULL,
    pago_colocacao_09 character(1) DEFAULT 'N'::bpchar NOT NULL,
    pago_colocacao_10 character(1) DEFAULT 'N'::bpchar NOT NULL,
    pago_data_colocacao_01 timestamp without time zone,
    pago_data_colocacao_02 timestamp without time zone,
    pago_data_colocacao_03 timestamp without time zone,
    pago_data_colocacao_04 timestamp without time zone,
    pago_data_colocacao_05 timestamp without time zone,
    pago_data_colocacao_06 timestamp without time zone,
    pago_data_colocacao_07 timestamp without time zone,
    pago_data_colocacao_08 timestamp without time zone,
    pago_data_colocacao_09 timestamp without time zone,
    pago_data_colocacao_10 timestamp without time zone,
    processado_colocacao_01 character(1) DEFAULT 'N'::bpchar NOT NULL,
    processado_colocacao_02 character(1) DEFAULT 'N'::bpchar NOT NULL,
    processado_colocacao_03 character(1) DEFAULT 'N'::bpchar NOT NULL,
    processado_colocacao_04 character(1) DEFAULT 'N'::bpchar NOT NULL,
    processado_colocacao_05 character(1) DEFAULT 'N'::bpchar NOT NULL,
    processado_colocacao_06 character(1) DEFAULT 'N'::bpchar NOT NULL,
    processado_colocacao_07 character(1) DEFAULT 'N'::bpchar NOT NULL,
    processado_colocacao_08 character(1) DEFAULT 'N'::bpchar NOT NULL,
    processado_colocacao_09 character(1) DEFAULT 'N'::bpchar NOT NULL,
    processado_colocacao_10 character(1) DEFAULT 'N'::bpchar NOT NULL,
    pago_usuario_id integer,
    ganhou_premio_total numeric DEFAULT 0,
    pago_premio_total character(1) DEFAULT 'N'::bpchar NOT NULL,
    pago_data_premio_total timestamp without time zone
);


--
-- Name: mov_jb_sort_palpite_jb_palpites_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.mov_jb_sort_palpite_jb_palpites_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: mov_jb_sort_palpite_jb_palpites_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.mov_jb_sort_palpite_jb_palpites_id_seq OWNED BY public.mov_jb_sort_palpite.jb_palpites_id;


--
-- Name: mov_jb_descarte; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.mov_jb_descarte (
    vendedor_id integer NOT NULL,
    chave_idempotencia character varying(64) NOT NULL,
    descartado_em timestamp without time zone DEFAULT now() NOT NULL
);


--
-- Name: mov_jb_sorteio; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.mov_jb_sorteio (
    jb_sorteio_id integer NOT NULL,
    jb_id integer NOT NULL,
    sorteio_id integer NOT NULL,
    modalidade_id integer NOT NULL,
    palpites character varying(2000) NOT NULL,
    palpites_quantidade integer DEFAULT 1 NOT NULL,
    colocao_inicial integer DEFAULT 1 NOT NULL,
    colocao_final integer DEFAULT 1 NOT NULL,
    valor_palpites numeric(15,2) NOT NULL,
    total_sorteio numeric(15,2) NOT NULL,
    comissao_sorteio numeric(15,2) NOT NULL,
    sorteado character(1) DEFAULT 'N'::bpchar NOT NULL,
    sorteado_colocacao character varying(30) DEFAULT '0'::character varying,
    sorteado_valor numeric(15,2) NOT NULL,
    sorteado_pago character(1) DEFAULT 'N'::bpchar NOT NULL,
    previsao_premio numeric(15,2),
    sorteado_valor_pago numeric(15,2) DEFAULT 0,
    pago_em timestamp without time zone,
    pago_usuario_id integer,
    pagamento_chave character varying(64)
);


--
-- Name: mov_jb_sorteio_jb_sorteio_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.mov_jb_sorteio_jb_sorteio_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: mov_jb_sorteio_jb_sorteio_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.mov_jb_sorteio_jb_sorteio_id_seq OWNED BY public.mov_jb_sorteio.jb_sorteio_id;


--
-- Name: mov_sorteio; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.mov_sorteio (
    sorteio_id integer NOT NULL,
    extracao_id integer NOT NULL,
    sorteio_numero integer NOT NULL,
    data_sorteio date,
    hora_sorteio time without time zone,
    situacao character(1) DEFAULT 'A'::bpchar,
    numeros_sorteados character varying(200)
);


--
-- Name: mov_sorteio_sorteio_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.mov_sorteio_sorteio_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: mov_sorteio_sorteio_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.mov_sorteio_sorteio_id_seq OWNED BY public.mov_sorteio.sorteio_id;


--
-- Name: system_access_log; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_access_log (
    id integer NOT NULL,
    sessionid character varying(256),
    login character varying(256),
    login_time character varying(20),
    login_year character varying(4),
    login_month character varying(2),
    login_day character varying(2),
    logout_time character varying(20),
    impersonated character(1),
    access_ip character varying(45),
    impersonated_by character varying(200)
);


--
-- Name: system_access_notification_log; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_access_notification_log (
    id integer NOT NULL,
    login character varying(256),
    email character varying(256),
    ip_address character varying(256),
    login_time character varying(256)
);


--
-- Name: system_change_log; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_change_log (
    id integer NOT NULL,
    logdate character varying(20),
    login character varying(256),
    tablename character varying(256),
    primarykey character varying(256),
    pkvalue character varying(256),
    operation character varying(256),
    columnname character varying(256),
    oldvalue text,
    newvalue text,
    access_ip character varying(256),
    transaction_id character varying(256),
    log_trace text,
    session_id character varying(256),
    class_name character varying(256),
    php_sapi character varying(256),
    log_year character varying(4),
    log_month character varying(2),
    log_day character varying(2)
);


--
-- Name: system_document; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_document (
    id integer NOT NULL,
    system_user_id integer,
    title character varying(256),
    description text,
    submission_date date,
    archive_date date,
    filename character varying(512),
    in_trash character(1),
    system_folder_id integer,
    content text,
    content_type character varying(100)
);


--
-- Name: system_document_bookmark; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_document_bookmark (
    id integer NOT NULL,
    system_user_id integer,
    system_document_id integer
);


--
-- Name: system_document_group; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_document_group (
    id integer NOT NULL,
    document_id integer,
    system_group_id integer
);


--
-- Name: system_document_user; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_document_user (
    id integer NOT NULL,
    document_id integer,
    system_user_id integer
);


--
-- Name: system_folder; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_folder (
    id integer NOT NULL,
    system_user_id integer,
    created_at character varying(20),
    name character varying(256) NOT NULL,
    in_trash character(1),
    system_folder_parent_id integer
);


--
-- Name: system_folder_bookmark; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_folder_bookmark (
    id integer NOT NULL,
    system_user_id integer,
    system_folder_id integer
);


--
-- Name: system_folder_group; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_folder_group (
    id integer NOT NULL,
    system_folder_id integer,
    system_group_id integer
);


--
-- Name: system_folder_user; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_folder_user (
    id integer NOT NULL,
    system_folder_id integer,
    system_user_id integer
);


--
-- Name: system_group; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_group (
    id integer NOT NULL,
    name character varying(256)
);


--
-- Name: system_group_program; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_group_program (
    id integer NOT NULL,
    system_group_id integer,
    system_program_id integer
);


--
-- Name: system_message; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_message (
    id integer NOT NULL,
    system_user_id integer,
    system_user_to_id integer,
    subject character varying(256),
    message text,
    dt_message character varying(20),
    checked character(1),
    removed character(1),
    viewed character(1),
    attachments text
);


--
-- Name: system_message_tag; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_message_tag (
    id integer NOT NULL,
    system_message_id integer NOT NULL,
    tag character varying(256) NOT NULL
);


--
-- Name: system_notification; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_notification (
    id integer NOT NULL,
    system_user_id integer,
    system_user_to_id integer,
    subject character varying(256),
    message text,
    dt_message character varying(20),
    action_url text,
    action_label character varying(256),
    icon character varying(100),
    checked character(1)
);


--
-- Name: system_post; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_post (
    id integer NOT NULL,
    system_user_id integer,
    title character varying(256) NOT NULL,
    content text NOT NULL,
    created_at character varying(20),
    updated_at character varying(20),
    updated_by integer,
    active character(1) DEFAULT 'Y'::bpchar NOT NULL
);


--
-- Name: system_post_comment; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_post_comment (
    id integer NOT NULL,
    comment text NOT NULL,
    system_user_id integer NOT NULL,
    system_post_id integer NOT NULL,
    created_at character varying(20)
);


--
-- Name: system_post_like; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_post_like (
    id integer NOT NULL,
    system_user_id integer,
    system_post_id integer NOT NULL,
    created_at character varying(20)
);


--
-- Name: system_post_share_group; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_post_share_group (
    id integer NOT NULL,
    system_group_id integer,
    system_post_id integer NOT NULL
);


--
-- Name: system_post_tag; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_post_tag (
    id integer NOT NULL,
    system_post_id integer NOT NULL,
    tag character varying(256) NOT NULL
);


--
-- Name: system_preference; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_preference (
    id character varying(256),
    value text
);


--
-- Name: system_program; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_program (
    id integer NOT NULL,
    name character varying(256),
    controller character varying(256)
);


--
-- Name: system_program_method_role; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_program_method_role (
    id integer NOT NULL,
    system_program_id integer,
    system_role_id integer,
    method_name character varying(256)
);


--
-- Name: system_request_log; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_request_log (
    id integer NOT NULL,
    endpoint text,
    logdate character varying(256),
    log_year character varying(4),
    log_month character varying(2),
    log_day character varying(2),
    session_id character varying(256),
    login character varying(256),
    access_ip character varying(256),
    class_name character varying(256),
    class_method character varying(256),
    http_host character varying(256),
    server_port character varying(256),
    request_uri text,
    request_method character varying(256),
    query_string text,
    request_headers text,
    request_body text,
    request_duration integer
);


--
-- Name: system_role; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_role (
    id integer NOT NULL,
    name character varying(256),
    custom_code character varying(256)
);


--
-- Name: system_schedule; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_schedule (
    id integer NOT NULL,
    schedule_type character(1),
    title character varying(256),
    class_name character varying(256),
    method character varying(256),
    monthday character(2),
    weekday character(1),
    hour character(2),
    minute character(2),
    active character(1)
);


--
-- Name: system_schedule_log; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_schedule_log (
    id integer NOT NULL,
    logdate character varying(19),
    title character varying(256),
    class_name character varying(256),
    method character varying(256),
    status character varying(1),
    message text
);


--
-- Name: system_sql_changes; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_sql_changes (
    id integer NOT NULL,
    db_name character varying(200),
    sql_date character varying(20),
    sql_hash character varying(32),
    sql_command text
);


--
-- Name: system_sql_log; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_sql_log (
    id integer NOT NULL,
    logdate character varying(20),
    login character varying(256),
    database_name character varying(256),
    sql_command text,
    statement_type character varying(256),
    access_ip character varying(45),
    transaction_id character varying(256),
    log_trace text,
    session_id character varying(256),
    class_name character varying(256),
    php_sapi character varying(256),
    request_id character varying(256),
    log_year character varying(4),
    log_month character varying(2),
    log_day character varying(2)
);


--
-- Name: system_unit; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_unit (
    id integer NOT NULL,
    name character varying(256),
    connection_name character varying(256),
    custom_code character varying(256)
);


--
-- Name: system_user_area; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_user_area (
    user_id integer NOT NULL,
    area_id integer NOT NULL
);


--
-- Name: system_user_area_user_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.system_user_area_user_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: system_user_area_user_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.system_user_area_user_id_seq OWNED BY public.system_user_area.user_id;


--
-- Name: system_user_group; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_user_group (
    id integer NOT NULL,
    system_user_id integer,
    system_group_id integer
);


--
-- Name: system_user_old_password; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_user_old_password (
    id integer NOT NULL,
    system_user_id integer,
    password character varying(256),
    created_at character varying(20)
);


--
-- Name: system_user_program; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_user_program (
    id integer NOT NULL,
    system_user_id integer,
    system_program_id integer
);


--
-- Name: system_user_role; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_user_role (
    id integer NOT NULL,
    system_user_id integer,
    system_role_id integer
);


--
-- Name: system_user_unit; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_user_unit (
    id integer NOT NULL,
    system_user_id integer,
    system_unit_id integer
);


--
-- Name: system_users; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_users (
    id integer NOT NULL,
    name character varying(256),
    login character varying(256),
    password character varying(256),
    email character varying(256),
    accepted_term_policy character(1),
    phone character varying(256),
    address character varying(256),
    function_name character varying(256),
    about text,
    accepted_term_policy_at character varying(20),
    accepted_term_policy_data text,
    frontpage_id integer,
    system_unit_id integer,
    active character(1),
    custom_code character varying(256),
    otp_secret character varying(256)
);


--
-- Name: system_wiki_page; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_wiki_page (
    id integer NOT NULL,
    system_user_id integer,
    created_at character varying(20),
    updated_at character varying(20),
    title character varying(256) NOT NULL,
    description character varying(256),
    content text NOT NULL,
    active character(1) DEFAULT 'Y'::bpchar NOT NULL,
    searchable character(1) DEFAULT 'Y'::bpchar NOT NULL,
    updated_by integer
);


--
-- Name: system_wiki_share_group; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_wiki_share_group (
    id integer NOT NULL,
    system_group_id integer,
    system_wiki_page_id integer NOT NULL
);


--
-- Name: system_wiki_tag; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.system_wiki_tag (
    id integer NOT NULL,
    system_wiki_page_id integer NOT NULL,
    tag character varying(256) NOT NULL
);


--
-- Name: varnumerossorteados; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.varnumerossorteados (
    extraidigitosdireitaarray text
);


--
-- Name: vw_caixa_result; Type: VIEW; Schema: public; Owner: -
--

CREATE VIEW public.vw_caixa_result AS
 SELECT mov_caixa.caixa_id,
    mov_caixa.data,
    mov_caixa.vendedor_id,
    mov_caixa.anterior,
    mov_caixa.entrada,
    mov_caixa.saida,
    ((mov_caixa.anterior + mov_caixa.entrada) - mov_caixa.saida) AS saldo,
    mov_caixa.fechado
   FROM public.mov_caixa;


--
-- Name: vw_comprovante; Type: VIEW; Schema: public; Owner: -
--

CREATE VIEW public.vw_comprovante AS
 SELECT mov_bilhetinho.bilhetinho_id,
    mov_bilhetinho.sorteios_quantidade,
    mov_bilhetinho.vendedor_id,
    mov_bilhetinho.bilhete_numero,
    mov_bilhetinho.data_hora,
    mov_bilhetinho.nome_cliente,
    mov_bilhetinho.fone_cliente,
    mov_bilhetinho.total_bilhetinho,
    mov_bilhetinho.string_autorizacao,
    mov_bilhetinho_sorteio.sorteio_id,
    mov_bilhetinho_sorteio.modalidade_id,
    mov_bilhetinho_sorteio.palpites,
    mov_bilhetinho_sorteio.palpites_quantidade,
    mov_bilhetinho_sorteio.valor_palpites,
    mov_bilhetinho_sorteio.total_sorteio,
    mov_bilhetinho.reimpressao
   FROM (public.mov_bilhetinho
     JOIN public.mov_bilhetinho_sorteio ON ((mov_bilhetinho.bilhetinho_id = mov_bilhetinho_sorteio.bilhetinho_id)));


--
-- Name: vw_confere; Type: VIEW; Schema: public; Owner: -
--

CREATE VIEW public.vw_confere AS
 SELECT p.jb_id AS nsu,
    p.sorteio_id AS sorteio,
    p.modalidade_id AS modalidade,
    p.palpite,
    p.premio_colocacao_01,
    p.valor_palpite,
    p.jogou_colocacao_01,
    p.jogou_colocacao_02,
    p.jogou_colocacao_03,
    p.jogou_colocacao_04,
    p.jogou_colocacao_05,
    p.jogou_colocacao_06,
    p.jogou_colocacao_07,
    p.jogou_colocacao_08,
    p.jogou_colocacao_09,
    p.jogou_colocacao_10,
    j.descricao AS apresentacao,
    m.jogo_id
   FROM ((public.mov_jb_sort_palpite p
     JOIN public.cad_modalidade m ON ((m.modalidade_id = p.modalidade_id)))
     JOIN public.int_jogo j ON ((j.jogo_id = m.jogo_id)));


--
-- Name: vw_modalidade; Type: VIEW; Schema: public; Owner: -
--

CREATE VIEW public.vw_modalidade AS
 SELECT cad_modalidade.modalidade_id,
    cad_modalidade.jogo_id,
    cad_modalidade.apresentacao,
        CASE
            WHEN (cad_modalidade.jogo_id = 3) THEN ( SELECT cad_modalidade_1.multiplicador
               FROM public.cad_modalidade cad_modalidade_1
              WHERE (cad_modalidade_1.jogo_id = 2))
            WHEN (cad_modalidade.jogo_id = 5) THEN ( SELECT cad_modalidade_1.multiplicador
               FROM public.cad_modalidade cad_modalidade_1
              WHERE (cad_modalidade_1.jogo_id = 4))
            WHEN (cad_modalidade.jogo_id = ANY (ARRAY[9, 10])) THEN ( SELECT sum(cad_modalidade_1.multiplicador) AS sum
               FROM public.cad_modalidade cad_modalidade_1
              WHERE (cad_modalidade_1.jogo_id = ANY (ARRAY[2, 4])))
            WHEN (cad_modalidade.jogo_id = 18) THEN ( SELECT sum(cad_modalidade_1.multiplicador) AS sum
               FROM public.cad_modalidade cad_modalidade_1
              WHERE (cad_modalidade_1.jogo_id = ANY (ARRAY[2, 4, 8])))
            WHEN (cad_modalidade.jogo_id = 19) THEN ( SELECT sum(cad_modalidade_1.multiplicador) AS sum
               FROM public.cad_modalidade cad_modalidade_1
              WHERE (cad_modalidade_1.jogo_id = ANY (ARRAY[4, 8])))
            ELSE cad_modalidade.multiplicador
        END AS multiplicador,
    cad_modalidade.multiplicador_colocacao_01,
    cad_modalidade.multiplicador_colocacao_02,
    cad_modalidade.multiplicador_colocacao_03,
    cad_modalidade.multiplicador_colocacao_04,
    cad_modalidade.multiplicador_colocacao_05,
    cad_modalidade.ativo
   FROM public.cad_modalidade
  ORDER BY cad_modalidade.jogo_id;


--
-- Name: vw_premiojb; Type: VIEW; Schema: public; Owner: -
--

CREATE VIEW public.vw_premiojb AS
 SELECT mov_jb.data_hora,
    cad_area.descricao,
    cad_vendedor.nome,
    mov_jb_sorteio.total_sorteio,
    mov_jb_sorteio.comissao_sorteio,
    (mov_jb_sorteio.total_sorteio - mov_jb_sorteio.comissao_sorteio) AS liquido,
    mov_jb_sorteio.sorteado_valor AS valor_premio,
    mov_jb_sorteio.sorteado_valor_pago AS premio_pago,
    mov_jb.cancelado,
    mov_jb.vendedor_id,
    mov_jb.coletor_id,
    mov_jb.area_id,
    int_jogo.filtro_banca
   FROM (((((public.mov_jb
     JOIN public.cad_area ON ((mov_jb.area_id = cad_area.area_id)))
     JOIN public.cad_vendedor ON ((mov_jb.vendedor_id = cad_vendedor.vendedor_id)))
     JOIN public.mov_jb_sorteio ON ((mov_jb.jb_id = mov_jb_sorteio.jb_id)))
     JOIN public.cad_modalidade ON ((cad_modalidade.modalidade_id = mov_jb_sorteio.modalidade_id)))
     JOIN public.int_jogo ON ((int_jogo.jogo_id = cad_modalidade.jogo_id)));


--
-- Name: vw_sorteio; Type: VIEW; Schema: public; Owner: -
--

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
    cad_extracao.filtro_banca,
    cad_extracao.limite_palpite
   FROM (public.mov_sorteio
     JOIN public.cad_extracao ON ((cad_extracao.extracao_id = mov_sorteio.extracao_id)));


--
-- Name: vw_venda; Type: VIEW; Schema: public; Owner: -
--

CREATE VIEW public.vw_venda AS
 SELECT mov_bilhetinho_sorteio.bilhetinho_id AS nsu,
    mov_bilhetinho.data_hora,
    cad_vendedor.nome AS vendedor,
    mov_bilhetinho.bilhete_numero AS poule,
    mov_bilhetinho_sorteio.palpites,
    mov_bilhetinho.nome_cliente AS cliente,
    mov_bilhetinho.fone_cliente AS fone,
        CASE mov_bilhetinho.cancelado
            WHEN 'S'::bpchar THEN 'CANCELADO'::text
            WHEN 'N'::bpchar THEN 'ATIVO'::text
            ELSE NULL::text
        END AS situacao,
    cad_extracao.descricao AS extracao,
    cad_extracao.descricao_mobile AS reduzida,
    mov_bilhetinho_sorteio.comissao_sorteio,
    mov_bilhetinho_sorteio.total_sorteio,
    mov_bilhetinho.string_autorizacao AS md5,
    mov_bilhetinho.sorteios_quantidade AS qtde_sorteio,
    mov_bilhetinho_sorteio.palpites_quantidade AS qtde_palpites,
    mov_bilhetinho.reimpressao,
    mov_bilhetinho.data_reimpressao,
    mov_bilhetinho_sorteio.sorteado,
    mov_bilhetinho_sorteio.sorteado_valor,
    mov_bilhetinho_sorteio.sorteado_colocacao,
    mov_bilhetinho_sorteio.sorteado_pago,
    mov_bilhetinho.area_id,
    cad_extracao.extracao_id,
    mov_bilhetinho.coletor_id,
    mov_bilhetinho.vendedor_id,
    mov_bilhetinho.cancelado
   FROM ((((public.mov_bilhetinho_sorteio
     JOIN public.mov_bilhetinho ON ((mov_bilhetinho_sorteio.bilhetinho_id = mov_bilhetinho.bilhetinho_id)))
     JOIN public.cad_vendedor ON ((mov_bilhetinho.vendedor_id = cad_vendedor.vendedor_id)))
     JOIN public.mov_sorteio ON ((mov_bilhetinho_sorteio.sorteio_id = mov_sorteio.sorteio_id)))
     JOIN public.cad_extracao ON ((mov_sorteio.extracao_id = cad_extracao.extracao_id)));


--
-- Name: vw_venda_papitejb; Type: VIEW; Schema: public; Owner: -
--

CREATE VIEW public.vw_venda_papitejb AS
 SELECT p.jb_id,
    p.sorteio_id AS jb_sorteio_id,
    p.modalidade_id,
    p.premio_colocacao_01,
    m.jogo_id,
    j.descricao AS modalidade
   FROM ((public.mov_jb_sort_palpite p
     JOIN public.cad_modalidade m ON ((m.modalidade_id = p.modalidade_id)))
     JOIN public.int_jogo j ON ((j.jogo_id = m.jogo_id)));


--
-- Name: vw_vendajb; Type: VIEW; Schema: public; Owner: -
--

CREATE VIEW public.vw_vendajb AS
 SELECT mov_jb_sorteio.jb_id AS nsu,
    mov_jb_sorteio.sorteio_id,
    mov_jb.data_hora,
    cad_vendedor.nome AS vendedor,
    int_jogo.descricao AS modalidade,
    mov_jb.bilhete_numero AS poule,
    mov_jb_sorteio.palpites,
    mov_jb.nome_cliente AS cliente,
    mov_jb.fone_cliente AS fone,
        CASE mov_jb.cancelado
            WHEN 'S'::bpchar THEN 'CANCELADO'::text
            WHEN 'N'::bpchar THEN 'ATIVO'::text
            ELSE NULL::text
        END AS situacao,
    cad_extracao.descricao AS extracao,
    cad_extracao.descricao_mobile AS reduzida,
    mov_jb_sorteio.comissao_sorteio,
    mov_jb_sorteio.total_sorteio,
    mov_jb.string_autorizacao AS md5,
    mov_jb.sorteios_quantidade AS qtde_sorteio,
    mov_jb_sorteio.palpites_quantidade AS qtde_palpites,
    mov_jb.reimpressao,
    mov_jb.data_reimpressao,
    mov_jb_sorteio.sorteado,
    mov_jb_sorteio.sorteado_valor,
    mov_jb_sorteio.sorteado_colocacao,
    mov_jb_sorteio.sorteado_pago,
    mov_jb.area_id,
    cad_extracao.extracao_id,
    mov_jb.coletor_id,
    mov_jb.vendedor_id,
    mov_jb.cancelado,
    mov_jb_sorteio.valor_palpites,
    mov_jb_sorteio.colocao_inicial,
    mov_jb_sorteio.colocao_final,
    mov_jb.total_bilhete,
    mov_jb_sorteio.modalidade_id,
    mov_jb_sorteio.previsao_premio,
    mov_jb_sorteio.jb_sorteio_id,
    cad_modalidade.apresentacao,
    mov_jb_sorteio.sorteado_valor_pago,
    cad_extracao.hora_limite,
    mov_sorteio.data_sorteio,
    mov_sorteio.numeros_sorteados,
    (mov_jb_sorteio.valor_palpites * cad_modalidade.multiplicador_colocacao_01) AS previsao_premio_01,
    (mov_jb_sorteio.valor_palpites * cad_modalidade.multiplicador_colocacao_02) AS previsao_premio_02,
    (mov_jb_sorteio.valor_palpites * cad_modalidade.multiplicador_colocacao_03) AS previsao_premio_03,
    (mov_jb_sorteio.valor_palpites * cad_modalidade.multiplicador_colocacao_04) AS previsao_premio_04,
    (mov_jb_sorteio.valor_palpites * cad_modalidade.multiplicador_colocacao_05) AS previsao_premio_05,
    int_jogo.jogo_id,
    mov_sorteio.sorteio_numero,
    int_jogo.filtro_banca
   FROM ((((((public.mov_jb_sorteio
     JOIN public.mov_jb ON ((mov_jb_sorteio.jb_id = mov_jb.jb_id)))
     JOIN public.cad_modalidade ON ((cad_modalidade.modalidade_id = mov_jb_sorteio.modalidade_id)))
     JOIN public.int_jogo ON ((int_jogo.jogo_id = cad_modalidade.jogo_id)))
     JOIN public.cad_vendedor ON ((mov_jb.vendedor_id = cad_vendedor.vendedor_id)))
     JOIN public.mov_sorteio ON ((mov_jb_sorteio.sorteio_id = mov_sorteio.sorteio_id)))
     JOIN public.cad_extracao ON ((mov_sorteio.extracao_id = cad_extracao.extracao_id)));


--
-- Name: cad_area area_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_area ALTER COLUMN area_id SET DEFAULT nextval('public.cad_area_area_id_seq'::regclass);


--
-- Name: cad_coletor coletor_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_coletor ALTER COLUMN coletor_id SET DEFAULT nextval('public.cad_coletor_coletor_id_seq'::regclass);


--
-- Name: cad_extracao extracao_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_extracao ALTER COLUMN extracao_id SET DEFAULT nextval('public.cad_extracao_extracao_id_seq'::regclass);


--
-- Name: cad_modalidade modalidade_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_modalidade ALTER COLUMN modalidade_id SET DEFAULT nextval('public.cad_modalidade_modalidade_id_seq'::regclass);


--
-- Name: cad_modalidade_bilhetinho modalidade_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_modalidade_bilhetinho ALTER COLUMN modalidade_id SET DEFAULT nextval('public.cad_modalidade_bilhetinho_modalidade_id_seq'::regclass);


--
-- Name: cad_modalidade_jb modalidade_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_modalidade_jb ALTER COLUMN modalidade_id SET DEFAULT nextval('public.cad_modalidade_jb_modalidade_id_seq'::regclass);


--
-- Name: cad_pessoas pessoa_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_pessoas ALTER COLUMN pessoa_id SET DEFAULT nextval('public.cad_pessoas_pessoa_id_seq'::regclass);


--
-- Name: cad_terminal terminal_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_terminal ALTER COLUMN terminal_id SET DEFAULT nextval('public.cad_terminal_terminal_id_seq'::regclass);


--
-- Name: cad_vendedor vendedor_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_vendedor ALTER COLUMN vendedor_id SET DEFAULT nextval('public.cad_vendedor_vendedor_id_seq'::regclass);


--
-- Name: cfg_area_comissao_modalidade area_comissao_modalidade_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_area_comissao_modalidade ALTER COLUMN area_comissao_modalidade_id SET DEFAULT nextval('public.cfg_area_comissao_modalidade_area_comissao_modalidade_id_seq'::regclass);


--
-- Name: cfg_area_cotacao area_cotacao_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_area_cotacao ALTER COLUMN area_cotacao_id SET DEFAULT nextval('public.cfg_area_cotacao_area_cotacao_id_seq'::regclass);


--
-- Name: cfg_area_extracao area_extracao_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_area_extracao ALTER COLUMN area_extracao_id SET DEFAULT nextval('public.cfg_area_extracao_area_extracao_id_seq'::regclass);


--
-- Name: cfg_area_limite area_limite_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_area_limite ALTER COLUMN area_limite_id SET DEFAULT nextval('public.cfg_area_limite_area_limite_id_seq'::regclass);


--
-- Name: cfg_coletor_area coletor_area_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_coletor_area ALTER COLUMN coletor_area_id SET DEFAULT nextval('public.cfg_coletor_area_coletor_area_id_seq'::regclass);


--
-- Name: cfg_extracao_descarga extracao_descarga_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_extracao_descarga ALTER COLUMN extracao_descarga_id SET DEFAULT nextval('public.cfg_extracao_descarga_extracao_descarga_id_seq'::regclass);


--
-- Name: cfg_extracao_modalidade extracao_modalidade_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_extracao_modalidade ALTER COLUMN extracao_modalidade_id SET DEFAULT nextval('public.cfg_extracao_modalidade_extracao_modalidade_id_seq'::regclass);


--
-- Name: cfg_grade_comissao grade_comissao_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_grade_comissao ALTER COLUMN grade_comissao_id SET DEFAULT nextval('public.cfg_grade_comissao_grade_comissao_id_seq'::regclass);


--
-- Name: cfg_grade_comissao_itens grade_comissao_itens_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_grade_comissao_itens ALTER COLUMN grade_comissao_itens_id SET DEFAULT nextval('public.cfg_grade_comissao_itens_grade_comissao_itens_id_seq'::regclass);


--
-- Name: cfg_palpite_cotado palpite_cotado_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_palpite_cotado ALTER COLUMN palpite_cotado_id SET DEFAULT nextval('public.cfg_palpite_cotado_palpite_cotado_id_seq'::regclass);


--
-- Name: cfg_parametros parametros_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_parametros ALTER COLUMN parametros_id SET DEFAULT nextval('public.cfg_parametros_parametros_id_seq'::regclass);


--
-- Name: cfg_vendedor_mod_comissao vendedor_mod_comissao_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_vendedor_mod_comissao ALTER COLUMN vendedor_mod_comissao_id SET DEFAULT nextval('public.cfg_vendedor_mod_comissao_vendedor_mod_comissao_id_seq'::regclass);


--
-- Name: data_jb_sort_palpite data_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.data_jb_sort_palpite ALTER COLUMN data_id SET DEFAULT nextval('public.data_jb_sort_palpite_data_id_seq'::regclass);


--
-- Name: int_config config_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.int_config ALTER COLUMN config_id SET DEFAULT nextval('public.int_config_config_id_seq'::regclass);


--
-- Name: int_grupo final_grupo_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.int_grupo ALTER COLUMN final_grupo_id SET DEFAULT nextval('public.int_grupo_final_grupo_id_seq'::regclass);


--
-- Name: int_jogo jogo_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.int_jogo ALTER COLUMN jogo_id SET DEFAULT nextval('public.int_jogo_jogo_id_seq'::regclass);


--
-- Name: mov_bilhetinho bilhetinho_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_bilhetinho ALTER COLUMN bilhetinho_id SET DEFAULT nextval('public.mov_bilhetinho_bilhetinho_id_seq'::regclass);


--
-- Name: mov_bilhetinho_sort_palpite bilhetinho_palpites_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_bilhetinho_sort_palpite ALTER COLUMN bilhetinho_palpites_id SET DEFAULT nextval('public.mov_bilhetinho_sort_palpite_bilhetinho_palpites_id_seq'::regclass);


--
-- Name: mov_bilhetinho_sorteio bilhetinho_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_bilhetinho_sorteio ALTER COLUMN bilhetinho_id SET DEFAULT nextval('public.mov_bilhetinho_sorteio_bilhetinho_id_seq'::regclass);


--
-- Name: mov_caixa caixa_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_caixa ALTER COLUMN caixa_id SET DEFAULT nextval('public.mov_caixa_caixa_id_seq'::regclass);


--
-- Name: mov_caixa_lancamentos lancamento_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_caixa_lancamentos ALTER COLUMN lancamento_id SET DEFAULT nextval('public.mov_caixa_lancamentos_lancamento_id_seq'::regclass);


--
-- Name: mov_caixa_operacao operacao_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_caixa_operacao ALTER COLUMN operacao_id SET DEFAULT nextval('public.mov_caixa_operacao_operacao_id_seq'::regclass);


--
-- Name: mov_fechamento_dia fechamento_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_fechamento_dia ALTER COLUMN fechamento_id SET DEFAULT nextval('public.mov_fechamento_dia_fechamento_id_seq'::regclass);


--
-- Name: mov_jb jb_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb ALTER COLUMN jb_id SET DEFAULT nextval('public.mov_jb_jb_id_seq'::regclass);


--
-- Name: mov_jb_sort_palpite jb_palpites_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb_sort_palpite ALTER COLUMN jb_palpites_id SET DEFAULT nextval('public.mov_jb_sort_palpite_jb_palpites_id_seq'::regclass);


--
-- Name: mov_jb_sorteio jb_sorteio_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb_sorteio ALTER COLUMN jb_sorteio_id SET DEFAULT nextval('public.mov_jb_sorteio_jb_sorteio_id_seq'::regclass);


--
-- Name: mov_sorteio sorteio_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_sorteio ALTER COLUMN sorteio_id SET DEFAULT nextval('public.mov_sorteio_sorteio_id_seq'::regclass);


--
-- Name: system_user_area user_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_user_area ALTER COLUMN user_id SET DEFAULT nextval('public.system_user_area_user_id_seq'::regclass);


--
-- Data for Name: cad_area; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: cad_coletor; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: cad_extracao; Type: TABLE DATA; Schema: public; Owner: -
--

INSERT INTO public.cad_extracao (extracao_id, filtro_banca, descricao, descricao_mobile, hora_limite, segunda, terca, quarta, quinta, sexta, sabado, domingo, premiacao_maxima, ultimo_sorteio_numero, gerar_restante, ativo, dia_sorteio_inicial, extracao_instantanea, calculo_id, limite_palpite) VALUES (3, 2, 'HQUININHA', 'HQUINA', '19:00:00', 'S', 'S', 'S', 'S', 'S', 'S', 'N', 0, 0, 'N', 'S', '2026-05-06', 'N', 1, NULL);
INSERT INTO public.cad_extracao (extracao_id, filtro_banca, descricao, descricao_mobile, hora_limite, segunda, terca, quarta, quinta, sexta, sabado, domingo, premiacao_maxima, ultimo_sorteio_numero, gerar_restante, ativo, dia_sorteio_inicial, extracao_instantanea, calculo_id, limite_palpite) VALUES (4, 3, 'HSENINHA', 'HSENA', '19:00:00', 'N', 'S', 'N', 'S', 'N', 'S', 'N', 0, 0, 'N', 'S', '2026-05-06', 'N', 1, NULL);
INSERT INTO public.cad_extracao (extracao_id, filtro_banca, descricao, descricao_mobile, hora_limite, segunda, terca, quarta, quinta, sexta, sabado, domingo, premiacao_maxima, ultimo_sorteio_numero, gerar_restante, ativo, dia_sorteio_inicial, extracao_instantanea, calculo_id, limite_palpite) VALUES (5, 4, 'HLOTINHA', 'HLOT', '19:00:00', 'S', 'S', 'S', 'S', 'S', 'S', 'N', 0, 0, 'N', 'S', '2026-05-06', 'N', 1, NULL);


--
-- Data for Name: cad_modalidade; Type: TABLE DATA; Schema: public; Owner: -
--

INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (1, 27, 5, 'Seninha 18', 18.00, 0.00, 15.00, 0.00, 'S', 1300.00, 39.00, 0.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (2, 27, 6, 'Seninha 19', 19.00, 0.00, 22.00, 0.00, 'S', 900.00, 27.00, 0.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (4, 27, 4, 'Seninha 17', 17.00, 0.00, 11.00, 0.00, 'S', 1800.00, 54.00, 0.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (5, 25, 1, 'Quininha 13', 13.00, 0.00, 5.00, 0.00, 'S', 4000.00, 120.00, 15.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (6, 25, 2, 'Quininha 14', 14.00, 0.00, 7.00, 0.00, 'S', 3000.00, 90.00, 12.50, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (7, 25, 3, 'Quininha 15', 15.00, 0.00, 8.00, 0.00, 'S', 2500.00, 75.00, 10.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (8, 25, 4, 'Quininha 16', 16.00, 0.00, 10.00, 0.00, 'S', 2000.00, 60.00, 7.50, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (9, 27, 1, 'Seninha 14', 14.00, 0.00, 5.00, 0.00, 'S', 6000.00, 180.00, 30.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (10, 27, 2, 'Seninha 15', 15.00, 0.00, 5.00, 0.00, 'S', 4000.00, 120.00, 25.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (11, 27, 3, 'Seninha 16', 16.00, 0.00, 7.00, 0.00, 'S', 2600.00, 78.00, 15.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (12, 27, 11, 'Seninha 40', 40.00, 0.00, 1000.00, 0.00, 'S', 8.00, 0.25, 0.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (13, 27, 10, 'Seninha 35', 35.00, 0.00, 500.00, 0.00, 'S', 18.00, 0.54, 0.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (14, 27, 9, 'Seninha 30', 30.00, 0.00, 200.00, 0.00, 'S', 48.00, 1.45, 0.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (15, 27, 8, 'Seninha 25', 25.00, 0.00, 100.00, 0.00, 'S', 150.00, 4.50, 0.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (16, 27, 7, 'Seninha 20', 20.00, 0.00, 25.00, 0.00, 'S', 650.00, 19.50, 0.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (17, 25, 13, 'Quininha 45', 45.00, 0.00, 500.00, 0.00, 'S', 12.00, 0.36, 0.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (18, 25, 11, 'Quininha 35', 35.00, 0.00, 200.00, 0.00, 'S', 40.00, 1.20, 0.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (19, 25, 10, 'Quininha 30', 30.00, 0.00, 150.00, 0.00, 'S', 90.00, 2.70, 0.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (20, 25, 9, 'Quininha 25', 25.00, 0.00, 50.00, 0.00, 'S', 230.00, 6.90, 0.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (21, 25, 8, 'Quininha 20', 20.00, 0.00, 20.00, 0.00, 'S', 700.00, 21.00, 0.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (22, 25, 7, 'Quininha 19', 19.00, 0.00, 20.00, 0.00, 'S', 900.00, 27.00, 0.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (23, 25, 6, 'Quininha 18', 18.00, 0.00, 13.00, 0.00, 'S', 1200.00, 36.00, 0.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (24, 25, 5, 'Quininha 17', 17.00, 0.00, 10.00, 0.00, 'S', 1500.00, 45.00, 0.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (32, 25, 12, 'Quininha 40', 40.00, 0.00, 200.00, 0.00, 'S', 22.00, 0.66, 0.00, NULL, NULL, NULL, NULL, 80, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (25, 37, 1, 'Lotinha 17', 17.00, 0.00, 4.00, 0.00, 'S', 5000.00, 0.00, 0.00, NULL, NULL, NULL, NULL, 25, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (26, 37, 2, 'Lotinha 18', 18.00, 0.00, 20.00, 0.00, 'S', 1000.00, NULL, NULL, NULL, NULL, NULL, NULL, 25, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (27, 37, 3, 'Lotinha 19', 19.00, 0.00, 80.00, 0.00, 'S', 250.00, NULL, NULL, NULL, NULL, NULL, NULL, 25, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (28, 37, 4, 'Lotinha 20', 20.00, 0.00, 250.00, 0.00, 'S', 80.00, NULL, NULL, NULL, NULL, NULL, NULL, 25, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (29, 37, 7, 'Lotinha 23', 23.00, 0.00, 3000.00, 0.00, 'S', 2.00, NULL, NULL, NULL, NULL, NULL, NULL, 25, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (30, 37, 6, 'Lotinha 22', 22.00, 0.00, 2000.00, 0.00, 'S', 8.00, NULL, NULL, NULL, NULL, NULL, NULL, 25, 5, NULL);
INSERT INTO public.cad_modalidade (modalidade_id, jogo_id, ordem, apresentacao, multiplicador, limite_descarga, limite_palpite, limite_aceite, ativo, multiplicador_colocacao_01, multiplicador_colocacao_02, multiplicador_colocacao_03, multiplicador_colocacao_04, multiplicador_colocacao_05, limite_min_sorteio_diario, limite_min_sorteio_colocacao_diario, qtd_dezenas_grade, qtd_premios, qtd_max_palpites) VALUES (31, 37, 5, 'Lotinha 21', 21.00, 0.00, 500.00, 0.00, 'S', 20.00, NULL, NULL, NULL, NULL, NULL, NULL, 25, 5, NULL);


--
-- Data for Name: cad_modalidade_bilhetinho; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: cad_modalidade_jb; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: cad_pessoas; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: cad_terminal; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: cad_vendedor; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: cfg_area_comissao_modalidade; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: cfg_area_cotacao; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: cfg_area_extracao; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: cfg_area_limite; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: cfg_coletor_area; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: cfg_extracao_descarga; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: cfg_extracao_modalidade; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: cfg_grade_comissao; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: cfg_grade_comissao_itens; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: cfg_palpite_cotado; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: cfg_parametros; Type: TABLE DATA; Schema: public; Owner: -
--

INSERT INTO public.cfg_parametros (parametros_id, nome_banca, cnpj, telefone, cidade, estado, site, email, mensagem_01, mensagem_02, mensagem_03, mensagem_04, mensagem_05, multiplas_extracoes, valor_milhar_brinde, valor_bilhetinho, ativo_bilhetinho, ativo_modalidade, qtde_num_mi, qtde_num_ci, qtde_num_mci, ativo_instantaneo, ativo_quininha, ativo_seninha, ativo_jb, versao_id, versao_app, sena_inc_quina, sena_inc_quadra, quina_inc_quadra, quina_inc_terno, limite_extracao, ativo_milharpremiada, valor_milharpremiada, ativo_premio_guia, ativo_lotinha, ativo_trevo, coleta_data_inicio, app_versao_minima, app_versao_atual, app_url_apk, dias_prazo_premio) VALUES (1, 'Zooloo', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 0.00, 'N', 'S', 4, 4, 4, 'S', 'S', 'S', 'S', NULL, NULL, 'S', 'S', 'S', 'S', 'S', 'S', NULL, 'N', 'S', 'N', NULL, NULL, NULL, NULL, 6);


--
-- Data for Name: cfg_vendedor_mod_comissao; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: data_jb_sort_palpite; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: int_calculo_sorteio; Type: TABLE DATA; Schema: public; Owner: -
--

INSERT INTO public.int_calculo_sorteio (calculo_id, descricao, abreviacao, orientacao, premiacao_maxima, ordem, ativo) VALUES (1, 'SORTEIO DIGITADOS', 'DIGITA', 'Todos os prêmios digitados', 0, 1, 'S');


--
-- Data for Name: int_config; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: int_grupo; Type: TABLE DATA; Schema: public; Owner: -
--

INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (1, '01', 'AVESTRUZ', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (2, '01', 'AVESTRUZ', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (3, '01', 'AVESTRUZ', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (4, '01', 'AVESTRUZ', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (5, '02', 'AGUIA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (6, '02', 'AGUIA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (7, '02', 'AGUIA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (8, '02', 'AGUIA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (9, '03', 'BURRO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (10, '03', 'BURRO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (11, '03', 'BURRO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (12, '03', 'BURRO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (13, '04', 'BORBOLETA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (14, '04', 'BORBOLETA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (15, '04', 'BORBOLETA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (16, '04', 'BORBOLETA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (17, '05', 'CACHORRO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (18, '05', 'CACHORRO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (19, '05', 'CACHORRO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (20, '05', 'CACHORRO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (21, '06', 'CABRA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (22, '06', 'CABRA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (23, '06', 'CABRA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (24, '06', 'CABRA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (25, '07', 'CARNEIRO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (26, '07', 'CARNEIRO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (27, '07', 'CARNEIRO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (28, '07', 'CARNEIRO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (29, '08', 'CAMELO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (30, '08', 'CAMELO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (31, '08', 'CAMELO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (32, '08', 'CAMELO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (33, '09', 'COBRA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (34, '09', 'COBRA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (35, '09', 'COBRA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (36, '09', 'COBRA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (37, '10', 'COELHO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (38, '10', 'COELHO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (39, '10', 'COELHO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (40, '10', 'COELHO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (41, '11', 'CAVALO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (42, '11', 'CAVALO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (43, '11', 'CAVALO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (44, '11', 'CAVALO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (45, '12', 'ELEFANTE', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (46, '12', 'ELEFANTE', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (47, '12', 'ELEFANTE', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (48, '12', 'ELEFANTE', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (49, '13', 'GALO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (50, '13', 'GALO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (51, '13', 'GALO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (52, '13', 'GALO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (53, '14', 'GATO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (54, '14', 'GATO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (55, '14', 'GATO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (56, '14', 'GATO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (57, '15', 'JACARE', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (58, '15', 'JACARE', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (59, '15', 'JACARE', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (60, '15', 'JACARE', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (61, '16', 'LEAO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (62, '16', 'LEAO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (63, '16', 'LEAO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (64, '16', 'LEAO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (65, '17', 'MACACO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (66, '17', 'MACACO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (67, '17', 'MACACO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (68, '17', 'MACACO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (69, '18', 'PORCO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (70, '18', 'PORCO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (71, '18', 'PORCO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (72, '18', 'PORCO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (73, '19', 'PAVAO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (74, '19', 'PAVAO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (75, '19', 'PAVAO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (76, '19', 'PAVAO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (77, '20', 'PERU', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (78, '20', 'PERU', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (79, '20', 'PERU', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (80, '20', 'PERU', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (81, '21', 'TOURO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (82, '21', 'TOURO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (83, '21', 'TOURO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (84, '21', 'TOURO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (85, '22', 'TIGRE', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (86, '22', 'TIGRE', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (87, '22', 'TIGRE', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (88, '22', 'TIGRE', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (89, '23', 'URSO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (90, '23', 'URSO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (91, '23', 'URSO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (92, '23', 'URSO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (93, '24', 'VEADO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (94, '24', 'VEADO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (95, '24', 'VEADO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (96, '24', 'VEADO', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (97, '25', 'VACA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (98, '25', 'VACA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (99, '25', 'VACA', 'S');
INSERT INTO public.int_grupo (final_grupo_id, grupo, descricao, ativo) VALUES (0, '25', 'VACA', 'S');


--
-- Data for Name: int_jogo; Type: TABLE DATA; Schema: public; Owner: -
--

INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (37, 4, 'LOTINHA', 'LOTINHA', 'LOT', 2, 'S', 1, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (36, 1, 'MILHAR', 'MILHAR MOTO 03', 'M', 4, 'S', 1, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (35, 1, 'MILHAR', 'MILHAR MOTO 02', 'M', 4, 'S', 1, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (34, 1, 'MILHAR', 'MILHAR MOTO 01', 'M', 4, 'S', 1, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (33, 1, 'TERNO', 'TERNO DE GRUPO 1/10', 'TG1/10', 8, 'S', 3, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (32, 1, 'TERNO', 'TERNO DE DEZENA 3 LADOS', 'TD3La', 8, 'S', 3, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (31, 1, 'DUQUE', 'DUQUE DE DEZENA 3 LADOS', 'DD3La', 5, 'S', 2, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (30, 1, 'TERNO', 'TERNO DE DEZENA 3 NA LINHA', 'TD3Li', 8, 'S', 1, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (29, 1, 'DUQUE', 'DUQUE DE DEZENA 3 NA LINHA', 'DD3Li', 5, 'S', 1, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (28, 1, 'MILHAR', 'MILHAR BRINDE PROGRESSIVA', 'MBP', 4, 'S', 1, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (27, 3, 'SENINHA', 'SENINHA', 'SEN', 2, 'S', 1, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (26, 1, 'PASSE', 'PASSE SECO 1/2', 'PS1/2', 5, 'S', 2, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (25, 2, 'QUININHA', 'QUININHA', 'QUI', 2, 'S', 1, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (24, 1, 'TERNO', 'TERNO DE DEZENA 3 LINHAS', 'TD3L', 8, 'S', 3, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (23, 1, 'DUQUE', 'DUQUE DE DEZENA 3 LINHAS', 'DD3L', 5, 'S', 2, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (21, 1, 'PASSE', 'PASSE SECO', 'PS', 5, 'N', 2, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (20, 1, 'MILHAR', 'MILHAR BRINDE', 'MB', 4, 'S', 1, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (19, 1, 'CENTENA', 'CENTENA DEZENA', 'CD', 3, 'S', 1, 'N', 'Valores devem ser lançados nas modalidades separadas: Dezena e Centena', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (18, 1, 'MILHAR', 'MILHAR CENTENA DEZENA', 'MCD', 4, 'S', 1, 'N', 'Valores devem ser lançados nas modalidades separadas: Milhar, Centena e Dezena', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (17, 1, 'TERNO', 'TERNO DE GRUPO 1/3', 'TG1/3', 8, 'S', 3, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (16, 1, 'DUQUE', 'DUQUE DE GRUPO 1/2', 'DG1/2', 5, 'S', 2, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (15, 1, 'DUQUE', 'DUQUE DEZENA COMBINADO', 'DDCOMB', 5, 'N', 2, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (14, 1, 'TERNO', 'TERNO DE DEZENA', 'TD   ', 8, 'S', 3, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (13, 1, 'TERNO', 'TERNO DE GRUPO 1/5', 'TG1/5', 8, 'S', 3, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (12, 1, 'DUQUE', 'DUQUE DE DEZENA', 'DD   ', 5, 'S', 2, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (11, 1, 'DUQUE', 'DUQUE DE GRUPO 1/5', 'DG1/5', 5, 'S', 2, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (10, 1, 'MILHAR', 'MILHAR E CENTENA INVERTIDA', 'MCI  ', 10, 'S', 1, 'N', 'Valores devem ser lançados nas modalidades separadas: Milhar e Centena', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (9, 1, 'MILHAR', 'MILHAR E CENTENA', 'MC   ', 4, 'S', 1, 'N', 'Valores devem ser lançados nas modalidades separadas: Milhar e Centena', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (8, 1, 'DEZENA', 'DEZENA', 'D    ', 2, 'S', 1, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (7, 1, 'GRUPO', 'GRUPO COMBINADO', 'GCOMB', 5, 'S', 1, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (6, 1, 'GRUPO', 'GRUPO', 'G    ', 2, 'S', 1, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (5, 1, 'CENTENA', 'CENTENA INVERTIDA', 'CI   ', 10, 'S', 1, 'N', 'Valores devem ser lançados na modalidade separada: Centena', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (4, 1, 'CENTENA', 'CENTENA', 'C    ', 3, 'S', 1, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (3, 1, 'MILHAR', 'MILHAR INVERTIDA', 'MI   ', 10, 'S', 1, 'N', 'Valores devem ser lançados na modalidade separada: Milhar', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (2, 1, 'MILHAR', 'MILHAR', 'M    ', 4, 'S', 1, 'S', '', 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (1, 1, 'BILHETINHO', 'BILHETINHO', 'BIL', 3, 'N', 1, 'S', '', 'N');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (38, 5, 'CENTENA', 'CENTENA INSTANTANEA', 'CINST', 3, 'S', 1, 'S', NULL, 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (39, 5, 'DEZENA', 'DEZENA INSTANTANEA', 'DINST', 2, 'S', 1, 'S', NULL, 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (40, 5, 'GRUPO', 'GRUPO INSTANTANEO', 'GINST', 2, 'S', 1, 'S', NULL, 'S');
INSERT INTO public.int_jogo (jogo_id, filtro_banca, descricao_grupo, descricao, abreviacao, tamanho_max, ativo, qtd_colocacao_premio, informar_valores_modalidade, orientacao, habilitar_edicao_regular) VALUES (22, 5, 'MILHAR', 'MILHAR INSTANTANEA', 'MINST', 4, 'S', 1, 'S', '', 'S');


--
-- Data for Name: mob_auth_token; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: mov_bilhetinho; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: mov_bilhetinho_sort_palpite; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: mov_bilhetinho_sorteio; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: mov_caixa; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: mov_caixa_lancamentos; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: mov_caixa_operacao; Type: TABLE DATA; Schema: public; Owner: -
--

INSERT INTO public.mov_caixa_operacao (operacao_id, descricao, tipo, ativo) VALUES (1, 'COLETA', 'D', 'S');
INSERT INTO public.mov_caixa_operacao (operacao_id, descricao, tipo, ativo) VALUES (2, 'PAGAMENTO COLETA', 'C', 'S');


--
-- Data for Name: mov_coleta_chave_excluida; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: mov_fechamento_dia; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: mov_jb; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: mov_jb_sort_palpite; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: mov_jb_sorteio; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: mov_sorteio; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_access_log; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_access_notification_log; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_change_log; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_document; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_document_bookmark; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_document_group; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_document_user; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_folder; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_folder_bookmark; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_folder_group; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_folder_user; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_group; Type: TABLE DATA; Schema: public; Owner: -
--

INSERT INTO public.system_group (id, name) VALUES (2, 'Template - Users');
INSERT INTO public.system_group (id, name) VALUES (4, 'Gerente');
INSERT INTO public.system_group (id, name) VALUES (5, 'Vendedor');
INSERT INTO public.system_group (id, name) VALUES (1, 'Master');
INSERT INTO public.system_group (id, name) VALUES (6, 'Administrador');


--
-- Data for Name: system_group_program; Type: TABLE DATA; Schema: public; Owner: -
--

INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (1, 1, 1);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (2, 1, 2);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (3, 1, 3);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (4, 1, 4);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (5, 1, 5);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (6, 1, 6);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (7, 1, 7);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (8, 1, 8);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (9, 1, 9);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (10, 1, 10);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (11, 1, 11);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (12, 1, 12);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (13, 1, 13);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (14, 1, 14);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (15, 1, 15);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (16, 1, 16);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (17, 1, 17);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (18, 1, 18);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (19, 1, 19);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (20, 1, 20);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (21, 1, 21);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (22, 1, 22);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (23, 1, 23);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (24, 1, 24);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (25, 1, 25);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (26, 1, 26);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (27, 1, 27);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (28, 1, 28);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (30, 2, 30);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (32, 2, 32);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (33, 2, 33);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (38, 1, 38);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (39, 1, 39);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (40, 1, 40);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (41, 1, 41);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (42, 1, 42);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (43, 1, 43);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (44, 1, 44);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (45, 1, 45);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (65, 1, 65);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (68, 1, 66);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (71, 1, 67);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (72, 1, 68);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (73, 1, 69);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (74, 1, 70);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (75, 1, 71);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (76, 1, 72);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (77, 1, 73);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (78, 5, 73);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (79, 1, 74);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (80, 5, 74);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (81, 1, 75);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (83, 1, 76);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (84, 1, 77);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (86, 1, 79);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (87, 1, 78);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (88, 1, 80);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (89, 1, 81);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (90, 1, 82);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (91, 1, 83);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (92, 1, 84);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (93, 1, 85);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (94, 1, 86);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (95, 1, 87);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (96, 1, 88);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (97, 1, 89);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (99, 1, 91);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (100, 1, 92);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (101, 1, 93);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (102, 1, 94);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (103, 1, 95);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (104, 1, 96);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (105, 1, 97);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (106, 1, 98);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (107, 1, 99);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (108, 1, 100);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (109, 1, 101);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (110, 1, 102);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (111, 1, 103);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (112, 1, 104);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (113, 1, 105);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (114, 1, 106);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (115, 1, 108);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (116, 1, 109);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (118, 1, 111);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (119, 1, 112);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (120, 1, 113);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (121, 1, 114);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (122, 1, 115);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (123, 1, 116);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (124, 1, 117);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (125, 1, 107);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (126, 1, 118);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (127, 1, 119);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (128, 1, 110);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (129, 1, 120);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (130, 1, 121);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (131, 1, 90);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (132, 1, 122);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (133, 1, 123);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (134, 6, 30);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (135, 6, 31);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (136, 6, 32);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (137, 6, 33);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (138, 6, 65);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (139, 6, 66);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (140, 6, 67);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (141, 6, 68);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (142, 6, 69);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (143, 6, 70);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (144, 6, 71);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (145, 6, 72);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (146, 6, 73);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (147, 6, 74);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (148, 6, 75);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (149, 6, 76);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (150, 6, 77);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (151, 6, 78);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (152, 6, 79);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (153, 6, 80);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (154, 6, 81);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (155, 6, 82);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (156, 6, 83);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (157, 6, 84);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (158, 6, 85);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (159, 6, 86);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (160, 6, 87);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (161, 6, 88);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (162, 6, 89);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (163, 6, 90);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (164, 6, 91);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (165, 6, 92);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (166, 6, 93);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (167, 6, 94);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (168, 6, 95);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (169, 6, 96);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (170, 6, 97);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (171, 6, 98);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (172, 6, 99);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (173, 6, 100);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (174, 6, 101);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (175, 6, 102);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (176, 6, 103);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (177, 6, 104);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (178, 6, 105);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (179, 6, 106);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (180, 6, 107);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (181, 6, 108);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (182, 6, 109);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (183, 6, 110);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (184, 6, 111);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (185, 6, 112);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (186, 6, 113);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (187, 6, 114);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (188, 6, 115);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (189, 6, 116);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (190, 6, 117);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (191, 6, 118);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (192, 6, 119);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (193, 6, 120);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (194, 6, 121);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (195, 6, 122);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (196, 6, 123);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (197, 6, 126);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (198, 6, 127);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (199, 1, 29);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (200, 1, 30);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (201, 1, 31);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (202, 1, 32);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (203, 1, 33);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (204, 1, 34);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (205, 1, 35);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (206, 1, 36);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (207, 1, 37);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (208, 1, 46);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (209, 1, 47);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (210, 1, 48);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (211, 1, 49);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (212, 1, 50);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (213, 1, 51);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (214, 1, 52);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (215, 1, 53);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (216, 1, 54);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (217, 1, 55);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (218, 1, 56);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (219, 1, 57);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (220, 1, 58);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (221, 1, 59);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (222, 1, 60);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (223, 1, 61);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (224, 1, 62);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (225, 1, 63);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (226, 1, 64);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (227, 1, 124);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (228, 1, 125);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (229, 1, 126);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (230, 1, 127);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (231, 4, 30);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (232, 4, 32);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (233, 4, 33);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (234, 4, 67);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (235, 4, 68);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (236, 4, 69);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (237, 4, 71);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (238, 4, 73);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (239, 4, 74);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (240, 4, 89);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (241, 4, 91);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (242, 4, 92);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (243, 4, 93);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (244, 4, 94);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (245, 4, 95);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (246, 4, 96);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (247, 4, 97);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (248, 4, 98);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (249, 4, 99);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (250, 4, 100);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (251, 4, 101);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (252, 4, 102);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (253, 4, 103);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (254, 4, 104);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (255, 4, 105);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (256, 4, 106);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (257, 4, 108);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (258, 4, 109);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (259, 4, 111);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (260, 4, 112);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (261, 4, 117);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (262, 4, 119);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (263, 4, 121);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (264, 4, 122);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (265, 4, 123);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (266, 1, 128);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (267, 1, 129);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (268, 4, 129);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (269, 6, 128);
INSERT INTO public.system_group_program (id, system_group_id, system_program_id) VALUES (270, 6, 129);


--
-- Data for Name: system_message; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_message_tag; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_notification; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_post; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_post_comment; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_post_like; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_post_share_group; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_post_tag; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_preference; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_program; Type: TABLE DATA; Schema: public; Owner: -
--

INSERT INTO public.system_program (id, name, controller) VALUES (1, 'System Administration Dashboard', 'SystemAdministrationDashboard');
INSERT INTO public.system_program (id, name, controller) VALUES (2, 'System Program Form', 'SystemProgramForm');
INSERT INTO public.system_program (id, name, controller) VALUES (3, 'System Program List', 'SystemProgramList');
INSERT INTO public.system_program (id, name, controller) VALUES (4, 'System Group Form', 'SystemGroupForm');
INSERT INTO public.system_program (id, name, controller) VALUES (5, 'System Group List', 'SystemGroupList');
INSERT INTO public.system_program (id, name, controller) VALUES (6, 'System Unit Form', 'SystemUnitForm');
INSERT INTO public.system_program (id, name, controller) VALUES (7, 'System Unit List', 'SystemUnitList');
INSERT INTO public.system_program (id, name, controller) VALUES (8, 'System Role Form', 'SystemRoleForm');
INSERT INTO public.system_program (id, name, controller) VALUES (9, 'System Role List', 'SystemRoleList');
INSERT INTO public.system_program (id, name, controller) VALUES (10, 'System User Form', 'SystemUserForm');
INSERT INTO public.system_program (id, name, controller) VALUES (11, 'System User List', 'SystemUserList');
INSERT INTO public.system_program (id, name, controller) VALUES (12, 'System Preference form', 'SystemPreferenceForm');
INSERT INTO public.system_program (id, name, controller) VALUES (13, 'System Log Dashboard', 'SystemLogDashboard');
INSERT INTO public.system_program (id, name, controller) VALUES (14, 'System Access Log', 'SystemAccessLogList');
INSERT INTO public.system_program (id, name, controller) VALUES (15, 'System ChangeLog View', 'SystemChangeLogView');
INSERT INTO public.system_program (id, name, controller) VALUES (16, 'System Sql Log', 'SystemSqlLogList');
INSERT INTO public.system_program (id, name, controller) VALUES (17, 'System Request Log', 'SystemRequestLogList');
INSERT INTO public.system_program (id, name, controller) VALUES (18, 'System Request Log View', 'SystemRequestLogView');
INSERT INTO public.system_program (id, name, controller) VALUES (19, 'System PHP Error', 'SystemPHPErrorLogView');
INSERT INTO public.system_program (id, name, controller) VALUES (20, 'System Session vars', 'SystemSessionVarsView');
INSERT INTO public.system_program (id, name, controller) VALUES (21, 'System Database Browser', 'SystemDatabaseExplorer');
INSERT INTO public.system_program (id, name, controller) VALUES (22, 'System Table List', 'SystemTableList');
INSERT INTO public.system_program (id, name, controller) VALUES (23, 'System Data Browser', 'SystemDataBrowser');
INSERT INTO public.system_program (id, name, controller) VALUES (24, 'System SQL Panel', 'SystemSQLPanel');
INSERT INTO public.system_program (id, name, controller) VALUES (25, 'System Modules', 'SystemModulesCheckView');
INSERT INTO public.system_program (id, name, controller) VALUES (26, 'System files diff', 'SystemFilesDiff');
INSERT INTO public.system_program (id, name, controller) VALUES (27, 'System Information', 'SystemInformationView');
INSERT INTO public.system_program (id, name, controller) VALUES (28, 'System PHP Info', 'SystemPHPInfoView');
INSERT INTO public.system_program (id, name, controller) VALUES (29, 'Common Page', 'CommonPage');
INSERT INTO public.system_program (id, name, controller) VALUES (30, 'Welcome View', 'WelcomeView');
INSERT INTO public.system_program (id, name, controller) VALUES (31, 'Welcome dashboard', 'WelcomeDashboardView');
INSERT INTO public.system_program (id, name, controller) VALUES (32, 'System Profile View', 'SystemProfileView');
INSERT INTO public.system_program (id, name, controller) VALUES (33, 'System Profile Form', 'SystemProfileForm');
INSERT INTO public.system_program (id, name, controller) VALUES (34, 'System Notification List', 'SystemNotificationList');
INSERT INTO public.system_program (id, name, controller) VALUES (35, 'System Notification Form View', 'SystemNotificationFormView');
INSERT INTO public.system_program (id, name, controller) VALUES (36, 'System Support form', 'SystemSupportForm');
INSERT INTO public.system_program (id, name, controller) VALUES (37, 'System Profile 2FA Form', 'SystemProfile2FAForm');
INSERT INTO public.system_program (id, name, controller) VALUES (38, 'System Wiki list', 'SystemWikiList');
INSERT INTO public.system_program (id, name, controller) VALUES (39, 'System Wiki form', 'SystemWikiForm');
INSERT INTO public.system_program (id, name, controller) VALUES (40, 'System Wiki page picker', 'SystemWikiPagePicker');
INSERT INTO public.system_program (id, name, controller) VALUES (41, 'System Post list', 'SystemPostList');
INSERT INTO public.system_program (id, name, controller) VALUES (42, 'System Post form', 'SystemPostForm');
INSERT INTO public.system_program (id, name, controller) VALUES (43, 'System schedule list', 'SystemScheduleList');
INSERT INTO public.system_program (id, name, controller) VALUES (44, 'System schedule form', 'SystemScheduleForm');
INSERT INTO public.system_program (id, name, controller) VALUES (45, 'System schedule log', 'SystemScheduleLogList');
INSERT INTO public.system_program (id, name, controller) VALUES (46, 'System Message Form', 'SystemMessageForm');
INSERT INTO public.system_program (id, name, controller) VALUES (47, 'System Message List', 'SystemMessageList');
INSERT INTO public.system_program (id, name, controller) VALUES (48, 'System Message Form View', 'SystemMessageFormView');
INSERT INTO public.system_program (id, name, controller) VALUES (49, 'System Documents', 'SystemDriveList');
INSERT INTO public.system_program (id, name, controller) VALUES (50, 'System Folder form', 'SystemFolderForm');
INSERT INTO public.system_program (id, name, controller) VALUES (51, 'System Share folder', 'SystemFolderShareForm');
INSERT INTO public.system_program (id, name, controller) VALUES (52, 'System Share document', 'SystemDocumentShareForm');
INSERT INTO public.system_program (id, name, controller) VALUES (53, 'System Document properties', 'SystemDocumentFormWindow');
INSERT INTO public.system_program (id, name, controller) VALUES (54, 'System Folder properties', 'SystemFolderFormView');
INSERT INTO public.system_program (id, name, controller) VALUES (55, 'System Document upload', 'SystemDriveDocumentUploadForm');
INSERT INTO public.system_program (id, name, controller) VALUES (56, 'Post View list', 'SystemPostFeedView');
INSERT INTO public.system_program (id, name, controller) VALUES (57, 'Post Comment form', 'SystemPostCommentForm');
INSERT INTO public.system_program (id, name, controller) VALUES (58, 'Post Comment list', 'SystemPostCommentList');
INSERT INTO public.system_program (id, name, controller) VALUES (59, 'System Wiki search', 'SystemWikiSearchList');
INSERT INTO public.system_program (id, name, controller) VALUES (60, 'System Wiki view', 'SystemWikiView');
INSERT INTO public.system_program (id, name, controller) VALUES (61, 'System Message Tag form', 'SystemMessageTagForm');
INSERT INTO public.system_program (id, name, controller) VALUES (62, 'System Contacts list', 'SystemContactsList');
INSERT INTO public.system_program (id, name, controller) VALUES (63, 'Text document editor', 'SystemTextDocumentEditor');
INSERT INTO public.system_program (id, name, controller) VALUES (64, 'System document create form', 'SystemDriveDocumentCreateForm');
INSERT INTO public.system_program (id, name, controller) VALUES (65, 'Area List', 'AreaList');
INSERT INTO public.system_program (id, name, controller) VALUES (66, 'Area Form', 'AreaForm');
INSERT INTO public.system_program (id, name, controller) VALUES (67, 'Gerente', 'GerenteList');
INSERT INTO public.system_program (id, name, controller) VALUES (68, 'Gerente Form', 'GerenteForm');
INSERT INTO public.system_program (id, name, controller) VALUES (69, 'Extracao List', 'ExtracaoList');
INSERT INTO public.system_program (id, name, controller) VALUES (70, 'Extracao Form', 'ExtracaoForm');
INSERT INTO public.system_program (id, name, controller) VALUES (71, 'Modalidade List', 'ModalidadeList');
INSERT INTO public.system_program (id, name, controller) VALUES (72, 'Modalidade Form', 'ModalidadeForm');
INSERT INTO public.system_program (id, name, controller) VALUES (73, 'Vendedor List', 'VendedorList');
INSERT INTO public.system_program (id, name, controller) VALUES (74, 'Vendedor Form', 'VendedorForm');
INSERT INTO public.system_program (id, name, controller) VALUES (75, 'Area Extracao List', 'AreaExtracaoList');
INSERT INTO public.system_program (id, name, controller) VALUES (76, 'Area Cotacao Form', 'AreaCotacaoForm');
INSERT INTO public.system_program (id, name, controller) VALUES (77, 'Area Cotacao List', 'AreaCotacaoList');
INSERT INTO public.system_program (id, name, controller) VALUES (79, 'Area Limite List', 'AreaLimiteList');
INSERT INTO public.system_program (id, name, controller) VALUES (78, 'Area Limit Form', 'AreaLimiteForm');
INSERT INTO public.system_program (id, name, controller) VALUES (80, 'Area Comissao Modalidade List', 'AreaComissaoModalidadeList');
INSERT INTO public.system_program (id, name, controller) VALUES (81, 'Area Comissao Modalidade Form', 'AreaComissaoModalidadeForm');
INSERT INTO public.system_program (id, name, controller) VALUES (82, 'Palpite Cotado Form', 'PalpiteCotadoForm');
INSERT INTO public.system_program (id, name, controller) VALUES (83, 'Palpite Cotado List', 'PalpiteCotadoList');
INSERT INTO public.system_program (id, name, controller) VALUES (84, 'Extracao Descarga Form', 'ExtracaoDescargaForm');
INSERT INTO public.system_program (id, name, controller) VALUES (85, 'Extracao Descarga List', 'ExtracaoDescargaList');
INSERT INTO public.system_program (id, name, controller) VALUES (86, 'Parametros List', 'ParametrosList');
INSERT INTO public.system_program (id, name, controller) VALUES (87, 'Parametros Form', 'ParametrosForm');
INSERT INTO public.system_program (id, name, controller) VALUES (88, 'Resultado Form', 'ResultadoForm');
INSERT INTO public.system_program (id, name, controller) VALUES (89, 'Resultado List', 'ResultadoList');
INSERT INTO public.system_program (id, name, controller) VALUES (91, 'Vendas Por Sorteio List', 'VendasPorSorteioList');
INSERT INTO public.system_program (id, name, controller) VALUES (92, 'Consulta Vendas List', 'ConsultaVendasList');
INSERT INTO public.system_program (id, name, controller) VALUES (93, 'Premiacao List', 'PremiacaoList');
INSERT INTO public.system_program (id, name, controller) VALUES (94, 'Apuracao List', 'ApuracaoList');
INSERT INTO public.system_program (id, name, controller) VALUES (95, 'Mapa Apostas List', 'MapaApostasList');
INSERT INTO public.system_program (id, name, controller) VALUES (96, 'Bilhete List', 'BilheteList');
INSERT INTO public.system_program (id, name, controller) VALUES (97, 'Descarrego List', 'DescarregoList');
INSERT INTO public.system_program (id, name, controller) VALUES (98, 'Movimento Extracao List', 'MovimentoExtracaoList');
INSERT INTO public.system_program (id, name, controller) VALUES (99, 'Geral Caixa Jb List', 'GeralCaixaJbList');
INSERT INTO public.system_program (id, name, controller) VALUES (100, 'Geral Financeiro List', 'GeralFinanceiroList');
INSERT INTO public.system_program (id, name, controller) VALUES (101, 'Geral Comissao List', 'GeralComissaoList');
INSERT INTO public.system_program (id, name, controller) VALUES (102, 'Movimento Vendas Modalidade List', 'MovimentoVendasModalidadeList');
INSERT INTO public.system_program (id, name, controller) VALUES (103, 'Movimento Vendas Vendedor List', 'MovimentoVendasVendedorList');
INSERT INTO public.system_program (id, name, controller) VALUES (104, 'Movimento Vendas Extracao List', 'MovimentoVendasExtracaoList');
INSERT INTO public.system_program (id, name, controller) VALUES (105, 'Quininha Extracao List', 'QuininhaExtracaoList');
INSERT INTO public.system_program (id, name, controller) VALUES (106, 'Quininha Modalidade List', 'QuininhaModalidadeList');
INSERT INTO public.system_program (id, name, controller) VALUES (108, 'Seninha Extracao List', 'SeninhaExtracaoList');
INSERT INTO public.system_program (id, name, controller) VALUES (109, 'Seninha Modalidade List', 'SeninhaModalidadeList');
INSERT INTO public.system_program (id, name, controller) VALUES (110, 'Seninha Resultado Form', 'SeninhaResultadoForm');
INSERT INTO public.system_program (id, name, controller) VALUES (90, 'Lotinha Resultado Form', 'LotinhaResultadoForm');
INSERT INTO public.system_program (id, name, controller) VALUES (111, 'Lotinha Extracao List', 'LotinhaExtracaoList');
INSERT INTO public.system_program (id, name, controller) VALUES (112, 'Lotinha Modalidade List', 'LotinhaModalidadeList');
INSERT INTO public.system_program (id, name, controller) VALUES (113, 'Quininha Extracao Form', 'QuininhaExtracaoForm');
INSERT INTO public.system_program (id, name, controller) VALUES (114, 'Lotinha Extracao Form', 'LotinhaExtracaoForm');
INSERT INTO public.system_program (id, name, controller) VALUES (115, 'Seninha Extracao Form', 'SeninhaExtracaoForm');
INSERT INTO public.system_program (id, name, controller) VALUES (116, 'Quininha Modalidade Form', 'QuininhaModalidadeForm');
INSERT INTO public.system_program (id, name, controller) VALUES (117, 'Quininha Resultado List', 'QuininhaResultadoList');
INSERT INTO public.system_program (id, name, controller) VALUES (107, 'Quininha Resultado Form', 'QuininhaResultadoForm');
INSERT INTO public.system_program (id, name, controller) VALUES (118, 'Seninha Modalidade Form', 'SeninhaModalidadeForm');
INSERT INTO public.system_program (id, name, controller) VALUES (119, 'Seninha Resultado List', 'SeninhaResultadoList');
INSERT INTO public.system_program (id, name, controller) VALUES (120, 'Lotinha Modalidade Form', 'LotinhaModalidadeForm');
INSERT INTO public.system_program (id, name, controller) VALUES (121, 'Lotinha Resultado List', 'LotinhaResultadoList');
INSERT INTO public.system_program (id, name, controller) VALUES (122, 'Terminal Form', 'TerminalForm');
INSERT INTO public.system_program (id, name, controller) VALUES (123, 'Terminal List', 'TerminalList');
INSERT INTO public.system_program (id, name, controller) VALUES (124, 'Parâmetros do Sistema', 'ParametrosSistemaForm');
INSERT INTO public.system_program (id, name, controller) VALUES (125, 'Parâmetros do Sistema (lista)', 'ParametrosSistemaList');
INSERT INTO public.system_program (id, name, controller) VALUES (126, 'Usuário', 'UsuarioForm');
INSERT INTO public.system_program (id, name, controller) VALUES (127, 'Usuários', 'UsuarioList');
INSERT INTO public.system_program (id, name, controller) VALUES (128, 'Modalidade instantânea', 'InstantaneaModalidadeForm');
INSERT INTO public.system_program (id, name, controller) VALUES (129, 'Modalidades instantâneas', 'InstantaneaModalidadeList');


--
-- Data for Name: system_program_method_role; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_request_log; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_role; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_schedule; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_schedule_log; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_sql_changes; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_sql_log; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_unit; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_user_area; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_user_group; Type: TABLE DATA; Schema: public; Owner: -
--

INSERT INTO public.system_user_group (id, system_user_id, system_group_id) VALUES (1, 1, 1);
INSERT INTO public.system_user_group (id, system_user_id, system_group_id) VALUES (2, 1, 2);


--
-- Data for Name: system_user_old_password; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_user_program; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_user_role; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_user_unit; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_users; Type: TABLE DATA; Schema: public; Owner: -
--

INSERT INTO public.system_users (id, name, login, password, email, accepted_term_policy, phone, address, function_name, about, accepted_term_policy_at, accepted_term_policy_data, frontpage_id, system_unit_id, active, custom_code, otp_secret) VALUES (1, 'Administrator', 'admin', '$2y$10$xuR3XEc3J6tpv7myC9gPj.Ab5GacSeHSZoYUTYtOg.cEc22G.iBwa', 'admin@admin.net', 'Y', '+123 456 789', 'Admin Street, 123', 'Administrator', 'I''m the administrator', NULL, NULL, 30, NULL, 'Y', NULL, NULL);


--
-- Data for Name: system_wiki_page; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_wiki_share_group; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: system_wiki_tag; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Data for Name: varnumerossorteados; Type: TABLE DATA; Schema: public; Owner: -
--



--
-- Name: cad_area_area_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cad_area_area_id_seq', 1, false);


--
-- Name: cad_coletor_coletor_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cad_coletor_coletor_id_seq', 1, false);


--
-- Name: cad_extracao_extracao_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cad_extracao_extracao_id_seq', 5, true);


--
-- Name: cad_modalidade_bilhetinho_modalidade_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cad_modalidade_bilhetinho_modalidade_id_seq', 1, false);


--
-- Name: cad_modalidade_jb_modalidade_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cad_modalidade_jb_modalidade_id_seq', 1, false);


--
-- Name: cad_modalidade_modalidade_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cad_modalidade_modalidade_id_seq', 32, true);


--
-- Name: cad_pessoas_pessoa_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cad_pessoas_pessoa_id_seq', 1, false);


--
-- Name: cad_terminal_terminal_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cad_terminal_terminal_id_seq', 1, false);


--
-- Name: cad_vendedor_vendedor_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cad_vendedor_vendedor_id_seq', 1, false);


--
-- Name: cfg_area_comissao_modalidade_area_comissao_modalidade_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cfg_area_comissao_modalidade_area_comissao_modalidade_id_seq', 1, false);


--
-- Name: cfg_area_cotacao_area_cotacao_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cfg_area_cotacao_area_cotacao_id_seq', 1, false);


--
-- Name: cfg_area_extracao_area_extracao_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cfg_area_extracao_area_extracao_id_seq', 1, false);


--
-- Name: cfg_area_limite_area_limite_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cfg_area_limite_area_limite_id_seq', 1, false);


--
-- Name: cfg_coletor_area_coletor_area_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cfg_coletor_area_coletor_area_id_seq', 1, false);


--
-- Name: cfg_extracao_descarga_extracao_descarga_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cfg_extracao_descarga_extracao_descarga_id_seq', 1, false);


--
-- Name: cfg_extracao_modalidade_extracao_modalidade_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cfg_extracao_modalidade_extracao_modalidade_id_seq', 1, false);


--
-- Name: cfg_grade_comissao_grade_comissao_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cfg_grade_comissao_grade_comissao_id_seq', 1, false);


--
-- Name: cfg_grade_comissao_itens_grade_comissao_itens_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cfg_grade_comissao_itens_grade_comissao_itens_id_seq', 1, false);


--
-- Name: cfg_palpite_cotado_palpite_cotado_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cfg_palpite_cotado_palpite_cotado_id_seq', 1, false);


--
-- Name: cfg_parametros_parametros_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cfg_parametros_parametros_id_seq', 1, true);


--
-- Name: cfg_vendedor_mod_comissao_vendedor_mod_comissao_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.cfg_vendedor_mod_comissao_vendedor_mod_comissao_id_seq', 1, false);


--
-- Name: data_jb_sort_palpite_data_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.data_jb_sort_palpite_data_id_seq', 1, false);


--
-- Name: int_config_config_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.int_config_config_id_seq', 1, false);


--
-- Name: int_grupo_final_grupo_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.int_grupo_final_grupo_id_seq', 99, true);


--
-- Name: int_jogo_jogo_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.int_jogo_jogo_id_seq', 40, true);


--
-- Name: mov_bilhetinho_bilhetinho_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.mov_bilhetinho_bilhetinho_id_seq', 1, false);


--
-- Name: mov_bilhetinho_sort_palpite_bilhetinho_palpites_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.mov_bilhetinho_sort_palpite_bilhetinho_palpites_id_seq', 1, false);


--
-- Name: mov_bilhetinho_sorteio_bilhetinho_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.mov_bilhetinho_sorteio_bilhetinho_id_seq', 1, false);


--
-- Name: mov_caixa_caixa_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.mov_caixa_caixa_id_seq', 1, false);


--
-- Name: mov_caixa_lancamentos_lancamento_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.mov_caixa_lancamentos_lancamento_id_seq', 1, false);


--
-- Name: mov_caixa_operacao_operacao_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.mov_caixa_operacao_operacao_id_seq', 2, true);


--
-- Name: mov_fechamento_dia_fechamento_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.mov_fechamento_dia_fechamento_id_seq', 1, false);


--
-- Name: mov_jb_jb_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.mov_jb_jb_id_seq', 1, false);


--
-- Name: mov_jb_sort_palpite_jb_palpites_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.mov_jb_sort_palpite_jb_palpites_id_seq', 1, false);


--
-- Name: mov_jb_sorteio_jb_sorteio_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.mov_jb_sorteio_jb_sorteio_id_seq', 1, false);


--
-- Name: mov_sorteio_sorteio_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.mov_sorteio_sorteio_id_seq', 1, false);


--
-- Name: system_user_area_user_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.system_user_area_user_id_seq', 1, false);


--
-- Name: cad_pessoas cad_pessoas_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_pessoas
    ADD CONSTRAINT cad_pessoas_pkey PRIMARY KEY (pessoa_id);


--
-- Name: data_jb_sort_palpite data_jb_sort_palpite_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.data_jb_sort_palpite
    ADD CONSTRAINT data_jb_sort_palpite_pkey PRIMARY KEY (data_id);


--
-- Name: int_calculo_sorteio int_calculo_sorteio_pk; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.int_calculo_sorteio
    ADD CONSTRAINT int_calculo_sorteio_pk PRIMARY KEY (calculo_id);


--
-- Name: mob_auth_token mob_auth_token_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mob_auth_token
    ADD CONSTRAINT mob_auth_token_pkey PRIMARY KEY (jti);


--
-- Name: mov_coleta_chave_excluida mov_coleta_chave_excluida_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_coleta_chave_excluida
    ADD CONSTRAINT mov_coleta_chave_excluida_pkey PRIMARY KEY (coletor_id, chave_idempotencia);


--
-- Name: mov_fechamento_dia mov_fechamento_dia_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_fechamento_dia
    ADD CONSTRAINT mov_fechamento_dia_pkey PRIMARY KEY (fechamento_id);


--
-- Name: cad_area pk_area; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_area
    ADD CONSTRAINT pk_area PRIMARY KEY (area_id);


--
-- Name: cfg_area_comissao_modalidade pk_area_comissao_modalidade; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_area_comissao_modalidade
    ADD CONSTRAINT pk_area_comissao_modalidade PRIMARY KEY (area_comissao_modalidade_id);


--
-- Name: cfg_area_cotacao pk_area_cotacao; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_area_cotacao
    ADD CONSTRAINT pk_area_cotacao PRIMARY KEY (area_cotacao_id);


--
-- Name: cfg_area_extracao pk_area_extracao; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_area_extracao
    ADD CONSTRAINT pk_area_extracao PRIMARY KEY (area_extracao_id);


--
-- Name: cfg_extracao_descarga pk_area_extracao_descarga; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_extracao_descarga
    ADD CONSTRAINT pk_area_extracao_descarga PRIMARY KEY (extracao_descarga_id);


--
-- Name: cfg_area_limite pk_area_limite; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_area_limite
    ADD CONSTRAINT pk_area_limite PRIMARY KEY (area_limite_id);


--
-- Name: cad_modalidade_bilhetinho pk_cad_modalidade_bilhetinho; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_modalidade_bilhetinho
    ADD CONSTRAINT pk_cad_modalidade_bilhetinho PRIMARY KEY (modalidade_id, colocacao);


--
-- Name: cad_modalidade_jb pk_cad_modalidade_jb; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_modalidade_jb
    ADD CONSTRAINT pk_cad_modalidade_jb PRIMARY KEY (modalidade_id);


--
-- Name: mov_caixa pk_caixa; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_caixa
    ADD CONSTRAINT pk_caixa PRIMARY KEY (caixa_id);


--
-- Name: mov_caixa_lancamentos pk_caixa_lancamentos; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_caixa_lancamentos
    ADD CONSTRAINT pk_caixa_lancamentos PRIMARY KEY (lancamento_id);


--
-- Name: mov_caixa_operacao pk_caixa_operacao; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_caixa_operacao
    ADD CONSTRAINT pk_caixa_operacao PRIMARY KEY (operacao_id);


--
-- Name: cfg_extracao_modalidade pk_cfg_extracao_modalidade; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_extracao_modalidade
    ADD CONSTRAINT pk_cfg_extracao_modalidade PRIMARY KEY (extracao_modalidade_id);


--
-- Name: cad_coletor pk_coletor; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_coletor
    ADD CONSTRAINT pk_coletor PRIMARY KEY (coletor_id);


--
-- Name: cfg_coletor_area pk_coletor_area; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_coletor_area
    ADD CONSTRAINT pk_coletor_area PRIMARY KEY (coletor_area_id);


--
-- Name: cad_extracao pk_extracao; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_extracao
    ADD CONSTRAINT pk_extracao PRIMARY KEY (extracao_id);


--
-- Name: cfg_grade_comissao pk_grade_comissao; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_grade_comissao
    ADD CONSTRAINT pk_grade_comissao PRIMARY KEY (grade_comissao_id);


--
-- Name: cfg_grade_comissao_itens pk_grade_comissao_itens; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_grade_comissao_itens
    ADD CONSTRAINT pk_grade_comissao_itens PRIMARY KEY (grade_comissao_itens_id);


--
-- Name: int_config pk_int_config; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.int_config
    ADD CONSTRAINT pk_int_config PRIMARY KEY (config_id);


--
-- Name: int_grupo pk_int_grupo; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.int_grupo
    ADD CONSTRAINT pk_int_grupo PRIMARY KEY (final_grupo_id);


--
-- Name: int_jogo pk_int_jogo; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.int_jogo
    ADD CONSTRAINT pk_int_jogo PRIMARY KEY (jogo_id);


--
-- Name: cad_modalidade pk_modalidade; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_modalidade
    ADD CONSTRAINT pk_modalidade PRIMARY KEY (modalidade_id);


--
-- Name: mov_bilhetinho pk_mov_bilhetinho; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_bilhetinho
    ADD CONSTRAINT pk_mov_bilhetinho PRIMARY KEY (bilhetinho_id);


--
-- Name: mov_bilhetinho_sort_palpite pk_mov_bilhetinho_sort_palpite; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_bilhetinho_sort_palpite
    ADD CONSTRAINT pk_mov_bilhetinho_sort_palpite PRIMARY KEY (bilhetinho_palpites_id);


--
-- Name: mov_bilhetinho_sorteio pk_mov_bilhetinho_sorteio; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_bilhetinho_sorteio
    ADD CONSTRAINT pk_mov_bilhetinho_sorteio PRIMARY KEY (bilhetinho_id, sorteio_id);


--
-- Name: mov_jb pk_mov_jb; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb
    ADD CONSTRAINT pk_mov_jb PRIMARY KEY (jb_id);


--
-- Name: mov_jb_descarte mov_jb_descarte_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb_descarte
    ADD CONSTRAINT mov_jb_descarte_pkey PRIMARY KEY (vendedor_id, chave_idempotencia);


--
-- Name: mov_jb_sort_palpite pk_mov_jb_sort_palpite; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb_sort_palpite
    ADD CONSTRAINT pk_mov_jb_sort_palpite PRIMARY KEY (jb_palpites_id);


--
-- Name: mov_jb_sorteio pk_mov_jb_sorteio; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb_sorteio
    ADD CONSTRAINT pk_mov_jb_sorteio PRIMARY KEY (jb_sorteio_id);


--
-- Name: mov_sorteio pk_mov_sorteio; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_sorteio
    ADD CONSTRAINT pk_mov_sorteio PRIMARY KEY (sorteio_id);


--
-- Name: cfg_palpite_cotado pk_palpite_cotado; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_palpite_cotado
    ADD CONSTRAINT pk_palpite_cotado PRIMARY KEY (palpite_cotado_id);


--
-- Name: cfg_parametros pk_parametros; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_parametros
    ADD CONSTRAINT pk_parametros PRIMARY KEY (parametros_id);


--
-- Name: cad_terminal pk_terminal; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_terminal
    ADD CONSTRAINT pk_terminal PRIMARY KEY (terminal_id);


--
-- Name: cad_vendedor pk_vendedor; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_vendedor
    ADD CONSTRAINT pk_vendedor PRIMARY KEY (vendedor_id);


--
-- Name: cfg_vendedor_mod_comissao pk_vendedor_mod_comissao; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_vendedor_mod_comissao
    ADD CONSTRAINT pk_vendedor_mod_comissao PRIMARY KEY (vendedor_mod_comissao_id);


--
-- Name: system_access_log system_access_log_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_access_log
    ADD CONSTRAINT system_access_log_pkey PRIMARY KEY (id);


--
-- Name: system_access_notification_log system_access_notification_log_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_access_notification_log
    ADD CONSTRAINT system_access_notification_log_pkey PRIMARY KEY (id);


--
-- Name: system_change_log system_change_log_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_change_log
    ADD CONSTRAINT system_change_log_pkey PRIMARY KEY (id);


--
-- Name: system_document_bookmark system_document_bookmark_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_document_bookmark
    ADD CONSTRAINT system_document_bookmark_pkey PRIMARY KEY (id);


--
-- Name: system_document_group system_document_group_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_document_group
    ADD CONSTRAINT system_document_group_pkey PRIMARY KEY (id);


--
-- Name: system_document system_document_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_document
    ADD CONSTRAINT system_document_pkey PRIMARY KEY (id);


--
-- Name: system_document_user system_document_user_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_document_user
    ADD CONSTRAINT system_document_user_pkey PRIMARY KEY (id);


--
-- Name: system_folder_bookmark system_folder_bookmark_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_folder_bookmark
    ADD CONSTRAINT system_folder_bookmark_pkey PRIMARY KEY (id);


--
-- Name: system_folder_group system_folder_group_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_folder_group
    ADD CONSTRAINT system_folder_group_pkey PRIMARY KEY (id);


--
-- Name: system_folder system_folder_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_folder
    ADD CONSTRAINT system_folder_pkey PRIMARY KEY (id);


--
-- Name: system_folder_user system_folder_user_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_folder_user
    ADD CONSTRAINT system_folder_user_pkey PRIMARY KEY (id);


--
-- Name: system_group system_group_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_group
    ADD CONSTRAINT system_group_pkey PRIMARY KEY (id);


--
-- Name: system_group_program system_group_program_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_group_program
    ADD CONSTRAINT system_group_program_pkey PRIMARY KEY (id);


--
-- Name: system_message system_message_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_message
    ADD CONSTRAINT system_message_pkey PRIMARY KEY (id);


--
-- Name: system_message_tag system_message_tag_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_message_tag
    ADD CONSTRAINT system_message_tag_pkey PRIMARY KEY (id);


--
-- Name: system_notification system_notification_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_notification
    ADD CONSTRAINT system_notification_pkey PRIMARY KEY (id);


--
-- Name: system_post_comment system_post_comment_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_post_comment
    ADD CONSTRAINT system_post_comment_pkey PRIMARY KEY (id);


--
-- Name: system_post_like system_post_like_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_post_like
    ADD CONSTRAINT system_post_like_pkey PRIMARY KEY (id);


--
-- Name: system_post system_post_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_post
    ADD CONSTRAINT system_post_pkey PRIMARY KEY (id);


--
-- Name: system_post_share_group system_post_share_group_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_post_share_group
    ADD CONSTRAINT system_post_share_group_pkey PRIMARY KEY (id);


--
-- Name: system_post_tag system_post_tag_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_post_tag
    ADD CONSTRAINT system_post_tag_pkey PRIMARY KEY (id);


--
-- Name: system_program_method_role system_program_method_role_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_program_method_role
    ADD CONSTRAINT system_program_method_role_pkey PRIMARY KEY (id);


--
-- Name: system_program system_program_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_program
    ADD CONSTRAINT system_program_pkey PRIMARY KEY (id);


--
-- Name: system_request_log system_request_log_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_request_log
    ADD CONSTRAINT system_request_log_pkey PRIMARY KEY (id);


--
-- Name: system_role system_role_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_role
    ADD CONSTRAINT system_role_pkey PRIMARY KEY (id);


--
-- Name: system_schedule_log system_schedule_log_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_schedule_log
    ADD CONSTRAINT system_schedule_log_pkey PRIMARY KEY (id);


--
-- Name: system_schedule system_schedule_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_schedule
    ADD CONSTRAINT system_schedule_pkey PRIMARY KEY (id);


--
-- Name: system_sql_changes system_sql_changes_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_sql_changes
    ADD CONSTRAINT system_sql_changes_pkey PRIMARY KEY (id);


--
-- Name: system_sql_log system_sql_log_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_sql_log
    ADD CONSTRAINT system_sql_log_pkey PRIMARY KEY (id);


--
-- Name: system_unit system_unit_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_unit
    ADD CONSTRAINT system_unit_pkey PRIMARY KEY (id);


--
-- Name: system_user_group system_user_group_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_user_group
    ADD CONSTRAINT system_user_group_pkey PRIMARY KEY (id);


--
-- Name: system_user_old_password system_user_old_password_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_user_old_password
    ADD CONSTRAINT system_user_old_password_pkey PRIMARY KEY (id);


--
-- Name: system_user_program system_user_program_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_user_program
    ADD CONSTRAINT system_user_program_pkey PRIMARY KEY (id);


--
-- Name: system_user_role system_user_role_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_user_role
    ADD CONSTRAINT system_user_role_pkey PRIMARY KEY (id);


--
-- Name: system_user_unit system_user_unit_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_user_unit
    ADD CONSTRAINT system_user_unit_pkey PRIMARY KEY (id);


--
-- Name: system_users system_users_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_users
    ADD CONSTRAINT system_users_pkey PRIMARY KEY (id);


--
-- Name: system_wiki_page system_wiki_page_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_wiki_page
    ADD CONSTRAINT system_wiki_page_pkey PRIMARY KEY (id);


--
-- Name: system_wiki_share_group system_wiki_share_group_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_wiki_share_group
    ADD CONSTRAINT system_wiki_share_group_pkey PRIMARY KEY (id);


--
-- Name: system_wiki_tag system_wiki_tag_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_wiki_tag
    ADD CONSTRAINT system_wiki_tag_pkey PRIMARY KEY (id);


--
-- Name: mov_sorteio unq_sorteio_ext_num; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_sorteio
    ADD CONSTRAINT unq_sorteio_ext_num UNIQUE (extracao_id, sorteio_numero);


--
-- Name: mov_fechamento_dia uq_fechamento_dia_vendedor_data; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_fechamento_dia
    ADD CONSTRAINT uq_fechamento_dia_vendedor_data UNIQUE (vendedor_id, data_referencia);


--
-- Name: cad_modalidade_jogo_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cad_modalidade_jogo_id_idx ON public.cad_modalidade USING btree (jogo_id);


--
-- Name: cfg_palpite_cotado_palpite_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX cfg_palpite_cotado_palpite_idx ON public.cfg_palpite_cotado USING btree (palpite, modalidade_id);


--
-- Name: idx_caixa_lancamentos_coletor_data; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_caixa_lancamentos_coletor_data ON public.mov_caixa_lancamentos USING btree (coletor_id, data) WHERE (coletor_id IS NOT NULL);


--
-- Name: idx_mob_auth_token_expires; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_mob_auth_token_expires ON public.mob_auth_token USING btree (expires_at);


--
-- Name: idx_mob_auth_token_revoked; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_mob_auth_token_revoked ON public.mob_auth_token USING btree (revoked);


--
-- Name: idx_mob_auth_token_user; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_mob_auth_token_user ON public.mob_auth_token USING btree (user_id);


--
-- Name: idx_mov_jb_sorteio_pagamento_chave; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_mov_jb_sorteio_pagamento_chave ON public.mov_jb_sorteio USING btree (jb_id, pagamento_chave) WHERE (pagamento_chave IS NOT NULL);


--
-- Name: idx_mov_jb_vendedor_autorizacao; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_mov_jb_vendedor_autorizacao ON public.mov_jb USING btree (vendedor_id, string_autorizacao);


--
-- Name: idx_mov_jb_vendedor_data_hora; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_mov_jb_vendedor_data_hora ON public.mov_jb USING btree (vendedor_id, data_hora);


--
-- Name: int_calculo_sorteio_abreviacao_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX int_calculo_sorteio_abreviacao_idx ON public.int_calculo_sorteio USING btree (abreviacao);


--
-- Name: int_config_filtro_banca_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX int_config_filtro_banca_idx ON public.int_config USING btree (filtro_banca);


--
-- Name: int_jogo_abreviacao_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX int_jogo_abreviacao_idx ON public.int_jogo USING btree (abreviacao);


--
-- Name: mov_jb_sort_palpite_jb_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX mov_jb_sort_palpite_jb_id_idx ON public.mov_jb_sort_palpite USING btree (jb_id);


--
-- Name: mov_jb_sort_palpite_jb_sorteio_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX mov_jb_sort_palpite_jb_sorteio_id_idx ON public.mov_jb_sort_palpite USING btree (jb_sorteio_id);


--
-- Name: mov_jb_sort_palpite_modalidade_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX mov_jb_sort_palpite_modalidade_id_idx ON public.mov_jb_sort_palpite USING btree (modalidade_id);


--
-- Name: mov_jb_sort_palpite_palpite_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX mov_jb_sort_palpite_palpite_idx ON public.mov_jb_sort_palpite USING btree (palpite);


--
-- Name: mov_jb_sort_palpite_sorteio_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX mov_jb_sort_palpite_sorteio_id_idx ON public.mov_jb_sort_palpite USING btree (sorteio_id);


--
-- Name: mov_jb_sorteio_jb_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX mov_jb_sorteio_jb_id_idx ON public.mov_jb_sorteio USING btree (jb_id);


--
-- Name: mov_jb_sorteio_modalidade_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX mov_jb_sorteio_modalidade_id_idx ON public.mov_jb_sorteio USING btree (modalidade_id);


--
-- Name: mov_jb_sorteio_palpites_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX mov_jb_sorteio_palpites_idx ON public.mov_jb_sorteio USING btree (palpites);


--
-- Name: mov_jb_sorteio_sorteio_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX mov_jb_sorteio_sorteio_id_idx ON public.mov_jb_sorteio USING btree (sorteio_id);


--
-- Name: sys_access_log_day_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_access_log_day_idx ON public.system_access_log USING btree (login_day);


--
-- Name: sys_access_log_login_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_access_log_login_idx ON public.system_access_log USING btree (login);


--
-- Name: sys_access_log_month_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_access_log_month_idx ON public.system_access_log USING btree (login_month);


--
-- Name: sys_access_log_year_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_access_log_year_idx ON public.system_access_log USING btree (login_year);


--
-- Name: sys_access_notification_log_login_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_access_notification_log_login_idx ON public.system_access_notification_log USING btree (login);


--
-- Name: sys_change_log_class_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_change_log_class_idx ON public.system_change_log USING btree (class_name);


--
-- Name: sys_change_log_date_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_change_log_date_idx ON public.system_change_log USING btree (logdate);


--
-- Name: sys_change_log_day_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_change_log_day_idx ON public.system_change_log USING btree (log_day);


--
-- Name: sys_change_log_login_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_change_log_login_idx ON public.system_change_log USING btree (login);


--
-- Name: sys_change_log_month_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_change_log_month_idx ON public.system_change_log USING btree (log_month);


--
-- Name: sys_change_log_table_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_change_log_table_idx ON public.system_change_log USING btree (tablename);


--
-- Name: sys_change_log_year_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_change_log_year_idx ON public.system_change_log USING btree (log_year);


--
-- Name: sys_document_bookmark_document_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_document_bookmark_document_idx ON public.system_document_bookmark USING btree (system_document_id);


--
-- Name: sys_document_bookmark_user_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_document_bookmark_user_idx ON public.system_document_bookmark USING btree (system_user_id);


--
-- Name: sys_document_folder_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_document_folder_idx ON public.system_document USING btree (system_folder_id);


--
-- Name: sys_document_group_document_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_document_group_document_idx ON public.system_document_group USING btree (document_id);


--
-- Name: sys_document_group_group_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_document_group_group_idx ON public.system_document_group USING btree (system_group_id);


--
-- Name: sys_document_user_document_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_document_user_document_idx ON public.system_document_user USING btree (document_id);


--
-- Name: sys_document_user_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_document_user_idx ON public.system_document USING btree (system_user_id);


--
-- Name: sys_document_user_user_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_document_user_user_idx ON public.system_document_user USING btree (system_user_id);


--
-- Name: sys_folder_bookmark_folder_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_folder_bookmark_folder_idx ON public.system_folder_bookmark USING btree (system_folder_id);


--
-- Name: sys_folder_bookmark_user_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_folder_bookmark_user_idx ON public.system_folder_bookmark USING btree (system_user_id);


--
-- Name: sys_folder_group_folder_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_folder_group_folder_idx ON public.system_folder_group USING btree (system_folder_id);


--
-- Name: sys_folder_group_group_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_folder_group_group_idx ON public.system_folder_group USING btree (system_group_id);


--
-- Name: sys_folder_name_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_folder_name_idx ON public.system_folder USING btree (name);


--
-- Name: sys_folder_parend_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_folder_parend_id_idx ON public.system_folder USING btree (system_folder_parent_id);


--
-- Name: sys_folder_user_folder_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_folder_user_folder_idx ON public.system_folder_user USING btree (system_folder_id);


--
-- Name: sys_folder_user_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_folder_user_id_idx ON public.system_folder USING btree (system_user_id);


--
-- Name: sys_folder_user_user_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_folder_user_user_idx ON public.system_folder_user USING btree (system_user_id);


--
-- Name: sys_group_name_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_group_name_idx ON public.system_group USING btree (name);


--
-- Name: sys_group_program_group_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_group_program_group_idx ON public.system_group_program USING btree (system_group_id);


--
-- Name: sys_group_program_program_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_group_program_program_idx ON public.system_group_program USING btree (system_program_id);


--
-- Name: sys_message_tag_msg_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_message_tag_msg_idx ON public.system_message_tag USING btree (system_message_id);


--
-- Name: sys_message_user_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_message_user_id_idx ON public.system_message USING btree (system_user_id);


--
-- Name: sys_message_user_to_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_message_user_to_idx ON public.system_message USING btree (system_user_to_id);


--
-- Name: sys_notification_user_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_notification_user_id_idx ON public.system_notification USING btree (system_user_id);


--
-- Name: sys_notification_user_to_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_notification_user_to_idx ON public.system_notification USING btree (system_user_to_id);


--
-- Name: sys_post_comment_post_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_post_comment_post_idx ON public.system_post_comment USING btree (system_post_id);


--
-- Name: sys_post_comment_user_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_post_comment_user_idx ON public.system_post_comment USING btree (system_user_id);


--
-- Name: sys_post_like_post_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_post_like_post_idx ON public.system_post_like USING btree (system_post_id);


--
-- Name: sys_post_like_user_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_post_like_user_idx ON public.system_post_like USING btree (system_user_id);


--
-- Name: sys_post_share_group_group_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_post_share_group_group_idx ON public.system_post_share_group USING btree (system_group_id);


--
-- Name: sys_post_share_group_post_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_post_share_group_post_idx ON public.system_post_share_group USING btree (system_post_id);


--
-- Name: sys_post_tag_post_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_post_tag_post_idx ON public.system_post_tag USING btree (system_post_id);


--
-- Name: sys_post_user_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_post_user_idx ON public.system_post USING btree (system_user_id);


--
-- Name: sys_preference_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_preference_id_idx ON public.system_preference USING btree (id);


--
-- Name: sys_program_controller_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_program_controller_idx ON public.system_program USING btree (controller);


--
-- Name: sys_program_method_role_program_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_program_method_role_program_idx ON public.system_program_method_role USING btree (system_program_id);


--
-- Name: sys_program_method_role_role_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_program_method_role_role_idx ON public.system_program_method_role USING btree (system_role_id);


--
-- Name: sys_program_name_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_program_name_idx ON public.system_program USING btree (name);


--
-- Name: sys_request_log_class_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_request_log_class_idx ON public.system_request_log USING btree (class_name);


--
-- Name: sys_request_log_date_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_request_log_date_idx ON public.system_request_log USING btree (logdate);


--
-- Name: sys_request_log_day_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_request_log_day_idx ON public.system_request_log USING btree (log_day);


--
-- Name: sys_request_log_login_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_request_log_login_idx ON public.system_request_log USING btree (login);


--
-- Name: sys_request_log_method_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_request_log_method_idx ON public.system_request_log USING btree (class_method);


--
-- Name: sys_request_log_month_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_request_log_month_idx ON public.system_request_log USING btree (log_month);


--
-- Name: sys_request_log_year_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_request_log_year_idx ON public.system_request_log USING btree (log_year);


--
-- Name: sys_role_name_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_role_name_idx ON public.system_role USING btree (name);


--
-- Name: sys_schedule_log_class_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_schedule_log_class_idx ON public.system_schedule_log USING btree (class_name);


--
-- Name: sys_schedule_log_method_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_schedule_log_method_idx ON public.system_schedule_log USING btree (method);


--
-- Name: sys_sql_log_class_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_sql_log_class_idx ON public.system_sql_log USING btree (class_name);


--
-- Name: sys_sql_log_database_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_sql_log_database_idx ON public.system_sql_log USING btree (database_name);


--
-- Name: sys_sql_log_date_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_sql_log_date_idx ON public.system_sql_log USING btree (logdate);


--
-- Name: sys_sql_log_day_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_sql_log_day_idx ON public.system_sql_log USING btree (log_day);


--
-- Name: sys_sql_log_login_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_sql_log_login_idx ON public.system_sql_log USING btree (login);


--
-- Name: sys_sql_log_month_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_sql_log_month_idx ON public.system_sql_log USING btree (log_month);


--
-- Name: sys_sql_log_year_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_sql_log_year_idx ON public.system_sql_log USING btree (log_year);


--
-- Name: sys_sqlchanges_dbname_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_sqlchanges_dbname_idx ON public.system_sql_changes USING btree (db_name);


--
-- Name: sys_sqlchanges_sqldate_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_sqlchanges_sqldate_idx ON public.system_sql_changes USING btree (sql_date);


--
-- Name: sys_sqlchanges_sqlhash_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_sqlchanges_sqlhash_idx ON public.system_sql_changes USING btree (sql_hash);


--
-- Name: sys_unit_name_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_unit_name_idx ON public.system_unit USING btree (name);


--
-- Name: sys_user_group_group_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_user_group_group_idx ON public.system_user_group USING btree (system_group_id);


--
-- Name: sys_user_group_user_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_user_group_user_idx ON public.system_user_group USING btree (system_user_id);


--
-- Name: sys_user_old_password_user_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_user_old_password_user_idx ON public.system_user_old_password USING btree (system_user_id);


--
-- Name: sys_user_program_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_user_program_idx ON public.system_users USING btree (frontpage_id);


--
-- Name: sys_user_program_program_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_user_program_program_idx ON public.system_user_program USING btree (system_program_id);


--
-- Name: sys_user_program_user_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_user_program_user_idx ON public.system_user_program USING btree (system_user_id);


--
-- Name: sys_user_role_role_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_user_role_role_idx ON public.system_user_role USING btree (system_role_id);


--
-- Name: sys_user_role_user_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_user_role_user_idx ON public.system_user_role USING btree (system_user_id);


--
-- Name: sys_user_unit_unit_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_user_unit_unit_idx ON public.system_user_unit USING btree (system_unit_id);


--
-- Name: sys_user_unit_user_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_user_unit_user_idx ON public.system_user_unit USING btree (system_user_id);


--
-- Name: sys_users_name_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_users_name_idx ON public.system_users USING btree (name);


--
-- Name: sys_wiki_page_user_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_wiki_page_user_idx ON public.system_wiki_page USING btree (system_user_id);


--
-- Name: sys_wiki_share_group_group_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_wiki_share_group_group_idx ON public.system_wiki_share_group USING btree (system_group_id);


--
-- Name: sys_wiki_share_group_page_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_wiki_share_group_page_idx ON public.system_wiki_share_group USING btree (system_wiki_page_id);


--
-- Name: sys_wiki_tag_page_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sys_wiki_tag_page_idx ON public.system_wiki_tag USING btree (system_wiki_page_id);


--
-- Name: uq_cad_extracao_instantanea; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX uq_cad_extracao_instantanea ON public.cad_extracao USING btree (extracao_instantanea) WHERE (extracao_instantanea = 'S'::bpchar);


--
-- Name: uq_caixa_lancamentos_chave; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX uq_caixa_lancamentos_chave ON public.mov_caixa_lancamentos USING btree (coletor_id, chave_idempotencia) WHERE (chave_idempotencia IS NOT NULL);


--
-- Name: uq_coletor_area_area_ativa; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX uq_coletor_area_area_ativa ON public.cfg_coletor_area USING btree (area_id) WHERE ativo;


--
-- Name: uq_coletor_area_par; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX uq_coletor_area_par ON public.cfg_coletor_area USING btree (coletor_id, area_id);


--
-- Name: uq_mov_caixa_data_vendedor; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX uq_mov_caixa_data_vendedor ON public.mov_caixa USING btree (data, vendedor_id);


--
-- Name: uq_mov_jb_chave_idempotencia; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX uq_mov_jb_chave_idempotencia ON public.mov_jb USING btree (vendedor_id, chave_idempotencia) WHERE (chave_idempotencia IS NOT NULL);


--
-- Name: uq_mov_sorteio_aberto_extracao_data; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX uq_mov_sorteio_aberto_extracao_data ON public.mov_sorteio USING btree (extracao_id, data_sorteio) WHERE (situacao = 'A'::bpchar);


--
-- Name: mov_caixa trg_mov_caixa_calcula_saldo; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_mov_caixa_calcula_saldo BEFORE INSERT OR UPDATE ON public.mov_caixa FOR EACH ROW EXECUTE FUNCTION public.func_trg_mov_caixa_calcula_saldo();


--
-- Name: mov_caixa_lancamentos trg_mov_caixa_lancamentos; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_mov_caixa_lancamentos BEFORE DELETE ON public.mov_caixa_lancamentos FOR EACH ROW EXECUTE FUNCTION public.func_trg_mov_caixa_lancamentos();


--
-- Name: mov_caixa_lancamentos trg_mov_caixa_lancamentos_ai1; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_mov_caixa_lancamentos_ai1 AFTER INSERT ON public.mov_caixa_lancamentos FOR EACH ROW EXECUTE FUNCTION public.func_trg_ai1_mov_caixa_lancamentos();


--
-- Name: cad_extracao trg_mv_cad_extracao_cria_sorteios; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_mv_cad_extracao_cria_sorteios AFTER INSERT OR UPDATE ON public.cad_extracao FOR EACH ROW EXECUTE FUNCTION public.func_trg_cad_extracao_criar_sorteio();


--
-- Name: cad_extracao trg_mv_cad_extracao_validacao; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_mv_cad_extracao_validacao BEFORE INSERT OR DELETE OR UPDATE ON public.cad_extracao FOR EACH ROW EXECUTE FUNCTION public.func_trg_cad_extracao_validacao();


--
-- Name: mov_jb trg_mv_jb; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_mv_jb BEFORE INSERT ON public.mov_jb FOR EACH ROW EXECUTE FUNCTION public.func_trg_mv_jb_datahora();


--
-- Name: mov_jb_sort_palpite trg_mv_jb_sorteio; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_mv_jb_sorteio AFTER UPDATE ON public.mov_jb_sort_palpite FOR EACH ROW EXECUTE FUNCTION public.func_trg_mv_jb_sorteio_pagamento();


--
-- Name: mov_jb_sorteio trg_mv_jb_sorteio; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_mv_jb_sorteio AFTER INSERT OR DELETE OR UPDATE ON public.mov_jb_sorteio FOR EACH ROW EXECUTE FUNCTION public.func_trg_mv_jb_sorteio_atualiza_palpites();


--
-- Name: mov_jb_sorteio trg_mv_jb_sorteio_comissao; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_mv_jb_sorteio_comissao BEFORE INSERT ON public.mov_jb_sorteio FOR EACH ROW EXECUTE FUNCTION public.func_trg_mv_jb_sorteio_comissao();


--
-- Name: mov_jb_sorteio trg_mv_jb_sorteio_instantaneo; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_mv_jb_sorteio_instantaneo BEFORE INSERT ON public.mov_jb_sorteio FOR EACH ROW EXECUTE FUNCTION public.func_trg_mov_jb_sorteio_instantaneo();


--
-- Name: mov_jb_sorteio trg_mv_jb_sorteio_previsao; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_mv_jb_sorteio_previsao BEFORE INSERT ON public.mov_jb_sorteio FOR EACH ROW EXECUTE FUNCTION public.func_trg_mov_jb_sorteio_previsao();


--
-- Name: mov_sorteio trg_mv_sorteio_cria_sorteio_aberto; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_mv_sorteio_cria_sorteio_aberto AFTER UPDATE ON public.mov_sorteio FOR EACH ROW EXECUTE FUNCTION public.func_trg_mv_sorteio_cria_novo_sorteio_aberto();


--
-- Name: mov_sorteio trg_mv_sorteio_verifica_ganhadores; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_mv_sorteio_verifica_ganhadores AFTER INSERT OR UPDATE ON public.mov_sorteio FOR EACH ROW EXECUTE FUNCTION public.func_trg_mv_sorteio_regular();


--
-- Name: mov_sorteio trg_mv_sorteio_verifica_ganhadores_lotinha; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_mv_sorteio_verifica_ganhadores_lotinha AFTER INSERT OR UPDATE ON public.mov_sorteio FOR EACH ROW EXECUTE FUNCTION public.func_trg_mv_sorteio_lotinha();


--
-- Name: mov_sorteio trg_mv_sorteio_verifica_ganhadores_qui_sen; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_mv_sorteio_verifica_ganhadores_qui_sen AFTER INSERT OR UPDATE ON public.mov_sorteio FOR EACH ROW EXECUTE FUNCTION public.func_trg_mv_sorteio_qui_sen();


--
-- Name: cad_extracao cad_extracao_fk; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_extracao
    ADD CONSTRAINT cad_extracao_fk FOREIGN KEY (calculo_id) REFERENCES public.int_calculo_sorteio(calculo_id);


--
-- Name: data_jb_sort_palpite data_jb_sort_palpite_fk; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.data_jb_sort_palpite
    ADD CONSTRAINT data_jb_sort_palpite_fk FOREIGN KEY (id_usuario) REFERENCES public.system_users(id);


--
-- Name: data_jb_sort_palpite data_jb_sort_palpite_jb_palpites_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.data_jb_sort_palpite
    ADD CONSTRAINT data_jb_sort_palpite_jb_palpites_id_fkey FOREIGN KEY (jb_palpites_id) REFERENCES public.mov_jb_sort_palpite(jb_palpites_id) ON UPDATE CASCADE ON DELETE CASCADE;


--
-- Name: cfg_area_comissao_modalidade fk_area_comissao_area_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_area_comissao_modalidade
    ADD CONSTRAINT fk_area_comissao_area_id FOREIGN KEY (area_id) REFERENCES public.cad_area(area_id) ON UPDATE CASCADE;


--
-- Name: cfg_area_comissao_modalidade fk_area_comissao_modalidade_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_area_comissao_modalidade
    ADD CONSTRAINT fk_area_comissao_modalidade_id FOREIGN KEY (modalidade_id) REFERENCES public.cad_modalidade(modalidade_id) ON UPDATE CASCADE;


--
-- Name: cfg_area_cotacao fk_area_cotacao_area_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_area_cotacao
    ADD CONSTRAINT fk_area_cotacao_area_id FOREIGN KEY (area_id) REFERENCES public.cad_area(area_id) ON UPDATE CASCADE;


--
-- Name: cfg_area_cotacao fk_area_cotacao_extracao_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_area_cotacao
    ADD CONSTRAINT fk_area_cotacao_extracao_id FOREIGN KEY (extracao_id) REFERENCES public.cad_extracao(extracao_id) ON UPDATE CASCADE;


--
-- Name: cfg_area_cotacao fk_area_cotacao_modalidade_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_area_cotacao
    ADD CONSTRAINT fk_area_cotacao_modalidade_id FOREIGN KEY (modalidade_id) REFERENCES public.cad_modalidade(modalidade_id) ON UPDATE CASCADE;


--
-- Name: cfg_extracao_descarga fk_area_extra_desca_modali_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_extracao_descarga
    ADD CONSTRAINT fk_area_extra_desca_modali_id FOREIGN KEY (modalidade_id) REFERENCES public.cad_modalidade(modalidade_id) ON UPDATE CASCADE;


--
-- Name: cfg_extracao_descarga fk_area_extra_descar_extra_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_extracao_descarga
    ADD CONSTRAINT fk_area_extra_descar_extra_id FOREIGN KEY (extracao_id) REFERENCES public.cad_extracao(extracao_id) ON UPDATE CASCADE;


--
-- Name: cfg_area_extracao fk_area_extracao_area_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_area_extracao
    ADD CONSTRAINT fk_area_extracao_area_id FOREIGN KEY (area_id) REFERENCES public.cad_area(area_id) ON UPDATE CASCADE;


--
-- Name: cfg_area_extracao fk_area_extracao_extracao_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_area_extracao
    ADD CONSTRAINT fk_area_extracao_extracao_id FOREIGN KEY (extracao_id) REFERENCES public.cad_extracao(extracao_id) ON UPDATE CASCADE;


--
-- Name: cfg_vendedor_mod_comissao fk_area_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_vendedor_mod_comissao
    ADD CONSTRAINT fk_area_id FOREIGN KEY (area_id) REFERENCES public.cad_area(area_id) ON UPDATE CASCADE;


--
-- Name: cfg_area_limite fk_area_limite_area_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_area_limite
    ADD CONSTRAINT fk_area_limite_area_id FOREIGN KEY (area_id) REFERENCES public.cad_area(area_id) ON UPDATE CASCADE;


--
-- Name: cfg_area_limite fk_area_limite_modalidade_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_area_limite
    ADD CONSTRAINT fk_area_limite_modalidade_id FOREIGN KEY (modalidade_id) REFERENCES public.cad_modalidade(modalidade_id) ON UPDATE CASCADE;


--
-- Name: mov_bilhetinho_sorteio fk_bil_sorteio_bilhetinho; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_bilhetinho_sorteio
    ADD CONSTRAINT fk_bil_sorteio_bilhetinho FOREIGN KEY (bilhetinho_id) REFERENCES public.mov_bilhetinho(bilhetinho_id) ON UPDATE CASCADE ON DELETE CASCADE;


--
-- Name: mov_bilhetinho_sorteio fk_bil_sorteio_modalidade; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_bilhetinho_sorteio
    ADD CONSTRAINT fk_bil_sorteio_modalidade FOREIGN KEY (modalidade_id) REFERENCES public.cad_modalidade(modalidade_id) ON UPDATE CASCADE;


--
-- Name: mov_bilhetinho_sorteio fk_bil_sorteio_sorteio; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_bilhetinho_sorteio
    ADD CONSTRAINT fk_bil_sorteio_sorteio FOREIGN KEY (sorteio_id) REFERENCES public.mov_sorteio(sorteio_id) ON UPDATE CASCADE;


--
-- Name: mov_bilhetinho fk_bilhetinho_area; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_bilhetinho
    ADD CONSTRAINT fk_bilhetinho_area FOREIGN KEY (area_id) REFERENCES public.cad_area(area_id) ON UPDATE CASCADE;


--
-- Name: mov_bilhetinho fk_bilhetinho_coletor; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_bilhetinho
    ADD CONSTRAINT fk_bilhetinho_coletor FOREIGN KEY (coletor_id) REFERENCES public.cad_coletor(coletor_id) ON UPDATE CASCADE;


--
-- Name: mov_bilhetinho_sort_palpite fk_bilhetinho_sort_palpite; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_bilhetinho_sort_palpite
    ADD CONSTRAINT fk_bilhetinho_sort_palpite FOREIGN KEY (bilhetinho_id, sorteio_id) REFERENCES public.mov_bilhetinho_sorteio(bilhetinho_id, sorteio_id) ON UPDATE CASCADE ON DELETE CASCADE;


--
-- Name: mov_bilhetinho fk_bilhetinho_terminal; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_bilhetinho
    ADD CONSTRAINT fk_bilhetinho_terminal FOREIGN KEY (terminal_id) REFERENCES public.cad_terminal(terminal_id) ON UPDATE CASCADE;


--
-- Name: mov_bilhetinho fk_bilhetinho_vendedor; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_bilhetinho
    ADD CONSTRAINT fk_bilhetinho_vendedor FOREIGN KEY (vendedor_id) REFERENCES public.cad_vendedor(vendedor_id) ON UPDATE CASCADE;


--
-- Name: cad_modalidade_bilhetinho fk_cad_modal_bilhetinho_modal; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_modalidade_bilhetinho
    ADD CONSTRAINT fk_cad_modal_bilhetinho_modal FOREIGN KEY (modalidade_id) REFERENCES public.cad_modalidade(modalidade_id) ON UPDATE CASCADE ON DELETE CASCADE;


--
-- Name: cad_modalidade_jb fk_cad_modal_jb_modal; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_modalidade_jb
    ADD CONSTRAINT fk_cad_modal_jb_modal FOREIGN KEY (modalidade_id) REFERENCES public.cad_modalidade(modalidade_id) ON UPDATE CASCADE ON DELETE CASCADE;


--
-- Name: mov_caixa_lancamentos fk_caixa_lancamentos_operacao; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_caixa_lancamentos
    ADD CONSTRAINT fk_caixa_lancamentos_operacao FOREIGN KEY (operacao_id) REFERENCES public.mov_caixa_operacao(operacao_id) ON UPDATE CASCADE;


--
-- Name: mov_caixa_lancamentos fk_caixa_lancamentos_usuario; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_caixa_lancamentos
    ADD CONSTRAINT fk_caixa_lancamentos_usuario FOREIGN KEY (lancado_usuario_id) REFERENCES public.system_users(id) ON UPDATE CASCADE ON DELETE RESTRICT;


--
-- Name: mov_caixa_lancamentos fk_caixa_lancamentos_vendedor; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_caixa_lancamentos
    ADD CONSTRAINT fk_caixa_lancamentos_vendedor FOREIGN KEY (vendedor_id) REFERENCES public.cad_vendedor(vendedor_id) ON UPDATE CASCADE;


--
-- Name: mov_caixa fk_caixa_vendedor; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_caixa
    ADD CONSTRAINT fk_caixa_vendedor FOREIGN KEY (vendedor_id) REFERENCES public.cad_vendedor(vendedor_id) ON UPDATE CASCADE;


--
-- Name: cfg_coletor_area fk_coletor_area_area_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_coletor_area
    ADD CONSTRAINT fk_coletor_area_area_id FOREIGN KEY (area_id) REFERENCES public.cad_area(area_id) ON UPDATE CASCADE;


--
-- Name: cfg_coletor_area fk_coletor_area_coletor_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_coletor_area
    ADD CONSTRAINT fk_coletor_area_coletor_id FOREIGN KEY (coletor_id) REFERENCES public.cad_coletor(coletor_id) ON UPDATE CASCADE;


--
-- Name: cad_coletor fk_coletor_area_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_coletor
    ADD CONSTRAINT fk_coletor_area_id FOREIGN KEY (area_id) REFERENCES public.cad_area(area_id) ON UPDATE CASCADE;


--
-- Name: cad_coletor fk_coletor_usuario; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_coletor
    ADD CONSTRAINT fk_coletor_usuario FOREIGN KEY (usuario_id) REFERENCES public.system_users(id) ON UPDATE CASCADE;


--
-- Name: cfg_extracao_modalidade fk_extracao_mod_extracao_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_extracao_modalidade
    ADD CONSTRAINT fk_extracao_mod_extracao_id FOREIGN KEY (extracao_id) REFERENCES public.cad_extracao(extracao_id) ON UPDATE CASCADE;


--
-- Name: cfg_extracao_modalidade fk_extracao_mod_modalidade_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_extracao_modalidade
    ADD CONSTRAINT fk_extracao_mod_modalidade_id FOREIGN KEY (modalidade_id) REFERENCES public.cad_modalidade(modalidade_id) ON UPDATE CASCADE;


--
-- Name: cfg_grade_comissao_itens fk_grade_comissao_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_grade_comissao_itens
    ADD CONSTRAINT fk_grade_comissao_id FOREIGN KEY (grade_comissao_id) REFERENCES public.cfg_grade_comissao(grade_comissao_id) ON UPDATE CASCADE;


--
-- Name: mov_jb fk_jb_area; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb
    ADD CONSTRAINT fk_jb_area FOREIGN KEY (area_id) REFERENCES public.cad_area(area_id) ON UPDATE CASCADE;


--
-- Name: mov_jb fk_jb_coletor; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb
    ADD CONSTRAINT fk_jb_coletor FOREIGN KEY (coletor_id) REFERENCES public.cad_coletor(coletor_id) ON UPDATE CASCADE;


--
-- Name: mov_jb_sort_palpite fk_jb_sort_pal_extracao; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb_sort_palpite
    ADD CONSTRAINT fk_jb_sort_pal_extracao FOREIGN KEY (sorteio_id) REFERENCES public.mov_sorteio(sorteio_id) ON UPDATE CASCADE;


--
-- Name: mov_jb_sort_palpite fk_jb_sort_pal_jb; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb_sort_palpite
    ADD CONSTRAINT fk_jb_sort_pal_jb FOREIGN KEY (jb_id) REFERENCES public.mov_jb(jb_id) ON UPDATE CASCADE ON DELETE CASCADE;


--
-- Name: mov_jb_sort_palpite fk_jb_sort_pal_modalidade; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb_sort_palpite
    ADD CONSTRAINT fk_jb_sort_pal_modalidade FOREIGN KEY (modalidade_id) REFERENCES public.cad_modalidade(modalidade_id) ON UPDATE CASCADE;


--
-- Name: mov_jb_sort_palpite fk_jb_sort_pal_sorteio; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb_sort_palpite
    ADD CONSTRAINT fk_jb_sort_pal_sorteio FOREIGN KEY (jb_sorteio_id) REFERENCES public.mov_jb_sorteio(jb_sorteio_id) ON UPDATE CASCADE ON DELETE CASCADE;


--
-- Name: mov_jb_sort_palpite fk_jb_sort_pal_usuario; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb_sort_palpite
    ADD CONSTRAINT fk_jb_sort_pal_usuario FOREIGN KEY (pago_usuario_id) REFERENCES public.system_users(id) ON UPDATE CASCADE ON DELETE RESTRICT;


--
-- Name: mov_jb_sorteio fk_jb_sorteio_jb; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb_sorteio
    ADD CONSTRAINT fk_jb_sorteio_jb FOREIGN KEY (jb_id) REFERENCES public.mov_jb(jb_id) ON UPDATE CASCADE ON DELETE CASCADE;


--
-- Name: mov_jb_sorteio fk_jb_sorteio_modalidade; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb_sorteio
    ADD CONSTRAINT fk_jb_sorteio_modalidade FOREIGN KEY (modalidade_id) REFERENCES public.cad_modalidade(modalidade_id) ON UPDATE CASCADE;


--
-- Name: mov_jb_sorteio fk_jb_sorteio_pago_usuario; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb_sorteio
    ADD CONSTRAINT fk_jb_sorteio_pago_usuario FOREIGN KEY (pago_usuario_id) REFERENCES public.system_users(id);


--
-- Name: mov_jb_sorteio fk_jb_sorteio_sorteio; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb_sorteio
    ADD CONSTRAINT fk_jb_sorteio_sorteio FOREIGN KEY (sorteio_id) REFERENCES public.mov_sorteio(sorteio_id) ON UPDATE CASCADE;


--
-- Name: mov_jb fk_jb_terminal; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb
    ADD CONSTRAINT fk_jb_terminal FOREIGN KEY (terminal_id) REFERENCES public.cad_terminal(terminal_id) ON UPDATE CASCADE;


--
-- Name: mov_jb fk_jb_vendedor; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb
    ADD CONSTRAINT fk_jb_vendedor FOREIGN KEY (vendedor_id) REFERENCES public.cad_vendedor(vendedor_id) ON UPDATE CASCADE;


--
-- Name: cfg_grade_comissao_itens fk_modalidade_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_grade_comissao_itens
    ADD CONSTRAINT fk_modalidade_id FOREIGN KEY (modalidade_id) REFERENCES public.cad_modalidade(modalidade_id) ON UPDATE CASCADE;


--
-- Name: cad_modalidade fk_modalidade_jogo; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_modalidade
    ADD CONSTRAINT fk_modalidade_jogo FOREIGN KEY (jogo_id) REFERENCES public.int_jogo(jogo_id) ON UPDATE CASCADE;


--
-- Name: mov_sorteio fk_mov_sorteio_extracao; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_sorteio
    ADD CONSTRAINT fk_mov_sorteio_extracao FOREIGN KEY (extracao_id) REFERENCES public.cad_extracao(extracao_id) ON UPDATE CASCADE;


--
-- Name: cfg_palpite_cotado fk_palpite_cotado_modalidade_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_palpite_cotado
    ADD CONSTRAINT fk_palpite_cotado_modalidade_id FOREIGN KEY (modalidade_id) REFERENCES public.cad_modalidade(modalidade_id) ON UPDATE CASCADE;


--
-- Name: cad_vendedor fk_vendedor_area; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_vendedor
    ADD CONSTRAINT fk_vendedor_area FOREIGN KEY (area_id) REFERENCES public.cad_area(area_id) ON UPDATE CASCADE;


--
-- Name: cad_vendedor fk_vendedor_coletor; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_vendedor
    ADD CONSTRAINT fk_vendedor_coletor FOREIGN KEY (coletor_id) REFERENCES public.cad_coletor(coletor_id) ON UPDATE CASCADE;


--
-- Name: cfg_vendedor_mod_comissao fk_vendedor_modalidade_id; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_vendedor_mod_comissao
    ADD CONSTRAINT fk_vendedor_modalidade_id FOREIGN KEY (modalidade_id) REFERENCES public.cad_modalidade(modalidade_id) ON UPDATE CASCADE;


--
-- Name: cad_vendedor fk_vendedor_usuario; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_vendedor
    ADD CONSTRAINT fk_vendedor_usuario FOREIGN KEY (usuario_id) REFERENCES public.system_users(id) ON UPDATE CASCADE;


--
-- Name: system_user_area jhi_user_area_cad_area_fk; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_user_area
    ADD CONSTRAINT jhi_user_area_cad_area_fk FOREIGN KEY (area_id) REFERENCES public.cad_area(area_id) ON DELETE CASCADE;


--
-- Name: system_user_area jhi_user_area_jhi_user_fk; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_user_area
    ADD CONSTRAINT jhi_user_area_jhi_user_fk FOREIGN KEY (user_id) REFERENCES public.system_users(id) ON DELETE CASCADE;


--
-- Name: mov_caixa_lancamentos mov_caixa_lancamentos_coletor_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_caixa_lancamentos
    ADD CONSTRAINT mov_caixa_lancamentos_coletor_id_fkey FOREIGN KEY (coletor_id) REFERENCES public.cad_coletor(coletor_id) ON UPDATE CASCADE;


--
-- Name: mov_coleta_chave_excluida mov_coleta_chave_excluida_coletor_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_coleta_chave_excluida
    ADD CONSTRAINT mov_coleta_chave_excluida_coletor_id_fkey FOREIGN KEY (coletor_id) REFERENCES public.cad_coletor(coletor_id) ON UPDATE CASCADE;


--
-- Name: mov_fechamento_dia mov_fechamento_dia_vendedor_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_fechamento_dia
    ADD CONSTRAINT mov_fechamento_dia_vendedor_id_fkey FOREIGN KEY (vendedor_id) REFERENCES public.cad_vendedor(vendedor_id) ON UPDATE CASCADE;


--
-- Name: mov_jb_descarte mov_jb_descarte_vendedor_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb_descarte
    ADD CONSTRAINT mov_jb_descarte_vendedor_id_fkey FOREIGN KEY (vendedor_id) REFERENCES public.cad_vendedor(vendedor_id) ON DELETE CASCADE;


--
-- Name: system_document_bookmark system_document_bookmark_system_document_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_document_bookmark
    ADD CONSTRAINT system_document_bookmark_system_document_id_fkey FOREIGN KEY (system_document_id) REFERENCES public.system_document(id);


--
-- Name: system_document_group system_document_group_document_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_document_group
    ADD CONSTRAINT system_document_group_document_id_fkey FOREIGN KEY (document_id) REFERENCES public.system_document(id);


--
-- Name: system_document system_document_system_folder_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_document
    ADD CONSTRAINT system_document_system_folder_id_fkey FOREIGN KEY (system_folder_id) REFERENCES public.system_folder(id);


--
-- Name: system_document_user system_document_user_document_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_document_user
    ADD CONSTRAINT system_document_user_document_id_fkey FOREIGN KEY (document_id) REFERENCES public.system_document(id);


--
-- Name: system_folder_bookmark system_folder_bookmark_system_folder_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_folder_bookmark
    ADD CONSTRAINT system_folder_bookmark_system_folder_id_fkey FOREIGN KEY (system_folder_id) REFERENCES public.system_folder(id);


--
-- Name: system_folder_group system_folder_group_system_folder_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_folder_group
    ADD CONSTRAINT system_folder_group_system_folder_id_fkey FOREIGN KEY (system_folder_id) REFERENCES public.system_folder(id);


--
-- Name: system_folder system_folder_system_folder_parent_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_folder
    ADD CONSTRAINT system_folder_system_folder_parent_id_fkey FOREIGN KEY (system_folder_parent_id) REFERENCES public.system_folder(id);


--
-- Name: system_folder_user system_folder_user_system_folder_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_folder_user
    ADD CONSTRAINT system_folder_user_system_folder_id_fkey FOREIGN KEY (system_folder_id) REFERENCES public.system_folder(id);


--
-- Name: system_group_program system_group_program_system_group_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_group_program
    ADD CONSTRAINT system_group_program_system_group_id_fkey FOREIGN KEY (system_group_id) REFERENCES public.system_group(id);


--
-- Name: system_group_program system_group_program_system_program_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_group_program
    ADD CONSTRAINT system_group_program_system_program_id_fkey FOREIGN KEY (system_program_id) REFERENCES public.system_program(id);


--
-- Name: system_message_tag system_message_tag_system_message_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_message_tag
    ADD CONSTRAINT system_message_tag_system_message_id_fkey FOREIGN KEY (system_message_id) REFERENCES public.system_message(id);


--
-- Name: system_post_comment system_post_comment_system_post_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_post_comment
    ADD CONSTRAINT system_post_comment_system_post_id_fkey FOREIGN KEY (system_post_id) REFERENCES public.system_post(id);


--
-- Name: system_post_like system_post_like_system_post_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_post_like
    ADD CONSTRAINT system_post_like_system_post_id_fkey FOREIGN KEY (system_post_id) REFERENCES public.system_post(id);


--
-- Name: system_post_share_group system_post_share_group_system_post_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_post_share_group
    ADD CONSTRAINT system_post_share_group_system_post_id_fkey FOREIGN KEY (system_post_id) REFERENCES public.system_post(id);


--
-- Name: system_post_tag system_post_tag_system_post_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_post_tag
    ADD CONSTRAINT system_post_tag_system_post_id_fkey FOREIGN KEY (system_post_id) REFERENCES public.system_post(id);


--
-- Name: system_program_method_role system_program_method_role_system_program_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_program_method_role
    ADD CONSTRAINT system_program_method_role_system_program_id_fkey FOREIGN KEY (system_program_id) REFERENCES public.system_program(id);


--
-- Name: system_program_method_role system_program_method_role_system_role_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_program_method_role
    ADD CONSTRAINT system_program_method_role_system_role_id_fkey FOREIGN KEY (system_role_id) REFERENCES public.system_role(id);


--
-- Name: system_user_group system_user_group_system_group_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_user_group
    ADD CONSTRAINT system_user_group_system_group_id_fkey FOREIGN KEY (system_group_id) REFERENCES public.system_group(id);


--
-- Name: system_user_group system_user_group_system_user_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_user_group
    ADD CONSTRAINT system_user_group_system_user_id_fkey FOREIGN KEY (system_user_id) REFERENCES public.system_users(id);


--
-- Name: system_user_old_password system_user_old_password_system_user_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_user_old_password
    ADD CONSTRAINT system_user_old_password_system_user_id_fkey FOREIGN KEY (system_user_id) REFERENCES public.system_users(id);


--
-- Name: system_user_program system_user_program_system_program_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_user_program
    ADD CONSTRAINT system_user_program_system_program_id_fkey FOREIGN KEY (system_program_id) REFERENCES public.system_program(id);


--
-- Name: system_user_program system_user_program_system_user_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_user_program
    ADD CONSTRAINT system_user_program_system_user_id_fkey FOREIGN KEY (system_user_id) REFERENCES public.system_users(id);


--
-- Name: system_user_role system_user_role_system_role_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_user_role
    ADD CONSTRAINT system_user_role_system_role_id_fkey FOREIGN KEY (system_role_id) REFERENCES public.system_role(id);


--
-- Name: system_user_role system_user_role_system_user_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_user_role
    ADD CONSTRAINT system_user_role_system_user_id_fkey FOREIGN KEY (system_user_id) REFERENCES public.system_users(id);


--
-- Name: system_user_unit system_user_unit_system_unit_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_user_unit
    ADD CONSTRAINT system_user_unit_system_unit_id_fkey FOREIGN KEY (system_unit_id) REFERENCES public.system_unit(id);


--
-- Name: system_user_unit system_user_unit_system_user_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_user_unit
    ADD CONSTRAINT system_user_unit_system_user_id_fkey FOREIGN KEY (system_user_id) REFERENCES public.system_users(id);


--
-- Name: system_users system_users_frontpage_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_users
    ADD CONSTRAINT system_users_frontpage_id_fkey FOREIGN KEY (frontpage_id) REFERENCES public.system_program(id);


--
-- Name: system_users system_users_system_unit_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_users
    ADD CONSTRAINT system_users_system_unit_id_fkey FOREIGN KEY (system_unit_id) REFERENCES public.system_unit(id);


--
-- Name: system_wiki_share_group system_wiki_share_group_system_wiki_page_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_wiki_share_group
    ADD CONSTRAINT system_wiki_share_group_system_wiki_page_id_fkey FOREIGN KEY (system_wiki_page_id) REFERENCES public.system_wiki_page(id);


--
-- Name: system_wiki_tag system_wiki_tag_system_wiki_page_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.system_wiki_tag
    ADD CONSTRAINT system_wiki_tag_system_wiki_page_id_fkey FOREIGN KEY (system_wiki_page_id) REFERENCES public.system_wiki_page(id);


--
-- PostgreSQL database dump complete
--

\unrestrict V0hwasfXn5MG9XyEti0x9hD60623DcPhe2N6y7kgcvHYk3cUbuorAFNhgbhSj1G


-- Sorteios abertos das extrações mantidas (o pg_dump carrega os dados antes de
-- criar as triggers, então trg_mv_cad_extracao_cria_sorteios não disparou).
SET search_path = public;
SELECT func_mantem_sorteios_abertos(extracao_id) FROM cad_extracao ORDER BY extracao_id;
