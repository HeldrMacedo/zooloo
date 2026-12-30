-- Dívida de estorno e estorno informado antes do aviso (plano 05 do site-zooloo, S23 e S26).
-- Rodar depois de 2026-12-31_site_carteira.sql. Idempotente.
--   transacao_estornada  transações devolvidas na InfinitePay: o pagamento que chegar depois não vira saldo.
--   estorna_id           deixa de ser único: a dívida de um estorno é descontada em parcelas, a cada crédito.
--                        Devolver duas vezes o mesmo lançamento continua barrado por uq_site_lancamento_chave.

BEGIN;

CREATE TABLE IF NOT EXISTS site.transacao_estornada (
    transaction_nsu character varying(100) PRIMARY KEY,
    informado_em    timestamp with time zone DEFAULT now() NOT NULL
);
GRANT SELECT, INSERT ON site.transacao_estornada TO zooloo_site;

ALTER TABLE site.carteira_lancamento DROP CONSTRAINT IF EXISTS carteira_lancamento_estorna_id_key;
CREATE INDEX IF NOT EXISTS idx_site_lancamento_estorna ON site.carteira_lancamento (estorna_id) WHERE estorna_id IS NOT NULL;

COMMIT;
