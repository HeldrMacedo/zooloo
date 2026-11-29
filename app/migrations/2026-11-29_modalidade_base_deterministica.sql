-- Modalidade base determinística nos jogos compostos (MC, MCD, CD, MI, CI, MCI).
-- As duas funções escolhiam a cad_modalidade de Milhar (jogo 2), Centena (jogo 4) e Dezena
-- (jogo 8) com SELECT ... INTO sem ORDER BY: com mais de uma modalidade por jogo base, o
-- multiplicador, a cotação de área e o modalidade_id gravado em mov_jb_sort_palpite (que decide
-- qual cfg_palpite_cotado vale) ficavam indefinidos. Agora vale a de menor modalidade_id, a
-- mesma regra de ModalidadeRestService::listar (palpites_cotados por componente).
-- Com uma modalidade por jogo base (caso atual), o resultado não muda.
-- Corpo copiado de pg_get_functiondef em 2026-11-29; única mudança: ORDER BY ... LIMIT 1.
-- Idempotente (CREATE OR REPLACE). Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -f 2026-11-29_modalidade_base_deterministica.sql

CREATE OR REPLACE FUNCTION public.func_trg_mv_jb_sorteio_atualiza_palpites()
 RETURNS trigger
 LANGUAGE plpgsql
AS $function$ 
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

   if (jogo_abrev = 'MINST') then 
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
$function$;

CREATE OR REPLACE FUNCTION public.func_trg_mov_jb_sorteio_previsao()
 RETURNS trigger
 LANGUAGE plpgsql
AS $function$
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

 $function$;
