--
-- PostgreSQL database dump
--

\restrict zooloo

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
-- Name: site; Type: SCHEMA; Schema: -; Owner: -
--

CREATE SCHEMA site;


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
              GANHOU_COLOCACAO_06 = 'N', GANHOU_COLOCACAO_07 = 'N', GANHOU_COLOCACAO_08 = 'N', GANHOU_COLOCACAO_09 = 'N', GANHOU_COLOCACAO_10 = 'N', GANHOU_PREMIO_TOTAL = 0 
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
-- Name: func_trg_mv_sorteio_numeros_sem_nulo(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE FUNCTION public.func_trg_mv_sorteio_numeros_sem_nulo() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    new.numeros_sorteados := COALESCE(new.numeros_sorteados, '');
    RETURN new;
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
            GANHOU_COLOCACAO_06 = 'N', GANHOU_COLOCACAO_07 = 'N', GANHOU_COLOCACAO_08 = 'N', GANHOU_COLOCACAO_09 = 'N', GANHOU_COLOCACAO_10 = 'N', GANHOU_PREMIO_TOTAL = 0 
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
                  mov_jb_sort_palpite.premio_colocacao_02 > 0 and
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
                  GANHOU_COLOCACAO_02 = 'N' and GANHOU_COLOCACAO_01 = 'N' and b > a and mov_jb_sort_palpite.premio_colocacao_03 > 0 and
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
    SET enable_nestloop TO 'off'
    SET jit TO 'off'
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
            GANHOU_COLOCACAO_06 = 'N', GANHOU_COLOCACAO_07 = 'N', GANHOU_COLOCACAO_08 = 'N', GANHOU_COLOCACAO_09 = 'N', GANHOU_COLOCACAO_10 = 'N', GANHOU_PREMIO_TOTAL = 0 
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

       IF EXISTS (SELECT 1 FROM mov_jb_sort_palpite p
                     JOIN cad_modalidade m ON m.modalidade_id = p.modalidade_id
                     JOIN int_jogo j ON j.jogo_id = m.jogo_id
                    WHERE p.sorteio_id = new.sorteio_id
                      AND trim(j.abreviacao) IN ('TD3Li','TD3L','TD3La','DD3Li','DD3L','DD3La')) THEN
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
        END IF;  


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


--
-- Name: func_trg_mov_jb_sorteio_previsao(); Type: FUNCTION; Schema: site; Owner: -
--

CREATE FUNCTION site.func_trg_mov_jb_sorteio_previsao() RETURNS trigger
    LANGUAGE plpgsql
    SET search_path TO 'site', 'public'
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
-- Name: func_trg_mv_jb_sorteio_atualiza_palpites(); Type: FUNCTION; Schema: site; Owner: -
--

CREATE FUNCTION site.func_trg_mv_jb_sorteio_atualiza_palpites() RETURNS trigger
    LANGUAGE plpgsql
    SET search_path TO 'site', 'public'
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
-- Name: func_trg_mv_jb_sorteio_pagamento(); Type: FUNCTION; Schema: site; Owner: -
--

CREATE FUNCTION site.func_trg_mv_jb_sorteio_pagamento() RETURNS trigger
    LANGUAGE plpgsql
    SET search_path TO 'site', 'public'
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
-- Name: func_trg_mv_sorteio_lotinha(); Type: FUNCTION; Schema: site; Owner: -
--

CREATE FUNCTION site.func_trg_mv_sorteio_lotinha() RETURNS trigger
    LANGUAGE plpgsql
    SET search_path TO 'site', 'public'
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
              GANHOU_COLOCACAO_06 = 'N', GANHOU_COLOCACAO_07 = 'N', GANHOU_COLOCACAO_08 = 'N', GANHOU_COLOCACAO_09 = 'N', GANHOU_COLOCACAO_10 = 'N', GANHOU_PREMIO_TOTAL = 0 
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
-- Name: func_trg_mv_sorteio_numeros_sem_nulo(); Type: FUNCTION; Schema: site; Owner: -
--

CREATE FUNCTION site.func_trg_mv_sorteio_numeros_sem_nulo() RETURNS trigger
    LANGUAGE plpgsql
    SET search_path TO 'site', 'public'
    AS $$
BEGIN
    new.numeros_sorteados := COALESCE(new.numeros_sorteados, '');
    RETURN new;
END;
$$;


--
-- Name: func_trg_mv_sorteio_qui_sen(); Type: FUNCTION; Schema: site; Owner: -
--

CREATE FUNCTION site.func_trg_mv_sorteio_qui_sen() RETURNS trigger
    LANGUAGE plpgsql
    SET search_path TO 'site', 'public'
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
            GANHOU_COLOCACAO_06 = 'N', GANHOU_COLOCACAO_07 = 'N', GANHOU_COLOCACAO_08 = 'N', GANHOU_COLOCACAO_09 = 'N', GANHOU_COLOCACAO_10 = 'N', GANHOU_PREMIO_TOTAL = 0 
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
                  mov_jb_sort_palpite.premio_colocacao_02 > 0 and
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
                  GANHOU_COLOCACAO_02 = 'N' and GANHOU_COLOCACAO_01 = 'N' and b > a and mov_jb_sort_palpite.premio_colocacao_03 > 0 and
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
-- Name: func_trg_mv_sorteio_regular(); Type: FUNCTION; Schema: site; Owner: -
--

CREATE FUNCTION site.func_trg_mv_sorteio_regular() RETURNS trigger
    LANGUAGE plpgsql
    SET enable_nestloop TO 'off'
    SET jit TO 'off'
    SET search_path TO 'site', 'public'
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
            GANHOU_COLOCACAO_06 = 'N', GANHOU_COLOCACAO_07 = 'N', GANHOU_COLOCACAO_08 = 'N', GANHOU_COLOCACAO_09 = 'N', GANHOU_COLOCACAO_10 = 'N', GANHOU_PREMIO_TOTAL = 0 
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

       IF EXISTS (SELECT 1 FROM mov_jb_sort_palpite p
                     JOIN cad_modalidade m ON m.modalidade_id = p.modalidade_id
                     JOIN int_jogo j ON j.jogo_id = m.jogo_id
                    WHERE p.sorteio_id = new.sorteio_id
                      AND trim(j.abreviacao) IN ('TD3Li','TD3L','TD3La','DD3Li','DD3L','DD3La')) THEN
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
        END IF;  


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
-- Name: liberar_cadastro_abandonado(text, text); Type: FUNCTION; Schema: site; Owner: -
--

CREATE FUNCTION site.liberar_cadastro_abandonado(p_login text, p_email text) RETURNS void
    LANGUAGE sql SECURITY DEFINER
    SET search_path TO 'pg_catalog', 'pg_temp'
    AS $$
    DELETE FROM site.usuario u
     -- O e-mail sai assim que o código vence: quem cadastrou pode não ser a dona dele.
     WHERE ((lower(login) = lower(p_login) AND criado_em < now() - interval '1 day')
            OR (lower(email) = lower(p_email) AND criado_em < now() - interval '15 minutes'))
       AND confirmado_em IS NULL AND bloqueado_em IS NULL AND verificacao = 'pendente'
       -- O papel do site poderia limpar confirmado_em; a auditoria ele não altera.
       AND NOT EXISTS (SELECT 1 FROM site.auditoria a WHERE a.usuario_id = u.usuario_id AND a.evento = 'confirmou_email')
$$;


--
-- Name: travar_sorteios(integer[]); Type: FUNCTION; Schema: site; Owner: -
--

CREATE FUNCTION site.travar_sorteios(ids integer[]) RETURNS void
    LANGUAGE plpgsql SECURITY DEFINER
    SET search_path TO 'pg_catalog'
    AS $$
BEGIN
    PERFORM 1 FROM public.mov_sorteio WHERE sorteio_id = ANY (ids) ORDER BY sorteio_id FOR SHARE;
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
    ativo character(1) DEFAULT 'S'::bpchar,
    instantaneo_hora_inicial time without time zone,
    instantaneo_hora_final time without time zone,
    CONSTRAINT cad_area_janela_instantaneo CHECK ((((instantaneo_hora_inicial IS NULL) = (instantaneo_hora_final IS NULL)) AND ((instantaneo_hora_inicial IS NULL) OR (instantaneo_hora_inicial < instantaneo_hora_final))))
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
-- Name: cad_circular; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cad_circular (
    circular_id integer NOT NULL,
    titulo character varying(100) NOT NULL,
    mensagem character varying(1000) NOT NULL,
    area_id integer,
    inicio timestamp without time zone NOT NULL,
    fim timestamp without time zone,
    ativo character(1) DEFAULT 'S'::bpchar NOT NULL,
    usuario_id integer NOT NULL,
    criado_em timestamp without time zone NOT NULL,
    CONSTRAINT cad_circular_ativo_check CHECK ((ativo = ANY (ARRAY['S'::bpchar, 'N'::bpchar]))),
    CONSTRAINT ck_circular_vigencia CHECK (((fim IS NULL) OR (fim > inicio)))
);


--
-- Name: cad_circular_circular_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cad_circular_circular_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cad_circular_circular_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cad_circular_circular_id_seq OWNED BY public.cad_circular.circular_id;


--
-- Name: cad_coletor; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cad_coletor (
    coletor_id integer NOT NULL,
    area_id integer,
    nome character varying(100),
    usuario_id bigint,
    acesso_web character(1),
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
    calculo_id integer DEFAULT 1 NOT NULL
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
    valor_minimo_premio numeric(15,2),
    valor_minimo_aposta numeric(15,2),
    CONSTRAINT ck_cad_modalidade_qtd_dezenas_grade CHECK (((qtd_dezenas_grade >= 1) AND (qtd_dezenas_grade <= 99))),
    CONSTRAINT ck_modalidade_qtd_max_palpites CHECK (((qtd_max_palpites IS NULL) OR (qtd_max_palpites >= 1))),
    CONSTRAINT ck_modalidade_qtd_premios CHECK (((qtd_premios >= 1) AND (qtd_premios <= 10))),
    CONSTRAINT ck_modalidade_valor_minimo CHECK ((((valor_minimo_premio IS NULL) OR (valor_minimo_premio > (0)::numeric)) AND ((valor_minimo_aposta IS NULL) OR (valor_minimo_aposta > (0)::numeric))))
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
    reimprimir_qtde smallint DEFAULT 0,
    coleta_data_inicio date,
    coleta_saldo_inicial numeric(15,2),
    telefone character varying(11),
    CONSTRAINT cad_vendedor_coleta_saldo_inicial_check CHECK (((coleta_saldo_inicial IS NULL) OR (coleta_data_inicio IS NOT NULL)))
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
-- Name: cfg_meio_pagamento_bloqueio; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cfg_meio_pagamento_bloqueio (
    bloqueio_id integer NOT NULL,
    meio character varying(10) NOT NULL,
    area_id integer,
    vendedor_id integer,
    CONSTRAINT cfg_meio_pagamento_bloqueio_meio_check CHECK (((meio)::text = ANY (ARRAY['DINHEIRO'::text, 'PIX'::text]))),
    CONSTRAINT ck_meio_pagamento_um_nivel CHECK (((area_id IS NULL) OR (vendedor_id IS NULL)))
);


--
-- Name: cfg_meio_pagamento_bloqueio_bloqueio_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cfg_meio_pagamento_bloqueio_bloqueio_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cfg_meio_pagamento_bloqueio_bloqueio_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cfg_meio_pagamento_bloqueio_bloqueio_id_seq OWNED BY public.cfg_meio_pagamento_bloqueio.bloqueio_id;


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
    ativo_milharpremiada character(1) DEFAULT 'N'::bpchar NOT NULL,
    valor_milharpremiada numeric(15,2),
    ativo_premio_guia character(1) DEFAULT 'N'::bpchar NOT NULL,
    ativo_lotinha character(1) DEFAULT 'N'::bpchar NOT NULL,
    ativo_trevo character(1) DEFAULT 'N'::bpchar NOT NULL,
    coleta_data_inicio date,
    app_versao_minima integer,
    app_versao_atual integer,
    app_url_apk character varying(255),
    dias_prazo_premio integer DEFAULT 6 NOT NULL,
    modo_resultado_instantaneo character(1) DEFAULT 'N'::bpchar NOT NULL,
    CONSTRAINT ck_cfg_parametros_modo_resultado_instantaneo CHECK ((modo_resultado_instantaneo = ANY (ARRAY['N'::bpchar, 'C'::bpchar, 'A'::bpchar])))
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
-- Name: mov_circular_leitura; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.mov_circular_leitura (
    circular_id integer NOT NULL,
    usuario_id integer NOT NULL,
    lido_em timestamp without time zone NOT NULL
);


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
    chave_idempotencia character varying(64),
    meio_pagamento character varying(10) DEFAULT 'DINHEIRO'::character varying NOT NULL,
    CONSTRAINT ck_mov_jb_meio_pagamento CHECK (((meio_pagamento)::text = ANY (ARRAY['DINHEIRO'::text, 'PIX'::text])))
);


--
-- Name: mov_jb_descarte; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.mov_jb_descarte (
    vendedor_id integer NOT NULL,
    chave_idempotencia character varying(64) NOT NULL,
    descartado_em timestamp without time zone DEFAULT now() NOT NULL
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
    pagamento_chave character varying(64),
    rateado boolean,
    valor_digitado numeric(20,10),
    rateio_grupo integer,
    rateio_extracoes integer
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
-- Name: mov_pix_cobranca; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.mov_pix_cobranca (
    cobranca_id integer NOT NULL,
    order_nsu character varying(64) NOT NULL,
    vendedor_id integer NOT NULL,
    usuario_id integer NOT NULL,
    chave_idempotencia character varying(64) NOT NULL,
    pedido jsonb NOT NULL,
    valor numeric(15,2) NOT NULL,
    status character varying(12) DEFAULT 'PENDENTE'::character varying NOT NULL,
    url text,
    criado_em timestamp without time zone NOT NULL,
    expira_em timestamp without time zone NOT NULL,
    transaction_nsu character varying(100),
    slug character varying(100),
    capture_method character varying(30),
    valor_pago numeric(15,2),
    pago_em timestamp without time zone,
    jb_id integer,
    motivo character varying(300),
    estornado_em timestamp without time zone,
    estornado_usuario_id integer,
    CONSTRAINT mov_pix_cobranca_status_check CHECK (((status)::text = ANY (ARRAY['PENDENTE'::text, 'CONFIRMANDO'::text, 'PAGA'::text, 'CANCELADA'::text, 'ESTORNAR'::text, 'ESTORNADA'::text]))),
    CONSTRAINT mov_pix_cobranca_valor_check CHECK ((valor >= (1)::numeric))
);


--
-- Name: mov_pix_cobranca_cobranca_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.mov_pix_cobranca_cobranca_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: mov_pix_cobranca_cobranca_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.mov_pix_cobranca_cobranca_id_seq OWNED BY public.mov_pix_cobranca.cobranca_id;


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
    cad_extracao.filtro_banca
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
-- Name: aposta_premio; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.aposta_premio (
    jb_sorteio_id integer NOT NULL,
    usuario_id integer NOT NULL,
    lancamento_id bigint NOT NULL,
    premio_centavos bigint NOT NULL,
    falta_centavos bigint DEFAULT 0 NOT NULL,
    versao integer DEFAULT 0 NOT NULL,
    CONSTRAINT aposta_premio_falta_centavos_check CHECK ((falta_centavos >= 0)),
    CONSTRAINT aposta_premio_premio_centavos_check CHECK ((premio_centavos >= 0))
);


--
-- Name: aposta_usuario; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.aposta_usuario (
    jb_id integer NOT NULL,
    usuario_id integer NOT NULL,
    chave character varying(64) NOT NULL,
    pedido character(64) NOT NULL,
    lancamento_id bigint NOT NULL,
    criado_em timestamp with time zone DEFAULT now() NOT NULL,
    avisado_em timestamp with time zone
);


--
-- Name: auditoria; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.auditoria (
    auditoria_id bigint NOT NULL,
    usuario_id integer,
    evento character varying(40) NOT NULL,
    detalhe character varying(200),
    endereco character varying(45),
    criado_em timestamp with time zone DEFAULT now() NOT NULL
);


--
-- Name: auditoria_auditoria_id_seq; Type: SEQUENCE; Schema: site; Owner: -
--

ALTER TABLE site.auditoria ALTER COLUMN auditoria_id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME site.auditoria_auditoria_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);


--
-- Name: carteira; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.carteira (
    usuario_id integer NOT NULL,
    disponivel_centavos bigint DEFAULT 0 NOT NULL,
    reservado_centavos bigint DEFAULT 0 NOT NULL,
    CONSTRAINT carteira_disponivel_centavos_check CHECK ((disponivel_centavos >= 0)),
    CONSTRAINT carteira_reservado_centavos_check CHECK ((reservado_centavos >= 0))
);


--
-- Name: carteira_lancamento; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.carteira_lancamento (
    lancamento_id bigint NOT NULL,
    usuario_id integer NOT NULL,
    tipo character varying(10) NOT NULL,
    valor_centavos bigint NOT NULL,
    chave character varying(80) NOT NULL,
    estorna_id bigint,
    criado_em timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT carteira_lancamento_tipo_check CHECK (((tipo)::text = ANY ((ARRAY['deposito'::character varying, 'saque'::character varying, 'aposta'::character varying, 'premio'::character varying, 'estorno'::character varying])::text[]))),
    CONSTRAINT carteira_lancamento_valor_centavos_check CHECK ((valor_centavos <> 0)),
    CONSTRAINT ck_site_lancamento_estorno CHECK ((((tipo)::text = 'estorno'::text) = (estorna_id IS NOT NULL))),
    CONSTRAINT ck_site_lancamento_sinal CHECK ((((tipo)::text = 'estorno'::text) OR ((valor_centavos > 0) = ((tipo)::text = ANY ((ARRAY['deposito'::character varying, 'premio'::character varying])::text[])))))
);


--
-- Name: carteira_lancamento_lancamento_id_seq; Type: SEQUENCE; Schema: site; Owner: -
--

ALTER TABLE site.carteira_lancamento ALTER COLUMN lancamento_id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME site.carteira_lancamento_lancamento_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);


