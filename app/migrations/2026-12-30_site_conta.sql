-- Conta do usuário final do site (plano 04 do site-zooloo). Rodar depois de 2026-12-29_site_servico.sql. Idempotente.

BEGIN;

CREATE TABLE IF NOT EXISTS site.usuario (
    usuario_id    integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    login         character varying(20) NOT NULL,
    email         character varying(254) NOT NULL,
    nome          character varying(100) NOT NULL,
    telefone      character varying(11),
    nascimento    date,
    senha_hash    character varying(255) NOT NULL,
    aceite_em     timestamp with time zone NOT NULL,
    criado_em     timestamp with time zone DEFAULT now() NOT NULL,
    confirmado_em timestamp with time zone,
    pausado_ate   timestamp with time zone,
    bloqueado_em  timestamp with time zone,
    excluido_em   timestamp with time zone,
    -- Identidade: quem grava é a verificação (painel ou provedor), nunca o papel do site.
    cpf                    character(11),
    verificacao            character varying(10) DEFAULT 'pendente' NOT NULL,
    verificacao_referencia character varying(100),
    verificado_em          timestamp with time zone,
    CONSTRAINT ck_site_usuario_verificacao CHECK (verificacao IN ('pendente', 'aprovada', 'recusada')),
    CONSTRAINT ck_site_usuario_nascimento CHECK (nascimento IS NOT NULL OR excluido_em IS NOT NULL)
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_site_usuario_login ON site.usuario (lower(login));
CREATE UNIQUE INDEX IF NOT EXISTS uq_site_usuario_email ON site.usuario (lower(email));
CREATE UNIQUE INDEX IF NOT EXISTS uq_site_usuario_cpf ON site.usuario (cpf) WHERE cpf IS NOT NULL;

-- Refresh tokens: só o hash. Cada entrada abre uma família; a renovação troca o token dentro dela.
CREATE TABLE IF NOT EXISTS site.token (
    token_id    bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    usuario_id  integer NOT NULL REFERENCES site.usuario (usuario_id) ON DELETE CASCADE,
    familia     uuid NOT NULL,
    hash        character(64) NOT NULL UNIQUE,
    aparelho    character varying(200),
    criado_em   timestamp with time zone DEFAULT now() NOT NULL,
    expira_em   timestamp with time zone NOT NULL,
    trocado_em  timestamp with time zone,
    revogado_em timestamp with time zone
);
CREATE INDEX IF NOT EXISTS idx_site_token_familia ON site.token (familia);
CREATE INDEX IF NOT EXISTS idx_site_token_usuario ON site.token (usuario_id);

CREATE TABLE IF NOT EXISTS site.codigo_email (
    usuario_id integer NOT NULL REFERENCES site.usuario (usuario_id) ON DELETE CASCADE,
    finalidade character varying(10) NOT NULL CHECK (finalidade IN ('confirmar', 'senha')),
    hash       character(64) NOT NULL,
    tentativas smallint DEFAULT 0 NOT NULL,
    criado_em  timestamp with time zone DEFAULT now() NOT NULL,
    expira_em  timestamp with time zone NOT NULL,
    PRIMARY KEY (usuario_id, finalidade) -- um código por finalidade: o novo substitui o anterior
);

-- Limite de tentativas por chave (hash de ação, conta e endereço).
CREATE TABLE IF NOT EXISTS site.tentativa (
    chave     character(64) PRIMARY KEY,
    contagem  integer NOT NULL,
    expira_em timestamp with time zone NOT NULL
);

CREATE TABLE IF NOT EXISTS site.auditoria (
    auditoria_id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    usuario_id   integer,
    evento       character varying(40) NOT NULL,
    detalhe      character varying(200),
    endereco     character varying(45),
    criado_em    timestamp with time zone DEFAULT now() NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_site_auditoria_usuario ON site.auditoria (usuario_id, criado_em);

-- Quem exclui a conta durante a pausa não abre outra com o mesmo e-mail antes do fim dela. Só o hash com chave.
CREATE TABLE IF NOT EXISTS site.pausa_excluida (
    email_hash  character(64) NOT NULL,
    pausado_ate timestamp with time zone NOT NULL,
    PRIMARY KEY (email_hash, pausado_ate)
);

-- Cadastro nunca confirmado não segura o usuário nem o e-mail de outra pessoa. É a única exclusão de conta ao alcance do site.
CREATE OR REPLACE FUNCTION site.liberar_cadastro_abandonado(p_login text, p_email text) RETURNS void
LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
    DELETE FROM site.usuario u
     -- O e-mail sai assim que o código vence: quem cadastrou pode não ser a dona dele.
     WHERE ((lower(login) = lower(p_login) AND criado_em < now() - interval '1 day')
            OR (lower(email) = lower(p_email) AND criado_em < now() - interval '15 minutes'))
       AND confirmado_em IS NULL AND bloqueado_em IS NULL AND verificacao = 'pendente'
       -- O papel do site poderia limpar confirmado_em; a auditoria ele não altera.
       AND NOT EXISTS (SELECT 1 FROM site.auditoria a WHERE a.usuario_id = u.usuario_id AND a.evento = 'confirmou_email')
$$;
REVOKE ALL ON FUNCTION site.liberar_cadastro_abandonado(text, text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION site.liberar_cadastro_abandonado(text, text) TO zooloo_site;

REVOKE ALL ON site.usuario FROM zooloo_site;
-- Sem verificacao_referencia: a API não precisa dela.
GRANT SELECT (usuario_id, login, email, nome, telefone, nascimento, senha_hash, aceite_em, criado_em, confirmado_em,
              pausado_ate, bloqueado_em, excluido_em, cpf, verificacao, verificado_em) ON site.usuario TO zooloo_site;
GRANT INSERT (login, email, nome, telefone, nascimento, senha_hash, aceite_em) ON site.usuario TO zooloo_site;
GRANT UPDATE (login, email, nome, telefone, nascimento, senha_hash, confirmado_em, pausado_ate, excluido_em) ON site.usuario TO zooloo_site;
GRANT SELECT, INSERT, UPDATE, DELETE ON site.token, site.codigo_email, site.tentativa TO zooloo_site;
GRANT SELECT, INSERT ON site.auditoria, site.pausa_excluida TO zooloo_site;

COMMIT;
