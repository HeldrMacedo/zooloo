-- Carteira do site em reais: saldo, lançamentos, depósito pelo Checkout e saque Pix (plano 05 do site-zooloo).
-- Rodar depois de 2026-12-30_site_notificacao.sql. Idempotente. Valores em centavos inteiros.
--   carteira             soma dos lançamentos = disponível + reservado.
--   carteira_lancamento  só inserção; correção é outro lançamento, ligado ao original.
--   deposito             pedido com link de pagamento. deposito_pagamento: cada pagamento avisado para o pedido.
--   saque                solicitação paga à mão pelo operador, no banco.

BEGIN;

CREATE TABLE IF NOT EXISTS site.carteira (
    usuario_id          integer PRIMARY KEY REFERENCES site.usuario (usuario_id),
    disponivel_centavos bigint DEFAULT 0 NOT NULL CHECK (disponivel_centavos >= 0),
    reservado_centavos  bigint DEFAULT 0 NOT NULL CHECK (reservado_centavos >= 0)
);

CREATE TABLE IF NOT EXISTS site.carteira_lancamento (
    lancamento_id  bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    usuario_id     integer NOT NULL REFERENCES site.carteira (usuario_id),
    tipo           character varying(10) NOT NULL CHECK (tipo IN ('deposito', 'saque', 'aposta', 'premio', 'estorno')),
    valor_centavos bigint NOT NULL CHECK (valor_centavos <> 0),
    -- Operação de origem, como deposito:12. Única por pessoa: a mesma operação não lança duas vezes.
    chave          character varying(80) NOT NULL,
    estorna_id     bigint UNIQUE REFERENCES site.carteira_lancamento (lancamento_id),
    criado_em      timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT uq_site_lancamento_chave UNIQUE (usuario_id, chave),
    CONSTRAINT ck_site_lancamento_estorno CHECK ((tipo = 'estorno') = (estorna_id IS NOT NULL)),
    CONSTRAINT ck_site_lancamento_sinal CHECK (tipo = 'estorno' OR (valor_centavos > 0) = (tipo IN ('deposito', 'premio')))
);
CREATE INDEX IF NOT EXISTS idx_site_lancamento_extrato ON site.carteira_lancamento (usuario_id, criado_em);

CREATE TABLE IF NOT EXISTS site.deposito (
    deposito_id    bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    usuario_id     integer NOT NULL REFERENCES site.usuario (usuario_id),
    chave          character varying(64) NOT NULL,
    order_nsu      character varying(64) NOT NULL UNIQUE,
    valor_centavos bigint NOT NULL CHECK (valor_centavos >= 100),
    url            text,
    criado_em      timestamp with time zone DEFAULT now() NOT NULL,
    expira_em      timestamp with time zone NOT NULL,
    pago_em        timestamp with time zone,
    CONSTRAINT uq_site_deposito_chave UNIQUE (usuario_id, chave)
);
CREATE INDEX IF NOT EXISTS idx_site_deposito_usuario ON site.deposito (usuario_id, criado_em);

CREATE TABLE IF NOT EXISTS site.deposito_pagamento (
    pagamento_id    bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    deposito_id     bigint NOT NULL REFERENCES site.deposito (deposito_id),
    transaction_nsu character varying(100) NOT NULL,
    slug            character varying(100) NOT NULL,
    -- conferir: avisado e ainda não confirmado pela InfinitePay. estornar: na fila do operador.
    situacao        character varying(10) DEFAULT 'conferir' NOT NULL CHECK (situacao IN ('conferir', 'creditado', 'estornar', 'estornado')),
    metodo          character varying(30),
    pago_centavos   bigint,
    lancamento_id   bigint UNIQUE REFERENCES site.carteira_lancamento (lancamento_id),
    -- Parte do crédito já separada para o estorno. O que faltar foi gasto e aparece para o operador.
    retido_centavos bigint DEFAULT 0 NOT NULL CHECK (retido_centavos >= 0),
    motivo          character varying(300),
    avisado_em      timestamp with time zone DEFAULT now() NOT NULL,
    estornado_em    timestamp with time zone,
    operador_id     integer,
    CONSTRAINT uq_site_pagamento_aviso UNIQUE (deposito_id, transaction_nsu)
);
-- Transação confirmada vale para um pedido só. Aviso ainda não confirmado não ocupa a transação de ninguém.
CREATE UNIQUE INDEX IF NOT EXISTS uq_site_pagamento_transacao ON site.deposito_pagamento (transaction_nsu) WHERE situacao <> 'conferir';
CREATE INDEX IF NOT EXISTS idx_site_pagamento_situacao ON site.deposito_pagamento (situacao, pagamento_id);