--
-- Name: codigo_email; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.codigo_email (
    usuario_id integer NOT NULL,
    finalidade character varying(10) NOT NULL,
    hash character(64) NOT NULL,
    tentativas smallint DEFAULT 0 NOT NULL,
    criado_em timestamp with time zone DEFAULT now() NOT NULL,
    expira_em timestamp with time zone NOT NULL,
    CONSTRAINT codigo_email_finalidade_check CHECK (((finalidade)::text = ANY ((ARRAY['confirmar'::character varying, 'senha'::character varying])::text[])))
);


--
-- Name: deposito; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.deposito (
    deposito_id bigint NOT NULL,
    usuario_id integer NOT NULL,
    chave character varying(64) NOT NULL,
    order_nsu character varying(64) NOT NULL,
    valor_centavos bigint NOT NULL,
    url text,
    criado_em timestamp with time zone DEFAULT now() NOT NULL,
    expira_em timestamp with time zone NOT NULL,
    pago_em timestamp with time zone,
    CONSTRAINT deposito_valor_centavos_check CHECK ((valor_centavos >= 100))
);


--
-- Name: deposito_deposito_id_seq; Type: SEQUENCE; Schema: site; Owner: -
--

ALTER TABLE site.deposito ALTER COLUMN deposito_id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME site.deposito_deposito_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);


