-- B25: a aposta como o vendedor digitou, para "Repetir". Os valores oficiais continuam em valor_palpites e
-- total_sorteio. Nulo = bilhete anterior a esta migration (não preencher: a intenção não foi guardada).
-- Plano: docs/exec-plans/completed/2026-12-22-dt-repeticao.md
--
-- Aplicar ANTES de publicar o backend novo (o `registrar` passa a gravar as colunas). Idempotente.
-- Rodar nos bancos "applications" e "teste".

ALTER TABLE mov_jb_sorteio ADD COLUMN IF NOT EXISTS rateado boolean;
-- 10 casas: o app antigo repete com fração de centavo (R$ 10,00 em 3 palpites = 3,3333333333).
ALTER TABLE mov_jb_sorteio ADD COLUMN IF NOT EXISTS valor_digitado numeric(20,10);
-- Só no item dividido entre extrações: posição do jogo no pedido e em quantas extrações foi dividido.
ALTER TABLE mov_jb_sorteio ADD COLUMN IF NOT EXISTS rateio_grupo integer;
ALTER TABLE mov_jb_sorteio ADD COLUMN IF NOT EXISTS rateio_extracoes integer;
