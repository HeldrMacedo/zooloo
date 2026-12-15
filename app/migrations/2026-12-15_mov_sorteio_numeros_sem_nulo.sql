-- mov_sorteio.numeros_sorteados nunca fica NULL.
-- Plano: docs/exec-plans/completed/2026-12-07-auditoria-resultado.md
--
-- O TRecord do Adianti grava '' como NULL. "Limpar" resultado deixava a coluna NULL, e as triggers
-- de apuração comparam trim(new) <> trim(old): com NULL a comparação nunca é verdadeira. Os
-- ganhadores antigos continuavam marcados e o lançamento seguinte não apurava ninguém.
--
-- - Trigger BEFORE troca NULL por '' em qualquer gravação.
-- - Sorteios que já estão NULL: desmarca os ganhadores não pagos e grava ''. O próximo lançamento
--   reapura normalmente.
--
-- Um sorteio limpo e lançado de novo ANTES desta migration ficou com a apuração antiga e não é
-- corrigido aqui. Aberto: limpe e lance de novo. Encerrado: a trigger só reapura se os números
-- mudarem. Confira que nenhum prêmio do sorteio foi pago e rode as duas gravações numa transação só,
-- para não publicar ganhadores intermediários:
--   BEGIN;
--   UPDATE mov_sorteio SET numeros_sorteados = '' WHERE sorteio_id = <id>;
--   UPDATE mov_sorteio SET numeros_sorteados = '<números certos>' WHERE sorteio_id = <id>;
--   COMMIT;
--
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-15_mov_sorteio_numeros_sem_nulo.sql

BEGIN;

CREATE OR REPLACE FUNCTION public.func_trg_mv_sorteio_numeros_sem_nulo()
 RETURNS trigger
 LANGUAGE plpgsql
AS $function$
BEGIN
    new.numeros_sorteados := COALESCE(new.numeros_sorteados, '');
    RETURN new;
END;
$function$;

DROP TRIGGER IF EXISTS trg_mv_sorteio_numeros_sem_nulo ON mov_sorteio;
CREATE TRIGGER trg_mv_sorteio_numeros_sem_nulo
    BEFORE INSERT OR UPDATE ON mov_sorteio
    FOR EACH ROW EXECUTE FUNCTION func_trg_mv_sorteio_numeros_sem_nulo();

UPDATE mov_jb_sorteio js
   SET sorteado = 'N', sorteado_colocacao = '', sorteado_valor = 0
  FROM mov_sorteio ms
 WHERE ms.sorteio_id = js.sorteio_id AND ms.numeros_sorteados IS NULL
   AND js.sorteado = 'S' AND js.sorteado_pago = 'N';

UPDATE mov_sorteio SET numeros_sorteados = '' WHERE numeros_sorteados IS NULL;

COMMIT;
