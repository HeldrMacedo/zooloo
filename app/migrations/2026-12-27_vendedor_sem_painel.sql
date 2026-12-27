-- DEF-001 (homologação R1): o grupo Vendedor (5) tinha VendedorList e VendedorForm, herança anterior aos perfis de
-- 2026-11-29. Pelo painel, um vendedor lia e alterava pontos de qualquer área. O vendedor usa só o app.
-- O servidor também recusa (EscopoAcesso::telaLiberada), então sessão já aberta perde o acesso na hora.
-- Plano: docs/exec-plans/active/2026-12-27-homologacao-campo-zooloo-app.md
--
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-27_vendedor_sem_painel.sql

DELETE FROM system_group_program gp
 USING system_program p
 WHERE p.id = gp.system_program_id
   AND gp.system_group_id = 5
   AND p.controller NOT IN ('WelcomeView', 'SystemProfileView', 'SystemProfileForm');