CREATE TABLE IF NOT EXISTS site.saque (
    saque_id       bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    usuario_id     integer NOT NULL REFERENCES site.usuario (usuario_id),
    chave          character varying(64) NOT NULL,
    valor_centavos bigint NOT NULL CHECK (valor_centavos > 0),
    tipo_chave     character varying(10) NOT NULL CHECK (tipo_chave IN ('cpf', 'email', 'telefone')),
    chave_pix      character varying(254), -- apagada quando a pessoa exclui a conta
    -- pagando: um operador assumiu; ninguém mais paga o mesmo pedido.
    situacao       character varying(10) DEFAULT 'solicitado' NOT NULL
        CHECK (situacao IN ('solicitado', 'pagando', 'pago', 'recusado', 'devolvido')),
    criado_em      timestamp with time zone DEFAULT now() NOT NULL,
    decidido_em    timestamp with time zone,
    operador_id    integer,
    comprovante    character varying(100),
    motivo         character varying(300),
    CONSTRAINT uq_site_saque_chave UNIQUE (usuario_id, chave),
    CONSTRAINT ck_site_saque_comprovante CHECK (situacao NOT IN ('pago', 'devolvido') OR comprovante IS NOT NULL)
);
CREATE INDEX IF NOT EXISTS idx_site_saque_usuario ON site.saque (usuario_id, criado_em);
CREATE INDEX IF NOT EXISTS idx_site_saque_situacao ON site.saque (situacao, saque_id);

-- Depósito nasce fechado. Limites em centavos.
INSERT INTO site.parametro (chave, valor) VALUES
    ('deposito_aberto', 'N'), ('deposito_minimo', '1000'), ('deposito_maximo', '50000'), ('deposito_dia', '100000'),
    ('saque_minimo', '2000'), ('saque_dia', '100000'), ('saque_prazo_dias', '1')
ON CONFLICT (chave) DO NOTHING;

GRANT SELECT, INSERT ON site.carteira, site.carteira_lancamento, site.deposito, site.deposito_pagamento, site.saque TO zooloo_site;
GRANT UPDATE (disponivel_centavos, reservado_centavos) ON site.carteira TO zooloo_site;
GRANT UPDATE (url, expira_em, pago_em) ON site.deposito TO zooloo_site;
GRANT UPDATE (situacao, metodo, pago_centavos, lancamento_id, retido_centavos, motivo, estornado_em, operador_id) ON site.deposito_pagamento TO zooloo_site;
GRANT UPDATE (situacao, chave_pix, decidido_em, operador_id, comprovante, motivo) ON site.saque TO zooloo_site;

-- Tela do painel: Master (1) e Administrador (6). Ids por MAX(id)+n (tabelas sem sequence).
INSERT INTO system_program (id, name, controller)
SELECT (SELECT COALESCE(MAX(id), 0) + 1 FROM system_program), 'Carteira do site', 'SiteCarteiraList'
WHERE NOT EXISTS (SELECT 1 FROM system_program WHERE controller = 'SiteCarteiraList');

INSERT INTO system_group_program (id, system_group_id, system_program_id)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_group_program) + ROW_NUMBER() OVER (ORDER BY g.grupo), g.grupo, p.id
FROM system_program p
CROSS JOIN (VALUES (1), (6)) AS g(grupo)
WHERE p.controller = 'SiteCarteiraList'
  AND NOT EXISTS (SELECT 1 FROM system_group_program gp
                  WHERE gp.system_group_id = g.grupo AND gp.system_program_id = p.id);

COMMIT;
