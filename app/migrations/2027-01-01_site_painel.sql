-- Painel do site: auditoria do operador, ajuste de saldo, saúde e suporte (plano 09 do site-zooloo).
-- Rodar depois de 2026-12-31_site_tabelas_da_banca.sql. Idempotente.
--   auditoria_operador  o que o painel fez, com valor antigo, novo e motivo. Só inserção, inclusive para o dono da tabela.
--   ajuste              um operador pede, outro aprova; aprovado vira lançamento do tipo ajuste.
--   tarefa              última execução de cada tarefa agendada e o que ela achou.
--   alerta              alertas de saúde em aberto, para avisar o painel uma vez só.
--   erro_hora, medicao  contagem de erros e LCP, INP e CLS, sem nada que identifique a pessoa.
--   chamado             suporte. operador_id nulo na mensagem = escrita pela pessoa.

BEGIN;

CREATE TABLE IF NOT EXISTS site.auditoria_operador (
    registro_id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    operador_id integer NOT NULL,
    evento      character varying(40) NOT NULL,
    usuario_id  integer, -- a pessoa atingida, quando há
    alvo        character varying(80),
    antes       character varying(300),
    depois      character varying(300),
    motivo      character varying(300),
    criado_em   timestamp with time zone DEFAULT now() NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_site_auditoria_operador_usuario ON site.auditoria_operador (usuario_id, registro_id);

CREATE OR REPLACE FUNCTION site.recusar_mudanca() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog AS $$
BEGIN
    RAISE EXCEPTION '%', COALESCE(TG_ARGV[0], TG_TABLE_NAME || ' só aceita inserção');
END;
$$;
DROP TRIGGER IF EXISTS trg_auditoria_operador_fixa ON site.auditoria_operador;
CREATE TRIGGER trg_auditoria_operador_fixa BEFORE UPDATE OR DELETE OR TRUNCATE ON site.auditoria_operador
    FOR EACH STATEMENT EXECUTE FUNCTION site.recusar_mudanca();

ALTER TABLE site.carteira_lancamento DROP CONSTRAINT IF EXISTS carteira_lancamento_tipo_check;
ALTER TABLE site.carteira_lancamento ADD CONSTRAINT carteira_lancamento_tipo_check
    CHECK (tipo IN ('deposito', 'saque', 'aposta', 'premio', 'estorno', 'ajuste'));
ALTER TABLE site.carteira_lancamento DROP CONSTRAINT IF EXISTS ck_site_lancamento_sinal;
ALTER TABLE site.carteira_lancamento ADD CONSTRAINT ck_site_lancamento_sinal
    CHECK (tipo IN ('estorno', 'ajuste') OR (valor_centavos > 0) = (tipo IN ('deposito', 'premio')));

-- Ajuste só nasce de um pedido aprovado, pela conexão do painel: quem não grava em site.ajuste também não o lança.
DROP TRIGGER IF EXISTS trg_ajuste_so_painel ON site.carteira_lancamento;
CREATE TRIGGER trg_ajuste_so_painel BEFORE INSERT ON site.carteira_lancamento
    FOR EACH ROW WHEN (NEW.tipo = 'ajuste' AND NOT has_table_privilege('site.ajuste', 'INSERT')) EXECUTE FUNCTION site.recusar_mudanca('ajuste de saldo é só pelo painel');

CREATE TABLE IF NOT EXISTS site.ajuste (
    ajuste_id      bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    usuario_id     integer NOT NULL REFERENCES site.usuario (usuario_id),
    valor_centavos bigint NOT NULL CHECK (valor_centavos <> 0),
    motivo         character varying(300) NOT NULL,
    evidencia      character varying(300) NOT NULL,
    situacao       character varying(10) DEFAULT 'pedido' NOT NULL CHECK (situacao IN ('pedido', 'aprovado', 'recusado')),
    pedido_por     integer NOT NULL,
    pedido_em      timestamp with time zone DEFAULT now() NOT NULL,
    decidido_por   integer,
    decidido_em    timestamp with time zone,
    lancamento_id  bigint UNIQUE REFERENCES site.carteira_lancamento (lancamento_id),
    CONSTRAINT ck_site_ajuste_aprovado CHECK ((situacao = 'aprovado') = (lancamento_id IS NOT NULL)),
    CONSTRAINT ck_site_ajuste_segundo_operador CHECK (situacao <> 'aprovado' OR (decidido_por IS NOT NULL AND decidido_por <> pedido_por))
);
CREATE INDEX IF NOT EXISTS idx_site_ajuste_situacao ON site.ajuste (situacao, ajuste_id);
CREATE INDEX IF NOT EXISTS idx_site_ajuste_usuario ON site.ajuste (usuario_id);

CREATE TABLE IF NOT EXISTS site.tarefa (
    nome     character varying(40) PRIMARY KEY,
    rodou_em timestamp with time zone NOT NULL,
    falhas   integer DEFAULT 0 NOT NULL
);
ALTER TABLE site.tarefa ADD COLUMN IF NOT EXISTS resultado jsonb;

CREATE TABLE IF NOT EXISTS site.alerta (
    chave character varying(40) PRIMARY KEY,
    texto character varying(300) NOT NULL,
    desde timestamp with time zone DEFAULT now() NOT NULL
);

CREATE TABLE IF NOT EXISTS site.erro_hora (
    hora     timestamp with time zone NOT NULL,
    origem   character varying(80) NOT NULL,
    contagem integer NOT NULL,
    PRIMARY KEY (hora, origem)
);

ALTER TABLE site.erro_hora ALTER COLUMN origem TYPE character varying(200);

CREATE TABLE IF NOT EXISTS site.medicao (
    medicao_id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    tela       character varying(60) NOT NULL,
    lcp_ms     integer CHECK (lcp_ms BETWEEN 0 AND 600000),
    inp_ms     integer CHECK (inp_ms BETWEEN 0 AND 600000),
    cls        real CHECK (cls BETWEEN 0 AND 1000),
    criado_em  timestamp with time zone DEFAULT now() NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_site_medicao_criado ON site.medicao (criado_em);

CREATE TABLE IF NOT EXISTS site.chamado (
    chamado_id    bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    usuario_id    integer NOT NULL REFERENCES site.usuario (usuario_id),
    assunto       character varying(10) NOT NULL CHECK (assunto IN ('conta', 'deposito', 'saque', 'aposta', 'outro')),
    -- aberto: espera a equipe. respondido: espera a pessoa. encerrado: não recebe mais mensagem.
    situacao      character varying(10) DEFAULT 'aberto' NOT NULL CHECK (situacao IN ('aberto', 'respondido', 'encerrado')),
    criado_em     timestamp with time zone DEFAULT now() NOT NULL,
    atualizado_em timestamp with time zone DEFAULT now() NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_site_chamado_usuario ON site.chamado (usuario_id, chamado_id);
CREATE INDEX IF NOT EXISTS idx_site_chamado_situacao ON site.chamado (situacao, atualizado_em);

CREATE TABLE IF NOT EXISTS site.chamado_mensagem (
    mensagem_id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    chamado_id  bigint NOT NULL REFERENCES site.chamado (chamado_id) ON DELETE CASCADE,
    operador_id integer,
    texto       character varying(2000) NOT NULL,
    criado_em   timestamp with time zone DEFAULT now() NOT NULL
);
-- Chave do envio: repetir depois de uma resposta perdida devolve a mensagem que já existe. Nula na mensagem da equipe.
ALTER TABLE site.chamado_mensagem ADD COLUMN IF NOT EXISTS chave character varying(64);
CREATE INDEX IF NOT EXISTS idx_site_chamado_mensagem ON site.chamado_mensagem (chamado_id, mensagem_id);

ALTER TABLE site.push_inscricao ADD COLUMN IF NOT EXISTS suporte boolean DEFAULT false NOT NULL;
ALTER TABLE site.push_inscricao DROP CONSTRAINT IF EXISTS ck_site_push_inscricao_tipo;
ALTER TABLE site.push_inscricao ADD CONSTRAINT ck_site_push_inscricao_tipo CHECK (resultado OR brinde OR seguranca OR suporte);
ALTER TABLE site.notificacao DROP CONSTRAINT IF EXISTS notificacao_tipo_check;
ALTER TABLE site.notificacao ADD CONSTRAINT notificacao_tipo_check CHECK (tipo IN ('resultado', 'brinde', 'seguranca', 'suporte'));

-- Contato público, para quem não consegue entrar. Vazio não aparece no site.
INSERT INTO site.parametro (chave, valor) VALUES ('suporte_email', ''), ('suporte_telefone', '') ON CONFLICT (chave) DO NOTHING;

-- O papel do site não alcança auditoria_operador nem alerta, não decide ajuste, não muda parâmetro nem bloqueio e não assina mensagem como operador.
GRANT SELECT (ajuste_id, usuario_id, valor_centavos, situacao, lancamento_id) ON site.ajuste TO zooloo_site;
GRANT SELECT, INSERT, UPDATE ON site.tarefa TO zooloo_site;
GRANT SELECT, INSERT, UPDATE, DELETE ON site.erro_hora TO zooloo_site;
GRANT SELECT, INSERT, DELETE ON site.medicao TO zooloo_site;
GRANT SELECT, DELETE ON site.chamado TO zooloo_site;
GRANT INSERT (usuario_id, assunto) ON site.chamado TO zooloo_site;
GRANT UPDATE (situacao, atualizado_em) ON site.chamado TO zooloo_site;
GRANT SELECT ON site.chamado_mensagem TO zooloo_site;
GRANT INSERT (chamado_id, texto, chave) ON site.chamado_mensagem TO zooloo_site;

-- Telas do painel: Master (1) e Administrador (6). Ids por MAX(id)+n (tabelas sem sequence).
INSERT INTO system_program (id, name, controller)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_program) + ROW_NUMBER() OVER (ORDER BY n.controller), n.name, n.controller
FROM (VALUES ('Usuários do site', 'SiteUsuarioList'), ('Pessoa do site', 'SiteUsuarioView'), ('Ajustes de saldo do site', 'SiteAjusteList'), ('Parâmetros do site', 'SiteParametroForm'),
             ('Saúde do site', 'SiteSaudeView'), ('Suporte do site', 'SiteSuporteList'), ('Chamado do site', 'SiteSuporteView'), ('Auditoria do site', 'SiteAuditoriaList')) AS n(name, controller)
WHERE NOT EXISTS (SELECT 1 FROM system_program p WHERE p.controller = n.controller);

INSERT INTO system_group_program (id, system_group_id, system_program_id)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_group_program) + ROW_NUMBER() OVER (ORDER BY g.grupo, p.id), g.grupo, p.id
FROM system_program p
CROSS JOIN (VALUES (1), (6)) AS g(grupo)
WHERE p.controller IN ('SiteUsuarioList', 'SiteUsuarioView', 'SiteSuporteView', 'SiteAjusteList', 'SiteParametroForm', 'SiteSaudeView', 'SiteSuporteList', 'SiteAuditoriaList')
  AND NOT EXISTS (SELECT 1 FROM system_group_program gp
                  WHERE gp.system_group_id = g.grupo AND gp.system_program_id = p.id);

COMMIT;
