-- Pagamento de prêmio pelo app (PremioRestService) e pelo painel (PremiacaoList): grava quando,
-- quem e com que chave de idempotência cada item premiado foi pago. Itens pagos antes desta
-- migration ficam com as três colunas NULL.
-- dias_prazo_premio: prazo para pagar, contado da data do sorteio de cada item.
-- Spec: ../app-zooloo/docs/design-docs/pagamento-premio.md
--
-- Idempotente. Rodar nos bancos "applications" e "teste":
-- psql -h postgres -U postgres -d applications -v ON_ERROR_STOP=1 -f 2026-12-04_pagamento_premio.sql

ALTER TABLE mov_jb_sorteio ADD COLUMN IF NOT EXISTS pago_em timestamp;
ALTER TABLE mov_jb_sorteio ADD COLUMN IF NOT EXISTS pago_usuario_id integer;
ALTER TABLE mov_jb_sorteio ADD COLUMN IF NOT EXISTS pagamento_chave varchar(64);

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'fk_jb_sorteio_pago_usuario') THEN
        ALTER TABLE mov_jb_sorteio
            ADD CONSTRAINT fk_jb_sorteio_pago_usuario FOREIGN KEY (pago_usuario_id) REFERENCES system_users (id);
    END IF;
END $$;

CREATE INDEX IF NOT EXISTS idx_mov_jb_sorteio_pagamento_chave
    ON mov_jb_sorteio (jb_id, pagamento_chave) WHERE pagamento_chave IS NOT NULL;

ALTER TABLE cfg_parametros ADD COLUMN IF NOT EXISTS dias_prazo_premio integer NOT NULL DEFAULT 6;
ALTER TABLE cfg_parametros ALTER COLUMN dias_prazo_premio SET DEFAULT 6;
