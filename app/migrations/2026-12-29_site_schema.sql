-- Gerado por scripts/gerar-schema-site.php a partir de docs/generated/schema.sql. Não editar à mão.

BEGIN;

CREATE SCHEMA IF NOT EXISTS site;

CREATE TABLE IF NOT EXISTS site.mov_sorteio (LIKE public.mov_sorteio INCLUDING DEFAULTS INCLUDING CONSTRAINTS INCLUDING INDEXES);

ALTER TABLE site.mov_sorteio ALTER COLUMN sorteio_id DROP DEFAULT;

CREATE TABLE IF NOT EXISTS site.mov_jb (LIKE public.mov_jb INCLUDING DEFAULTS INCLUDING CONSTRAINTS INCLUDING INDEXES);

CREATE SEQUENCE IF NOT EXISTS site.mov_jb_jb_id_seq AS integer OWNED BY site.mov_jb.jb_id;

ALTER TABLE site.mov_jb ALTER COLUMN jb_id SET DEFAULT nextval('site.mov_jb_jb_id_seq'::regclass);

CREATE TABLE IF NOT EXISTS site.mov_jb_sorteio (LIKE public.mov_jb_sorteio INCLUDING DEFAULTS INCLUDING CONSTRAINTS INCLUDING INDEXES);

CREATE SEQUENCE IF NOT EXISTS site.mov_jb_sorteio_jb_sorteio_id_seq AS integer OWNED BY site.mov_jb_sorteio.jb_sorteio_id;

ALTER TABLE site.mov_jb_sorteio ALTER COLUMN jb_sorteio_id SET DEFAULT nextval('site.mov_jb_sorteio_jb_sorteio_id_seq'::regclass);

CREATE TABLE IF NOT EXISTS site.mov_jb_sort_palpite (LIKE public.mov_jb_sort_palpite INCLUDING DEFAULTS INCLUDING CONSTRAINTS INCLUDING INDEXES);

CREATE SEQUENCE IF NOT EXISTS site.mov_jb_sort_palpite_jb_palpites_id_seq AS integer OWNED BY site.mov_jb_sort_palpite.jb_palpites_id;

ALTER TABLE site.mov_jb_sort_palpite ALTER COLUMN jb_palpites_id SET DEFAULT nextval('site.mov_jb_sort_palpite_jb_palpites_id_seq'::regclass);

ALTER TABLE site.mov_jb_sorteio DROP CONSTRAINT IF EXISTS fk_site_mov_jb_sorteio_jb_id;

ALTER TABLE site.mov_jb_sorteio ADD CONSTRAINT fk_site_mov_jb_sorteio_jb_id FOREIGN KEY (jb_id) REFERENCES site.mov_jb (jb_id) ON UPDATE CASCADE ON DELETE CASCADE;

ALTER TABLE site.mov_jb_sorteio DROP CONSTRAINT IF EXISTS fk_site_mov_jb_sorteio_sorteio_id;

ALTER TABLE site.mov_jb_sorteio ADD CONSTRAINT fk_site_mov_jb_sorteio_sorteio_id FOREIGN KEY (sorteio_id) REFERENCES site.mov_sorteio (sorteio_id) ON UPDATE CASCADE;

ALTER TABLE site.mov_jb_sort_palpite DROP CONSTRAINT IF EXISTS fk_site_mov_jb_sort_palpite_jb_id;

ALTER TABLE site.mov_jb_sort_palpite ADD CONSTRAINT fk_site_mov_jb_sort_palpite_jb_id FOREIGN KEY (jb_id) REFERENCES site.mov_jb (jb_id) ON UPDATE CASCADE ON DELETE CASCADE;

ALTER TABLE site.mov_jb_sort_palpite DROP CONSTRAINT IF EXISTS fk_site_mov_jb_sort_palpite_jb_sorteio_id;

ALTER TABLE site.mov_jb_sort_palpite ADD CONSTRAINT fk_site_mov_jb_sort_palpite_jb_sorteio_id FOREIGN KEY (jb_sorteio_id) REFERENCES site.mov_jb_sorteio (jb_sorteio_id) ON UPDATE CASCADE ON DELETE CASCADE;

