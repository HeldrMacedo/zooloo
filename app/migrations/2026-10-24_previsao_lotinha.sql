-- Previsão de prêmio da Lotinha (jogo 37) usa multiplicador_colocacao_01, como Bilhetinho,
-- Quininha e Seninha — igual ao legado (banco jb). Antes, a Lotinha caía no multiplicador geral.
-- Idempotente (CREATE OR REPLACE). Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -f 2026-10-24_previsao_lotinha.sql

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
   into mtpc_milhar;

   select coalesce(cad.multiplicador, 0)
   from cad_modalidade cad
   where cad.jogo_id = 4
   into mtpc_centena;

   select coalesce(cad.multiplicador, 0)
   from cad_modalidade cad
   where cad.jogo_id = 8
   into mtpc_dezena;

    select * from
        (select coalesce(coalesce(cfg.multiplicador, cad.multiplicador), 0)
         from cfg_area_cotacao cfg, mov_jb, mov_sorteio, cad_modalidade cad
         where cfg.area_id = mov_jb.area_id and (cfg.extracao_id = mov_sorteio.extracao_id or cfg.extracao_id is null) and
               mov_jb.jb_id = new.jb_id and new.sorteio_id = mov_sorteio.sorteio_id and cfg.modalidade_id = cad.modalidade_id and cad.jogo_id = 2
         order by cfg.extracao_id asc nulls first limit 1) w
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
         order by cfg.extracao_id asc nulls first limit 1) w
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
         order by cfg.extracao_id asc nulls first limit 1) w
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

 $function$

;
