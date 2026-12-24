-- B81: com estatística vazia o planejador estima 1 linha e resolve os UPDATEs de conferência por
-- nested loop (1000 palpites de terno levavam mais de 5 minutos). Só muda o plano, não o resultado.
-- jit sai junto porque o custo artificial de enable_nestloop = off o dispararia a cada comando.
-- Idempotente. Um CREATE OR REPLACE posterior da função precisa repetir as duas opções.
ALTER FUNCTION public.func_trg_mv_sorteio_regular() SET enable_nestloop = off;
ALTER FUNCTION public.func_trg_mv_sorteio_regular() SET jit = off;