--
-- Name: deposito_pagamento; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.deposito_pagamento (
    pagamento_id bigint NOT NULL,
    deposito_id bigint NOT NULL,
    transaction_nsu character varying(100) NOT NULL,
    slug character varying(100) NOT NULL,
    situacao character varying(10) DEFAULT 'conferir'::character varying NOT NULL,
    metodo character varying(30),
    pago_centavos bigint,
    lancamento_id bigint,
    retido_centavos bigint DEFAULT 0 NOT NULL,
    motivo character varying(300),
    avisado_em timestamp with time zone DEFAULT now() NOT NULL,
    estornado_em timestamp with time zone,
    operador_id integer,
    CONSTRAINT deposito_pagamento_retido_centavos_check CHECK ((retido_centavos >= 0)),
    CONSTRAINT deposito_pagamento_situacao_check CHECK (((situacao)::text = ANY ((ARRAY['conferir'::character varying, 'creditado'::character varying, 'estornar'::character varying, 'estornado'::character varying])::text[])))
);


--
-- Name: deposito_pagamento_pagamento_id_seq; Type: SEQUENCE; Schema: site; Owner: -
--

ALTER TABLE site.deposito_pagamento ALTER COLUMN pagamento_id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME site.deposito_pagamento_pagamento_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);


--
-- Name: mov_jb; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.mov_jb (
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
    chave_idempotencia character varying(64),
    meio_pagamento character varying(10) DEFAULT 'DINHEIRO'::character varying NOT NULL,
    CONSTRAINT ck_mov_jb_meio_pagamento CHECK (((meio_pagamento)::text = ANY (ARRAY['DINHEIRO'::text, 'PIX'::text])))
);


--
-- Name: mov_jb_jb_id_seq; Type: SEQUENCE; Schema: site; Owner: -
--

CREATE SEQUENCE site.mov_jb_jb_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: mov_jb_jb_id_seq; Type: SEQUENCE OWNED BY; Schema: site; Owner: -
--

ALTER SEQUENCE site.mov_jb_jb_id_seq OWNED BY site.mov_jb.jb_id;