ALTER TABLE site.mov_jb_sort_palpite DROP CONSTRAINT IF EXISTS fk_site_mov_jb_sort_palpite_sorteio_id;

ALTER TABLE site.mov_jb_sort_palpite ADD CONSTRAINT fk_site_mov_jb_sort_palpite_sorteio_id FOREIGN KEY (sorteio_id) REFERENCES site.mov_sorteio (sorteio_id) ON UPDATE CASCADE;

CREATE OR REPLACE FUNCTION site.func_trg_mv_sorteio_regular() RETURNS trigger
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

CREATE OR REPLACE FUNCTION site.func_trg_mv_sorteio_lotinha() RETURNS trigger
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

CREATE OR REPLACE FUNCTION site.func_trg_mv_sorteio_qui_sen() RETURNS trigger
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

CREATE OR REPLACE FUNCTION site.func_trg_mv_jb_sorteio_atualiza_palpites() RETURNS trigger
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

CREATE OR REPLACE FUNCTION site.func_trg_mov_jb_sorteio_previsao() RETURNS trigger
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

CREATE OR REPLACE FUNCTION site.func_trg_mv_jb_sorteio_pagamento() RETURNS trigger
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

CREATE OR REPLACE FUNCTION site.func_trg_mv_sorteio_numeros_sem_nulo() RETURNS trigger
    LANGUAGE plpgsql
    SET search_path TO 'site', 'public'
    AS $$
BEGIN
    new.numeros_sorteados := COALESCE(new.numeros_sorteados, '');
    RETURN new;
END;
$$;

DROP TRIGGER IF EXISTS trg_mv_jb_sorteio ON site.mov_jb_sort_palpite;

CREATE TRIGGER trg_mv_jb_sorteio AFTER UPDATE ON site.mov_jb_sort_palpite FOR EACH ROW EXECUTE FUNCTION site.func_trg_mv_jb_sorteio_pagamento();

DROP TRIGGER IF EXISTS trg_mv_jb_sorteio ON site.mov_jb_sorteio;

CREATE TRIGGER trg_mv_jb_sorteio AFTER INSERT OR DELETE OR UPDATE ON site.mov_jb_sorteio FOR EACH ROW EXECUTE FUNCTION site.func_trg_mv_jb_sorteio_atualiza_palpites();

DROP TRIGGER IF EXISTS trg_mv_jb_sorteio_previsao ON site.mov_jb_sorteio;

CREATE TRIGGER trg_mv_jb_sorteio_previsao BEFORE INSERT ON site.mov_jb_sorteio FOR EACH ROW EXECUTE FUNCTION site.func_trg_mov_jb_sorteio_previsao();

DROP TRIGGER IF EXISTS trg_mv_sorteio_numeros_sem_nulo ON site.mov_sorteio;

CREATE TRIGGER trg_mv_sorteio_numeros_sem_nulo BEFORE INSERT OR UPDATE ON site.mov_sorteio FOR EACH ROW EXECUTE FUNCTION site.func_trg_mv_sorteio_numeros_sem_nulo();

DROP TRIGGER IF EXISTS trg_mv_sorteio_verifica_ganhadores ON site.mov_sorteio;

CREATE TRIGGER trg_mv_sorteio_verifica_ganhadores AFTER INSERT OR UPDATE ON site.mov_sorteio FOR EACH ROW EXECUTE FUNCTION site.func_trg_mv_sorteio_regular();

DROP TRIGGER IF EXISTS trg_mv_sorteio_verifica_ganhadores_lotinha ON site.mov_sorteio;

CREATE TRIGGER trg_mv_sorteio_verifica_ganhadores_lotinha AFTER INSERT OR UPDATE ON site.mov_sorteio FOR EACH ROW EXECUTE FUNCTION site.func_trg_mv_sorteio_lotinha();

DROP TRIGGER IF EXISTS trg_mv_sorteio_verifica_ganhadores_qui_sen ON site.mov_sorteio;

CREATE TRIGGER trg_mv_sorteio_verifica_ganhadores_qui_sen AFTER INSERT OR UPDATE ON site.mov_sorteio FOR EACH ROW EXECUTE FUNCTION site.func_trg_mv_sorteio_qui_sen();

COMMIT;
