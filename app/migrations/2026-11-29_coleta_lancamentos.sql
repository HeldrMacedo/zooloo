-- Coleta: lançamentos do coletor/gerente sobre o caixa do vendedor (ponto).
-- Reaproveita mov_caixa_lancamentos (os triggers já mantêm mov_caixa). Idempotente.
-- Uso: docker exec -i applications_db psql -U postgres -d <banco> -v ON_ERROR_STOP=1 < app/migrations/2026-11-29_coleta_lancamentos.sql
BEGIN;

ALTER TABLE mov_caixa_lancamentos
    ADD COLUMN IF NOT EXISTS data_hora         timestamp NOT NULL DEFAULT now(),
    ADD COLUMN IF NOT EXISTS coletor_id        integer REFERENCES cad_coletor(coletor_id) ON UPDATE CASCADE,
    ADD COLUMN IF NOT EXISTS chave_idempotencia varchar(64);

-- Uma chave do cliente gera no máximo um lançamento por coletor (reenvio por falha de rede não
-- duplica; chaves de coletores diferentes não colidem). Recria o índice da 1ª versão (só pela chave).
DROP INDEX IF EXISTS uq_caixa_lancamentos_chave;
CREATE UNIQUE INDEX IF NOT EXISTS uq_caixa_lancamentos_chave
    ON mov_caixa_lancamentos (coletor_id, chave_idempotencia) WHERE chave_idempotencia IS NOT NULL;

-- Um caixa por ponto e dia (a trigger "select; se não existe, insert" não tinha trava nem unicidade).
-- Falha se já houver duplicatas: resolva antes de reaplicar.
CREATE UNIQUE INDEX IF NOT EXISTS uq_mov_caixa_data_vendedor ON mov_caixa (data, vendedor_id);

CREATE INDEX IF NOT EXISTS idx_caixa_lancamentos_coletor_data
    ON mov_caixa_lancamentos (coletor_id, data) WHERE coletor_id IS NOT NULL;

-- Chaves de lançamentos excluídos: excluir apaga a linha (a trigger estorna mov_caixa), mas a
-- chave continua consumida. Um reenvio atrasado com a mesma chave é recusado em vez de recriar
-- o lançamento sem aviso.
CREATE TABLE IF NOT EXISTS mov_coleta_chave_excluida (
    coletor_id         integer     NOT NULL REFERENCES cad_coletor(coletor_id) ON UPDATE CASCADE,
    chave_idempotencia varchar(64) NOT NULL,
    lancamento_id      integer     NOT NULL,
    vendedor_id        integer     NOT NULL,
    excluido_em        timestamp   NOT NULL DEFAULT now(),
    PRIMARY KEY (coletor_id, chave_idempotencia)
);

-- Início da coleta no sistema: o saldo do ponto só soma vendas, prêmios e lançamentos a partir
-- desta data (o que veio antes foi acertado fora do Zooloo). NULL = sem corte (todo o histórico).
ALTER TABLE cfg_parametros ADD COLUMN IF NOT EXISTS coleta_data_inicio date;

-- Coleta = coletor recolhe dinheiro do ponto (saída do caixa, D).
-- Pagamento = coletor paga o ponto (entrada no caixa, C).
INSERT INTO mov_caixa_operacao (descricao, tipo, ativo)
SELECT 'COLETA', 'D', 'S'
WHERE NOT EXISTS (SELECT 1 FROM mov_caixa_operacao WHERE descricao = 'COLETA');

INSERT INTO mov_caixa_operacao (descricao, tipo, ativo)
SELECT 'PAGAMENTO COLETA', 'C', 'S'
WHERE NOT EXISTS (SELECT 1 FROM mov_caixa_operacao WHERE descricao = 'PAGAMENTO COLETA');

-- Correção das triggers do caixa (herdadas do legado, tabelas sempre vazias): o ramo "caixa do dia
-- já existe" somava a saída com sinal trocado (insert: SAIDA - SAI; delete: SAIDA + SAI), então o
-- segundo lançamento de débito do dia e o estorno ao excluir deixavam mov_caixa errado.
CREATE OR REPLACE FUNCTION public.func_trg_ai1_mov_caixa_lancamentos()
 RETURNS trigger
 LANGUAGE plpgsql
AS $function$ 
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
$function$;

CREATE OR REPLACE FUNCTION public.func_trg_mov_caixa_lancamentos()
 RETURNS trigger
 LANGUAGE plpgsql
AS $function$ 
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
$function$;

COMMIT;