--
-- Name: mov_jb_sort_palpite; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.mov_jb_sort_palpite (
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
-- Name: mov_jb_sort_palpite_jb_palpites_id_seq; Type: SEQUENCE; Schema: site; Owner: -
--

CREATE SEQUENCE site.mov_jb_sort_palpite_jb_palpites_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: mov_jb_sort_palpite_jb_palpites_id_seq; Type: SEQUENCE OWNED BY; Schema: site; Owner: -
--

ALTER SEQUENCE site.mov_jb_sort_palpite_jb_palpites_id_seq OWNED BY site.mov_jb_sort_palpite.jb_palpites_id;


--
-- Name: mov_jb_sorteio; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.mov_jb_sorteio (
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
    pagamento_chave character varying(64),
    rateado boolean,
    valor_digitado numeric(20,10),
    rateio_grupo integer,
    rateio_extracoes integer
);


--
-- Name: mov_jb_sorteio_jb_sorteio_id_seq; Type: SEQUENCE; Schema: site; Owner: -
--

CREATE SEQUENCE site.mov_jb_sorteio_jb_sorteio_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: mov_jb_sorteio_jb_sorteio_id_seq; Type: SEQUENCE OWNED BY; Schema: site; Owner: -
--

ALTER SEQUENCE site.mov_jb_sorteio_jb_sorteio_id_seq OWNED BY site.mov_jb_sorteio.jb_sorteio_id;


--
-- Name: mov_sorteio; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.mov_sorteio (
    sorteio_id integer NOT NULL,
    extracao_id integer NOT NULL,
    sorteio_numero integer NOT NULL,
    data_sorteio date,
    hora_sorteio time without time zone,
    situacao character(1) DEFAULT 'A'::bpchar,
    numeros_sorteados character varying(200)
);


--
-- Name: notificacao; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.notificacao (
    notificacao_id bigint NOT NULL,
    usuario_id integer NOT NULL,
    tipo character varying(10) NOT NULL,
    titulo character varying(80) NOT NULL,
    texto character varying(200) NOT NULL,
    destino character varying(200) NOT NULL,
    criado_em timestamp with time zone DEFAULT now() NOT NULL,
    lida_em timestamp with time zone,
    CONSTRAINT notificacao_destino_check CHECK (((destino)::text ~ '^/([^/\\]|$)'::text)),
    CONSTRAINT notificacao_tipo_check CHECK (((tipo)::text = ANY ((ARRAY['resultado'::character varying, 'brinde'::character varying, 'seguranca'::character varying])::text[])))
);


--
-- Name: notificacao_notificacao_id_seq; Type: SEQUENCE; Schema: site; Owner: -
--

ALTER TABLE site.notificacao ALTER COLUMN notificacao_id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME site.notificacao_notificacao_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);


--
-- Name: parametro; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.parametro (
    chave character varying(60) NOT NULL,
    valor text NOT NULL,
    atualizado_em timestamp with time zone DEFAULT now() NOT NULL
);


--
-- Name: pausa_excluida; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.pausa_excluida (
    email_hash character(64) NOT NULL,
    pausado_ate timestamp with time zone NOT NULL
);


--
-- Name: push_inscricao; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.push_inscricao (
    inscricao_id bigint NOT NULL,
    usuario_id integer NOT NULL,
    familia uuid NOT NULL,
    endpoint character varying(1000) NOT NULL,
    p256dh character varying(100) NOT NULL,
    auth character varying(30) NOT NULL,
    resultado boolean DEFAULT false NOT NULL,
    brinde boolean DEFAULT false NOT NULL,
    seguranca boolean DEFAULT false NOT NULL,
    criado_em timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT ck_site_push_inscricao_tipo CHECK ((resultado OR brinde OR seguranca))
);


--
-- Name: push_inscricao_inscricao_id_seq; Type: SEQUENCE; Schema: site; Owner: -
--

ALTER TABLE site.push_inscricao ALTER COLUMN inscricao_id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME site.push_inscricao_inscricao_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);


--
-- Name: saque; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.saque (
    saque_id bigint NOT NULL,
    usuario_id integer NOT NULL,
    chave character varying(64) NOT NULL,
    valor_centavos bigint NOT NULL,
    tipo_chave character varying(10) NOT NULL,
    chave_pix character varying(254),
    situacao character varying(10) DEFAULT 'solicitado'::character varying NOT NULL,
    criado_em timestamp with time zone DEFAULT now() NOT NULL,
    decidido_em timestamp with time zone,
    operador_id integer,
    comprovante character varying(100),
    motivo character varying(300),
    CONSTRAINT ck_site_saque_comprovante CHECK ((((situacao)::text <> ALL ((ARRAY['pago'::character varying, 'devolvido'::character varying])::text[])) OR (comprovante IS NOT NULL))),
    CONSTRAINT saque_situacao_check CHECK (((situacao)::text = ANY ((ARRAY['solicitado'::character varying, 'pagando'::character varying, 'pago'::character varying, 'recusado'::character varying, 'devolvido'::character varying])::text[]))),
    CONSTRAINT saque_tipo_chave_check CHECK (((tipo_chave)::text = ANY ((ARRAY['cpf'::character varying, 'email'::character varying, 'telefone'::character varying])::text[]))),
    CONSTRAINT saque_valor_centavos_check CHECK ((valor_centavos > 0))
);


--
-- Name: saque_saque_id_seq; Type: SEQUENCE; Schema: site; Owner: -
--

ALTER TABLE site.saque ALTER COLUMN saque_id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME site.saque_saque_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);


--
-- Name: tentativa; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.tentativa (
    chave character(64) NOT NULL,
    contagem integer NOT NULL,
    expira_em timestamp with time zone NOT NULL
);


--
-- Name: token; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.token (
    token_id bigint NOT NULL,
    usuario_id integer NOT NULL,
    familia uuid NOT NULL,
    hash character(64) NOT NULL,
    aparelho character varying(200),
    criado_em timestamp with time zone DEFAULT now() NOT NULL,
    expira_em timestamp with time zone NOT NULL,
    trocado_em timestamp with time zone,
    revogado_em timestamp with time zone
);


--
-- Name: token_token_id_seq; Type: SEQUENCE; Schema: site; Owner: -
--

ALTER TABLE site.token ALTER COLUMN token_id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME site.token_token_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);


--
-- Name: transacao_estornada; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.transacao_estornada (
    transaction_nsu character varying(100) NOT NULL,
    informado_em timestamp with time zone DEFAULT now() NOT NULL
);


--
-- Name: usuario; Type: TABLE; Schema: site; Owner: -
--

CREATE TABLE site.usuario (
    usuario_id integer NOT NULL,
    login character varying(20) NOT NULL,
    email character varying(254) NOT NULL,
    nome character varying(100) NOT NULL,
    telefone character varying(11),
    nascimento date,
    senha_hash character varying(255) NOT NULL,
    aceite_em timestamp with time zone NOT NULL,
    criado_em timestamp with time zone DEFAULT now() NOT NULL,
    confirmado_em timestamp with time zone,
    pausado_ate timestamp with time zone,
    bloqueado_em timestamp with time zone,
    excluido_em timestamp with time zone,
    cpf character(11),
    verificacao character varying(10) DEFAULT 'pendente'::character varying NOT NULL,
    verificacao_referencia character varying(100),
    verificado_em timestamp with time zone,
    CONSTRAINT ck_site_usuario_nascimento CHECK (((nascimento IS NOT NULL) OR (excluido_em IS NOT NULL))),
    CONSTRAINT ck_site_usuario_verificacao CHECK (((verificacao)::text = ANY ((ARRAY['pendente'::character varying, 'aprovada'::character varying, 'recusada'::character varying])::text[])))
);


