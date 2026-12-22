-- CR-07: descarte conclusivo de venda pendente. BilheteRestService::resolverPendencia grava aqui a
-- chave que o vendedor descartou; `registrar` recusa gravar essa chave depois (requisição atrasada).
-- Plano: docs/exec-plans/completed/2026-12-15-p2-venda-reenvio-repeticao.md
--
-- Aplicar ANTES de publicar o backend novo (o `registrar` passa a ler a tabela). Idempotente.
-- Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-21_mov_jb_descarte.sql

CREATE TABLE IF NOT EXISTS mov_jb_descarte (
    vendedor_id         integer     NOT NULL REFERENCES cad_vendedor (vendedor_id) ON DELETE CASCADE,
    chave_idempotencia  varchar(64) NOT NULL,
    descartado_em       timestamp   NOT NULL DEFAULT now(),
    PRIMARY KEY (vendedor_id, chave_idempotencia)
);
