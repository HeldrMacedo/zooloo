-- Avisos do site (plano 03 do site-zooloo). Rodar depois de 2026-12-30_site_conta.sql. Idempotente.

BEGIN;

-- Inscrição de push do navegador, uma por sessão (família de site.token): encerrar a sessão encerra os avisos do aparelho.
CREATE TABLE IF NOT EXISTS site.push_inscricao (
    inscricao_id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    usuario_id   integer NOT NULL REFERENCES site.usuario (usuario_id) ON DELETE CASCADE,
    familia      uuid NOT NULL UNIQUE,
    endpoint     character varying(1000) NOT NULL UNIQUE,
    p256dh       character varying(100) NOT NULL,
    auth         character varying(30) NOT NULL,
    -- Tipos ligados neste aparelho. Todos nascem desligados.
    resultado    boolean DEFAULT false NOT NULL,
    brinde       boolean DEFAULT false NOT NULL,
    seguranca    boolean DEFAULT false NOT NULL,
    criado_em    timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT ck_site_push_inscricao_tipo CHECK (resultado OR brinde OR seguranca)
);
CREATE INDEX IF NOT EXISTS idx_site_push_inscricao_usuario ON site.push_inscricao (usuario_id);

-- O que foi avisado, com ou sem push. Nunca traz saldo nem valor.
CREATE TABLE IF NOT EXISTS site.notificacao (
    notificacao_id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    usuario_id     integer NOT NULL REFERENCES site.usuario (usuario_id) ON DELETE CASCADE,
    tipo           character varying(10) NOT NULL CHECK (tipo IN ('resultado', 'brinde', 'seguranca')),
    titulo         character varying(80) NOT NULL,
    texto          character varying(200) NOT NULL,
    destino        character varying(200) NOT NULL CHECK (destino ~ '^/([^/\\]|$)'), -- só endereço do próprio site
    criado_em      timestamp with time zone DEFAULT now() NOT NULL,
    lida_em        timestamp with time zone
);
CREATE INDEX IF NOT EXISTS idx_site_notificacao_usuario ON site.notificacao (usuario_id, notificacao_id);

GRANT SELECT, INSERT, UPDATE, DELETE ON site.push_inscricao TO zooloo_site;
GRANT SELECT, INSERT, DELETE ON site.notificacao TO zooloo_site;
GRANT UPDATE (lida_em) ON site.notificacao TO zooloo_site;

COMMIT;
