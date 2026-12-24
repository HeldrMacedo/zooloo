-- B53: PS sem sufixo e DDCOMB não têm ramo em func_trg_mv_sorteio_regular; a venda já é recusada
-- (BilheteRestService::SEM_APURACAO). Desativa os jogos em int_jogo, como já está no banco legado.
-- Não apaga nada: modalidades e bilhetes existentes ficam.
-- Plano: docs/exec-plans/completed/2026-12-22-dt-regras.md
--
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-23_desativa_ps_ddcomb.sql

UPDATE int_jogo SET ativo = 'N' WHERE trim(abreviacao) IN ('PS', 'DDCOMB') AND ativo <> 'N';
