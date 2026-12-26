-- Meio de pagamento na venda: Dinheiro ou Pix (InfinitePay). Ver ADR-003.
--   mov_jb.meio_pagamento        bilhete anterior = DINHEIRO.
--   cfg_meio_pagamento_bloqueio  sem área e sem vendedor = banca inteira. O Pix nasce bloqueado na banca.
--   mov_pix_cobranca             venda aguardando o Pix; o bilhete só entra em mov_jb depois de pago.
-- Datas em America/Sao_Paulo, gravadas pelo PHP, como em mov_jb.
-- CHECK com ::text: a forma sem o cast muda de texto ao restaurar o schema exportado.
-- Idempotente (o bloqueio inicial só entra quando a tabela é criada). Rodar na publicação antes do código.

BEGIN;

ALTER TABLE mov_jb ADD COLUMN IF NOT EXISTS meio_pagamento character varying(10) DEFAULT 'DINHEIRO' NOT NULL;
ALTER TABLE mov_jb DROP CONSTRAINT IF EXISTS ck_mov_jb_meio_pagamento;
ALTER TABLE mov_jb ADD CONSTRAINT ck_mov_jb_meio_pagamento CHECK (meio_pagamento::text IN ('DINHEIRO'::text, 'PIX'::text));

DO $$
BEGIN
    IF to_regclass('public.cfg_meio_pagamento_bloqueio') IS NULL THEN
        CREATE TABLE cfg_meio_pagamento_bloqueio (
            bloqueio_id serial PRIMARY KEY,
            meio        character varying(10) NOT NULL CHECK (meio::text IN ('DINHEIRO'::text, 'PIX'::text)),
            area_id     integer REFERENCES cad_area (area_id) ON DELETE CASCADE,
            vendedor_id integer REFERENCES cad_vendedor (vendedor_id) ON DELETE CASCADE,
            CONSTRAINT ck_meio_pagamento_um_nivel CHECK (area_id IS NULL OR vendedor_id IS NULL)
        );
        CREATE UNIQUE INDEX uq_meio_pagamento_bloqueio
            ON cfg_meio_pagamento_bloqueio (meio, COALESCE(area_id, 0), COALESCE(vendedor_id, 0));
        INSERT INTO cfg_meio_pagamento_bloqueio (meio) VALUES ('PIX');
    END IF;
END $$;

CREATE TABLE IF NOT EXISTS mov_pix_cobranca (
    cobranca_id          serial PRIMARY KEY,
    order_nsu            character varying(64) NOT NULL UNIQUE,
    vendedor_id          integer NOT NULL REFERENCES cad_vendedor (vendedor_id),
    usuario_id           integer NOT NULL,
    chave_idempotencia   character varying(64) NOT NULL,
    pedido               jsonb NOT NULL,
    valor                numeric(15,2) NOT NULL CHECK (valor >= 1),
    status               character varying(12) DEFAULT 'PENDENTE' NOT NULL
        CHECK (status::text IN ('PENDENTE'::text, 'CONFIRMANDO'::text, 'PAGA'::text, 'CANCELADA'::text, 'ESTORNAR'::text, 'ESTORNADA'::text)),
    url                  text,
    criado_em            timestamp without time zone NOT NULL,
    expira_em            timestamp without time zone NOT NULL,
    transaction_nsu      character varying(100),
    slug                 character varying(100),
    capture_method       character varying(30),
    valor_pago           numeric(15,2),
    pago_em              timestamp without time zone,
    jb_id                integer,
    motivo               character varying(300),
    estornado_em         timestamp without time zone,
    estornado_usuario_id integer,
    CONSTRAINT uq_pix_cobranca_chave UNIQUE (vendedor_id, chave_idempotencia)
);
CREATE INDEX IF NOT EXISTS idx_pix_cobranca_status ON mov_pix_cobranca (status, criado_em);
CREATE INDEX IF NOT EXISTS idx_pix_cobranca_jb ON mov_pix_cobranca (jb_id);

-- Telas do painel: Master (1) e Administrador (6). Ids por MAX(id)+n (tabelas sem sequence).
INSERT INTO system_program (id, name, controller)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_program) + ROW_NUMBER() OVER (ORDER BY t.controller), t.name, t.controller
FROM (VALUES ('Meios de pagamento', 'MeioPagamentoList'), ('Cobranças Pix', 'CobrancaPixList')) AS t(name, controller)
WHERE NOT EXISTS (SELECT 1 FROM system_program p WHERE p.controller = t.controller);

INSERT INTO system_group_program (id, system_group_id, system_program_id)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_group_program) + ROW_NUMBER() OVER (ORDER BY p.id, g.grupo), g.grupo, p.id
FROM system_program p
CROSS JOIN (VALUES (1), (6)) AS g(grupo)
WHERE p.controller IN ('MeioPagamentoList', 'CobrancaPixList')
  AND NOT EXISTS (SELECT 1 FROM system_group_program gp
                  WHERE gp.system_group_id = g.grupo AND gp.system_program_id = p.id);

COMMIT;