--
-- Name: usuario_usuario_id_seq; Type: SEQUENCE; Schema: site; Owner: -
--

ALTER TABLE site.usuario ALTER COLUMN usuario_id ADD GENERATED ALWAYS AS IDENTITY (
    SEQUENCE NAME site.usuario_usuario_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);


--
-- Name: cad_area area_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_area ALTER COLUMN area_id SET DEFAULT nextval('public.cad_area_area_id_seq'::regclass);


--
-- Name: cad_circular circular_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_circular ALTER COLUMN circular_id SET DEFAULT nextval('public.cad_circular_circular_id_seq'::regclass);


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
-- Name: cfg_meio_pagamento_bloqueio bloqueio_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_meio_pagamento_bloqueio ALTER COLUMN bloqueio_id SET DEFAULT nextval('public.cfg_meio_pagamento_bloqueio_bloqueio_id_seq'::regclass);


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
-- Name: mov_pix_cobranca cobranca_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_pix_cobranca ALTER COLUMN cobranca_id SET DEFAULT nextval('public.mov_pix_cobranca_cobranca_id_seq'::regclass);


--
-- Name: mov_sorteio sorteio_id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_sorteio ALTER COLUMN sorteio_id SET DEFAULT nextval('public.mov_sorteio_sorteio_id_seq'::regclass);


--
-- Name: mov_jb jb_id; Type: DEFAULT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.mov_jb ALTER COLUMN jb_id SET DEFAULT nextval('site.mov_jb_jb_id_seq'::regclass);


--
-- Name: mov_jb_sort_palpite jb_palpites_id; Type: DEFAULT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.mov_jb_sort_palpite ALTER COLUMN jb_palpites_id SET DEFAULT nextval('site.mov_jb_sort_palpite_jb_palpites_id_seq'::regclass);


--
-- Name: mov_jb_sorteio jb_sorteio_id; Type: DEFAULT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.mov_jb_sorteio ALTER COLUMN jb_sorteio_id SET DEFAULT nextval('site.mov_jb_sorteio_jb_sorteio_id_seq'::regclass);


--
-- Name: cad_circular cad_circular_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_circular
    ADD CONSTRAINT cad_circular_pkey PRIMARY KEY (circular_id);


--
-- Name: cad_pessoas cad_pessoas_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_pessoas
    ADD CONSTRAINT cad_pessoas_pkey PRIMARY KEY (pessoa_id);


--
-- Name: cfg_meio_pagamento_bloqueio cfg_meio_pagamento_bloqueio_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_meio_pagamento_bloqueio
    ADD CONSTRAINT cfg_meio_pagamento_bloqueio_pkey PRIMARY KEY (bloqueio_id);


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
-- Name: mov_circular_leitura mov_circular_leitura_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_circular_leitura
    ADD CONSTRAINT mov_circular_leitura_pkey PRIMARY KEY (circular_id, usuario_id);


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
-- Name: mov_jb_descarte mov_jb_descarte_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_jb_descarte
    ADD CONSTRAINT mov_jb_descarte_pkey PRIMARY KEY (vendedor_id, chave_idempotencia);


--
-- Name: mov_pix_cobranca mov_pix_cobranca_order_nsu_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_pix_cobranca
    ADD CONSTRAINT mov_pix_cobranca_order_nsu_key UNIQUE (order_nsu);


--
-- Name: mov_pix_cobranca mov_pix_cobranca_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_pix_cobranca
    ADD CONSTRAINT mov_pix_cobranca_pkey PRIMARY KEY (cobranca_id);


--
-- Name: cad_area pk_area; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_area
    ADD CONSTRAINT pk_area PRIMARY KEY (area_id);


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
-- Name: mov_pix_cobranca uq_pix_cobranca_chave; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_pix_cobranca
    ADD CONSTRAINT uq_pix_cobranca_chave UNIQUE (vendedor_id, chave_idempotencia);


--
-- Name: aposta_premio aposta_premio_lancamento_id_key; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.aposta_premio
    ADD CONSTRAINT aposta_premio_lancamento_id_key UNIQUE (lancamento_id);


--
-- Name: aposta_premio aposta_premio_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.aposta_premio
    ADD CONSTRAINT aposta_premio_pkey PRIMARY KEY (jb_sorteio_id);


--
-- Name: aposta_usuario aposta_usuario_lancamento_id_key; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.aposta_usuario
    ADD CONSTRAINT aposta_usuario_lancamento_id_key UNIQUE (lancamento_id);


--
-- Name: aposta_usuario aposta_usuario_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.aposta_usuario
    ADD CONSTRAINT aposta_usuario_pkey PRIMARY KEY (jb_id);


--
-- Name: auditoria auditoria_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.auditoria
    ADD CONSTRAINT auditoria_pkey PRIMARY KEY (auditoria_id);


--
-- Name: carteira_lancamento carteira_lancamento_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.carteira_lancamento
    ADD CONSTRAINT carteira_lancamento_pkey PRIMARY KEY (lancamento_id);


--
-- Name: carteira carteira_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.carteira
    ADD CONSTRAINT carteira_pkey PRIMARY KEY (usuario_id);


--
-- Name: codigo_email codigo_email_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.codigo_email
    ADD CONSTRAINT codigo_email_pkey PRIMARY KEY (usuario_id, finalidade);


--
-- Name: deposito deposito_order_nsu_key; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.deposito
    ADD CONSTRAINT deposito_order_nsu_key UNIQUE (order_nsu);


--
-- Name: deposito_pagamento deposito_pagamento_lancamento_id_key; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.deposito_pagamento
    ADD CONSTRAINT deposito_pagamento_lancamento_id_key UNIQUE (lancamento_id);


--
-- Name: deposito_pagamento deposito_pagamento_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.deposito_pagamento
    ADD CONSTRAINT deposito_pagamento_pkey PRIMARY KEY (pagamento_id);


--
-- Name: deposito deposito_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.deposito
    ADD CONSTRAINT deposito_pkey PRIMARY KEY (deposito_id);


--
-- Name: mov_jb mov_jb_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.mov_jb
    ADD CONSTRAINT mov_jb_pkey PRIMARY KEY (jb_id);


--
-- Name: mov_jb_sort_palpite mov_jb_sort_palpite_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.mov_jb_sort_palpite
    ADD CONSTRAINT mov_jb_sort_palpite_pkey PRIMARY KEY (jb_palpites_id);


--
-- Name: mov_jb_sorteio mov_jb_sorteio_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.mov_jb_sorteio
    ADD CONSTRAINT mov_jb_sorteio_pkey PRIMARY KEY (jb_sorteio_id);


--
-- Name: mov_sorteio mov_sorteio_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.mov_sorteio
    ADD CONSTRAINT mov_sorteio_pkey PRIMARY KEY (sorteio_id);


--
-- Name: notificacao notificacao_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.notificacao
    ADD CONSTRAINT notificacao_pkey PRIMARY KEY (notificacao_id);


