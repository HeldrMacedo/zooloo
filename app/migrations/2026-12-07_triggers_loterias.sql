-- Apuração da Quininha/Seninha (func_trg_mv_sorteio_qui_sen) e da Lotinha
-- (func_trg_mv_sorteio_lotinha), que até aqui só existiam no banco. Cópia fiel do
-- pg_get_functiondef de "applications" (igual ao "teste" em 2026-12-07): versiona sem mudar
-- comportamento. Os triggers trg_mv_sorteio_verifica_ganhadores_qui_sen/_lotinha já existem.
-- Plano: docs/exec-plans/completed/2026-12-07-auditoria-extracao-modalidade.md (tarefa 6)
--
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-07_triggers_loterias.sql

CREATE OR REPLACE FUNCTION public.func_trg_mv_sorteio_qui_sen()
 RETURNS trigger
 LANGUAGE plpgsql
AS $function$ 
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
    $function$
;

CREATE OR REPLACE FUNCTION public.func_trg_mv_sorteio_lotinha()
 RETURNS trigger
 LANGUAGE plpgsql
AS $function$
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
$function$
;