--
-- Name: parametro parametro_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.parametro
    ADD CONSTRAINT parametro_pkey PRIMARY KEY (chave);


--
-- Name: pausa_excluida pausa_excluida_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.pausa_excluida
    ADD CONSTRAINT pausa_excluida_pkey PRIMARY KEY (email_hash, pausado_ate);


--
-- Name: push_inscricao push_inscricao_endpoint_key; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.push_inscricao
    ADD CONSTRAINT push_inscricao_endpoint_key UNIQUE (endpoint);


--
-- Name: push_inscricao push_inscricao_familia_key; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.push_inscricao
    ADD CONSTRAINT push_inscricao_familia_key UNIQUE (familia);


--
-- Name: push_inscricao push_inscricao_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.push_inscricao
    ADD CONSTRAINT push_inscricao_pkey PRIMARY KEY (inscricao_id);


--
-- Name: saque saque_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.saque
    ADD CONSTRAINT saque_pkey PRIMARY KEY (saque_id);


--
-- Name: tentativa tentativa_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.tentativa
    ADD CONSTRAINT tentativa_pkey PRIMARY KEY (chave);


--
-- Name: token token_hash_key; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.token
    ADD CONSTRAINT token_hash_key UNIQUE (hash);


--
-- Name: token token_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.token
    ADD CONSTRAINT token_pkey PRIMARY KEY (token_id);


--
-- Name: transacao_estornada transacao_estornada_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.transacao_estornada
    ADD CONSTRAINT transacao_estornada_pkey PRIMARY KEY (transaction_nsu);


--
-- Name: aposta_usuario uq_site_aposta_chave; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.aposta_usuario
    ADD CONSTRAINT uq_site_aposta_chave UNIQUE (usuario_id, chave);


--
-- Name: deposito uq_site_deposito_chave; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.deposito
    ADD CONSTRAINT uq_site_deposito_chave UNIQUE (usuario_id, chave);


--
-- Name: carteira_lancamento uq_site_lancamento_chave; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.carteira_lancamento
    ADD CONSTRAINT uq_site_lancamento_chave UNIQUE (usuario_id, chave);


--
-- Name: deposito_pagamento uq_site_pagamento_aviso; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.deposito_pagamento
    ADD CONSTRAINT uq_site_pagamento_aviso UNIQUE (deposito_id, transaction_nsu);


--
-- Name: saque uq_site_saque_chave; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.saque
    ADD CONSTRAINT uq_site_saque_chave UNIQUE (usuario_id, chave);


--
-- Name: usuario usuario_pkey; Type: CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.usuario
    ADD CONSTRAINT usuario_pkey PRIMARY KEY (usuario_id);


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
-- Name: idx_mov_jb_sorteio_pagador; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_mov_jb_sorteio_pagador ON public.mov_jb_sorteio USING btree (pago_usuario_id, pago_em) WHERE (sorteado_pago = 'S'::bpchar);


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
-- Name: idx_pix_cobranca_jb; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_pix_cobranca_jb ON public.mov_pix_cobranca USING btree (jb_id);


--
-- Name: idx_pix_cobranca_status; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX idx_pix_cobranca_status ON public.mov_pix_cobranca USING btree (status, criado_em);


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
-- Name: uq_area_limite; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX uq_area_limite ON public.cfg_area_limite USING btree (area_id, modalidade_id);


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
-- Name: uq_meio_pagamento_bloqueio; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX uq_meio_pagamento_bloqueio ON public.cfg_meio_pagamento_bloqueio USING btree (meio, COALESCE(area_id, 0), COALESCE(vendedor_id, 0));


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
-- Name: uq_system_users_login; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX uq_system_users_login ON public.system_users USING btree (lower((login)::text));


--
-- Name: uq_vendedor_mod_comissao; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX uq_vendedor_mod_comissao ON public.cfg_vendedor_mod_comissao USING btree (COALESCE(area_id, 0), COALESCE(modalidade_id, 0), COALESCE(vendedor_id, 0));


--
-- Name: idx_site_aposta_sem_aviso; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX idx_site_aposta_sem_aviso ON site.aposta_usuario USING btree (jb_id) WHERE (avisado_em IS NULL);


--
-- Name: idx_site_aposta_usuario; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX idx_site_aposta_usuario ON site.aposta_usuario USING btree (usuario_id, jb_id);


--
-- Name: idx_site_auditoria_usuario; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX idx_site_auditoria_usuario ON site.auditoria USING btree (usuario_id, criado_em);


--
-- Name: idx_site_deposito_usuario; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX idx_site_deposito_usuario ON site.deposito USING btree (usuario_id, criado_em);


--
-- Name: idx_site_lancamento_estorna; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX idx_site_lancamento_estorna ON site.carteira_lancamento USING btree (estorna_id) WHERE (estorna_id IS NOT NULL);


--
-- Name: idx_site_lancamento_extrato; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX idx_site_lancamento_extrato ON site.carteira_lancamento USING btree (usuario_id, criado_em);


--
-- Name: idx_site_notificacao_usuario; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX idx_site_notificacao_usuario ON site.notificacao USING btree (usuario_id, notificacao_id);


--
-- Name: idx_site_pagamento_situacao; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX idx_site_pagamento_situacao ON site.deposito_pagamento USING btree (situacao, pagamento_id);


--
-- Name: idx_site_premio_falta; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX idx_site_premio_falta ON site.aposta_premio USING btree (usuario_id) WHERE (falta_centavos > 0);


--
-- Name: idx_site_push_inscricao_usuario; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX idx_site_push_inscricao_usuario ON site.push_inscricao USING btree (usuario_id);


--
-- Name: idx_site_saque_situacao; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX idx_site_saque_situacao ON site.saque USING btree (situacao, saque_id);


--
-- Name: idx_site_saque_usuario; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX idx_site_saque_usuario ON site.saque USING btree (usuario_id, criado_em);


--
-- Name: idx_site_token_familia; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX idx_site_token_familia ON site.token USING btree (familia);


--
-- Name: idx_site_token_usuario; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX idx_site_token_usuario ON site.token USING btree (usuario_id);


--
-- Name: mov_jb_sort_palpite_jb_id_idx; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX mov_jb_sort_palpite_jb_id_idx ON site.mov_jb_sort_palpite USING btree (jb_id);


--
-- Name: mov_jb_sort_palpite_jb_sorteio_id_idx; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX mov_jb_sort_palpite_jb_sorteio_id_idx ON site.mov_jb_sort_palpite USING btree (jb_sorteio_id);


--
-- Name: mov_jb_sort_palpite_modalidade_id_idx; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX mov_jb_sort_palpite_modalidade_id_idx ON site.mov_jb_sort_palpite USING btree (modalidade_id);


--
-- Name: mov_jb_sort_palpite_palpite_idx; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX mov_jb_sort_palpite_palpite_idx ON site.mov_jb_sort_palpite USING btree (palpite);


--
-- Name: mov_jb_sort_palpite_sorteio_id_idx; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX mov_jb_sort_palpite_sorteio_id_idx ON site.mov_jb_sort_palpite USING btree (sorteio_id);


--
-- Name: mov_jb_sorteio_jb_id_idx; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX mov_jb_sorteio_jb_id_idx ON site.mov_jb_sorteio USING btree (jb_id);


--
-- Name: mov_jb_sorteio_jb_id_pagamento_chave_idx; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX mov_jb_sorteio_jb_id_pagamento_chave_idx ON site.mov_jb_sorteio USING btree (jb_id, pagamento_chave) WHERE (pagamento_chave IS NOT NULL);


--
-- Name: mov_jb_sorteio_modalidade_id_idx; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX mov_jb_sorteio_modalidade_id_idx ON site.mov_jb_sorteio USING btree (modalidade_id);


--
-- Name: mov_jb_sorteio_pago_usuario_id_pago_em_idx; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX mov_jb_sorteio_pago_usuario_id_pago_em_idx ON site.mov_jb_sorteio USING btree (pago_usuario_id, pago_em) WHERE (sorteado_pago = 'S'::bpchar);


--
-- Name: mov_jb_sorteio_palpites_idx; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX mov_jb_sorteio_palpites_idx ON site.mov_jb_sorteio USING btree (palpites);


--
-- Name: mov_jb_sorteio_sorteio_id_idx; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX mov_jb_sorteio_sorteio_id_idx ON site.mov_jb_sorteio USING btree (sorteio_id);


--
-- Name: mov_jb_vendedor_id_chave_idempotencia_idx; Type: INDEX; Schema: site; Owner: -
--

CREATE UNIQUE INDEX mov_jb_vendedor_id_chave_idempotencia_idx ON site.mov_jb USING btree (vendedor_id, chave_idempotencia) WHERE (chave_idempotencia IS NOT NULL);


--
-- Name: mov_jb_vendedor_id_data_hora_idx; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX mov_jb_vendedor_id_data_hora_idx ON site.mov_jb USING btree (vendedor_id, data_hora);


--
-- Name: mov_jb_vendedor_id_string_autorizacao_idx; Type: INDEX; Schema: site; Owner: -
--

CREATE INDEX mov_jb_vendedor_id_string_autorizacao_idx ON site.mov_jb USING btree (vendedor_id, string_autorizacao);


--
-- Name: uq_site_pagamento_transacao; Type: INDEX; Schema: site; Owner: -
--

CREATE UNIQUE INDEX uq_site_pagamento_transacao ON site.deposito_pagamento USING btree (transaction_nsu) WHERE ((situacao)::text <> 'conferir'::text);


--
-- Name: uq_site_usuario_cpf; Type: INDEX; Schema: site; Owner: -
--

CREATE UNIQUE INDEX uq_site_usuario_cpf ON site.usuario USING btree (cpf) WHERE (cpf IS NOT NULL);


--
-- Name: uq_site_usuario_email; Type: INDEX; Schema: site; Owner: -
--

CREATE UNIQUE INDEX uq_site_usuario_email ON site.usuario USING btree (lower((email)::text));


--
-- Name: uq_site_usuario_login; Type: INDEX; Schema: site; Owner: -
--

CREATE UNIQUE INDEX uq_site_usuario_login ON site.usuario USING btree (lower((login)::text));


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
-- Name: mov_sorteio trg_mv_sorteio_numeros_sem_nulo; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER trg_mv_sorteio_numeros_sem_nulo BEFORE INSERT OR UPDATE ON public.mov_sorteio FOR EACH ROW EXECUTE FUNCTION public.func_trg_mv_sorteio_numeros_sem_nulo();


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
-- Name: mov_jb_sort_palpite trg_mv_jb_sorteio; Type: TRIGGER; Schema: site; Owner: -
--

CREATE TRIGGER trg_mv_jb_sorteio AFTER UPDATE ON site.mov_jb_sort_palpite FOR EACH ROW EXECUTE FUNCTION site.func_trg_mv_jb_sorteio_pagamento();


--
-- Name: mov_jb_sorteio trg_mv_jb_sorteio; Type: TRIGGER; Schema: site; Owner: -
--

CREATE TRIGGER trg_mv_jb_sorteio AFTER INSERT OR DELETE OR UPDATE ON site.mov_jb_sorteio FOR EACH ROW EXECUTE FUNCTION site.func_trg_mv_jb_sorteio_atualiza_palpites();


--
-- Name: mov_jb_sorteio trg_mv_jb_sorteio_previsao; Type: TRIGGER; Schema: site; Owner: -
--

CREATE TRIGGER trg_mv_jb_sorteio_previsao BEFORE INSERT ON site.mov_jb_sorteio FOR EACH ROW EXECUTE FUNCTION site.func_trg_mov_jb_sorteio_previsao();


--
-- Name: mov_sorteio trg_mv_sorteio_numeros_sem_nulo; Type: TRIGGER; Schema: site; Owner: -
--

CREATE TRIGGER trg_mv_sorteio_numeros_sem_nulo BEFORE INSERT OR UPDATE ON site.mov_sorteio FOR EACH ROW EXECUTE FUNCTION site.func_trg_mv_sorteio_numeros_sem_nulo();


--
-- Name: mov_sorteio trg_mv_sorteio_verifica_ganhadores; Type: TRIGGER; Schema: site; Owner: -
--

CREATE TRIGGER trg_mv_sorteio_verifica_ganhadores AFTER INSERT OR UPDATE ON site.mov_sorteio FOR EACH ROW EXECUTE FUNCTION site.func_trg_mv_sorteio_regular();


--
-- Name: mov_sorteio trg_mv_sorteio_verifica_ganhadores_lotinha; Type: TRIGGER; Schema: site; Owner: -
--

CREATE TRIGGER trg_mv_sorteio_verifica_ganhadores_lotinha AFTER INSERT OR UPDATE ON site.mov_sorteio FOR EACH ROW EXECUTE FUNCTION site.func_trg_mv_sorteio_lotinha();


--
-- Name: mov_sorteio trg_mv_sorteio_verifica_ganhadores_qui_sen; Type: TRIGGER; Schema: site; Owner: -
--

CREATE TRIGGER trg_mv_sorteio_verifica_ganhadores_qui_sen AFTER INSERT OR UPDATE ON site.mov_sorteio FOR EACH ROW EXECUTE FUNCTION site.func_trg_mv_sorteio_qui_sen();


--
-- Name: cad_circular cad_circular_area_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_circular
    ADD CONSTRAINT cad_circular_area_id_fkey FOREIGN KEY (area_id) REFERENCES public.cad_area(area_id);


--
-- Name: cad_extracao cad_extracao_fk; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cad_extracao
    ADD CONSTRAINT cad_extracao_fk FOREIGN KEY (calculo_id) REFERENCES public.int_calculo_sorteio(calculo_id);


--
-- Name: cfg_meio_pagamento_bloqueio cfg_meio_pagamento_bloqueio_area_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_meio_pagamento_bloqueio
    ADD CONSTRAINT cfg_meio_pagamento_bloqueio_area_id_fkey FOREIGN KEY (area_id) REFERENCES public.cad_area(area_id) ON DELETE CASCADE;


--
-- Name: cfg_meio_pagamento_bloqueio cfg_meio_pagamento_bloqueio_vendedor_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cfg_meio_pagamento_bloqueio
    ADD CONSTRAINT cfg_meio_pagamento_bloqueio_vendedor_id_fkey FOREIGN KEY (vendedor_id) REFERENCES public.cad_vendedor(vendedor_id) ON DELETE CASCADE;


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
-- Name: mov_caixa_lancamentos mov_caixa_lancamentos_coletor_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_caixa_lancamentos
    ADD CONSTRAINT mov_caixa_lancamentos_coletor_id_fkey FOREIGN KEY (coletor_id) REFERENCES public.cad_coletor(coletor_id) ON UPDATE CASCADE;


--
-- Name: mov_circular_leitura mov_circular_leitura_circular_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_circular_leitura
    ADD CONSTRAINT mov_circular_leitura_circular_id_fkey FOREIGN KEY (circular_id) REFERENCES public.cad_circular(circular_id);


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
-- Name: mov_pix_cobranca mov_pix_cobranca_vendedor_id_fkey; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.mov_pix_cobranca
    ADD CONSTRAINT mov_pix_cobranca_vendedor_id_fkey FOREIGN KEY (vendedor_id) REFERENCES public.cad_vendedor(vendedor_id);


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
-- Name: aposta_premio aposta_premio_jb_sorteio_id_fkey; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.aposta_premio
    ADD CONSTRAINT aposta_premio_jb_sorteio_id_fkey FOREIGN KEY (jb_sorteio_id) REFERENCES site.mov_jb_sorteio(jb_sorteio_id);


--
-- Name: aposta_premio aposta_premio_lancamento_id_fkey; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.aposta_premio
    ADD CONSTRAINT aposta_premio_lancamento_id_fkey FOREIGN KEY (lancamento_id) REFERENCES site.carteira_lancamento(lancamento_id);


--
-- Name: aposta_premio aposta_premio_usuario_id_fkey; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.aposta_premio
    ADD CONSTRAINT aposta_premio_usuario_id_fkey FOREIGN KEY (usuario_id) REFERENCES site.carteira(usuario_id);


--
-- Name: aposta_usuario aposta_usuario_jb_id_fkey; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.aposta_usuario
    ADD CONSTRAINT aposta_usuario_jb_id_fkey FOREIGN KEY (jb_id) REFERENCES site.mov_jb(jb_id);


--
-- Name: aposta_usuario aposta_usuario_lancamento_id_fkey; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.aposta_usuario
    ADD CONSTRAINT aposta_usuario_lancamento_id_fkey FOREIGN KEY (lancamento_id) REFERENCES site.carteira_lancamento(lancamento_id);


--
-- Name: aposta_usuario aposta_usuario_usuario_id_fkey; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.aposta_usuario
    ADD CONSTRAINT aposta_usuario_usuario_id_fkey FOREIGN KEY (usuario_id) REFERENCES site.usuario(usuario_id);


--
-- Name: carteira_lancamento carteira_lancamento_estorna_id_fkey; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.carteira_lancamento
    ADD CONSTRAINT carteira_lancamento_estorna_id_fkey FOREIGN KEY (estorna_id) REFERENCES site.carteira_lancamento(lancamento_id);


--
-- Name: carteira_lancamento carteira_lancamento_usuario_id_fkey; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.carteira_lancamento
    ADD CONSTRAINT carteira_lancamento_usuario_id_fkey FOREIGN KEY (usuario_id) REFERENCES site.carteira(usuario_id);


--
-- Name: carteira carteira_usuario_id_fkey; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.carteira
    ADD CONSTRAINT carteira_usuario_id_fkey FOREIGN KEY (usuario_id) REFERENCES site.usuario(usuario_id);


--
-- Name: codigo_email codigo_email_usuario_id_fkey; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.codigo_email
    ADD CONSTRAINT codigo_email_usuario_id_fkey FOREIGN KEY (usuario_id) REFERENCES site.usuario(usuario_id) ON DELETE CASCADE;


--
-- Name: deposito_pagamento deposito_pagamento_deposito_id_fkey; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.deposito_pagamento
    ADD CONSTRAINT deposito_pagamento_deposito_id_fkey FOREIGN KEY (deposito_id) REFERENCES site.deposito(deposito_id);


--
-- Name: deposito_pagamento deposito_pagamento_lancamento_id_fkey; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.deposito_pagamento
    ADD CONSTRAINT deposito_pagamento_lancamento_id_fkey FOREIGN KEY (lancamento_id) REFERENCES site.carteira_lancamento(lancamento_id);


--
-- Name: deposito deposito_usuario_id_fkey; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.deposito
    ADD CONSTRAINT deposito_usuario_id_fkey FOREIGN KEY (usuario_id) REFERENCES site.usuario(usuario_id);


--
-- Name: mov_jb_sort_palpite fk_site_mov_jb_sort_palpite_jb_id; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.mov_jb_sort_palpite
    ADD CONSTRAINT fk_site_mov_jb_sort_palpite_jb_id FOREIGN KEY (jb_id) REFERENCES site.mov_jb(jb_id) ON UPDATE CASCADE ON DELETE CASCADE;


--
-- Name: mov_jb_sort_palpite fk_site_mov_jb_sort_palpite_jb_sorteio_id; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.mov_jb_sort_palpite
    ADD CONSTRAINT fk_site_mov_jb_sort_palpite_jb_sorteio_id FOREIGN KEY (jb_sorteio_id) REFERENCES site.mov_jb_sorteio(jb_sorteio_id) ON UPDATE CASCADE ON DELETE CASCADE;


--
-- Name: mov_jb_sort_palpite fk_site_mov_jb_sort_palpite_sorteio_id; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.mov_jb_sort_palpite
    ADD CONSTRAINT fk_site_mov_jb_sort_palpite_sorteio_id FOREIGN KEY (sorteio_id) REFERENCES site.mov_sorteio(sorteio_id) ON UPDATE CASCADE;


--
-- Name: mov_jb_sorteio fk_site_mov_jb_sorteio_jb_id; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.mov_jb_sorteio
    ADD CONSTRAINT fk_site_mov_jb_sorteio_jb_id FOREIGN KEY (jb_id) REFERENCES site.mov_jb(jb_id) ON UPDATE CASCADE ON DELETE CASCADE;


--
-- Name: mov_jb_sorteio fk_site_mov_jb_sorteio_sorteio_id; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.mov_jb_sorteio
    ADD CONSTRAINT fk_site_mov_jb_sorteio_sorteio_id FOREIGN KEY (sorteio_id) REFERENCES site.mov_sorteio(sorteio_id) ON UPDATE CASCADE;


--
-- Name: notificacao notificacao_usuario_id_fkey; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.notificacao
    ADD CONSTRAINT notificacao_usuario_id_fkey FOREIGN KEY (usuario_id) REFERENCES site.usuario(usuario_id) ON DELETE CASCADE;


--
-- Name: push_inscricao push_inscricao_usuario_id_fkey; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.push_inscricao
    ADD CONSTRAINT push_inscricao_usuario_id_fkey FOREIGN KEY (usuario_id) REFERENCES site.usuario(usuario_id) ON DELETE CASCADE;


--
-- Name: saque saque_usuario_id_fkey; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.saque
    ADD CONSTRAINT saque_usuario_id_fkey FOREIGN KEY (usuario_id) REFERENCES site.usuario(usuario_id);


--
-- Name: token token_usuario_id_fkey; Type: FK CONSTRAINT; Schema: site; Owner: -
--

ALTER TABLE ONLY site.token
    ADD CONSTRAINT token_usuario_id_fkey FOREIGN KEY (usuario_id) REFERENCES site.usuario(usuario_id) ON DELETE CASCADE;


--
-- PostgreSQL database dump complete
--

\unrestrict zooloo

