-- Comunidade do site: palpites, pontos, ranking semanal e brindes (plano 08 do site-zooloo).
-- Rodar depois de 2027-01-01_site_painel.sql. Idempotente. A comunidade nasce fechada e sem prêmio.
--   palpiteiro          o nome público da pessoa. Nada mais dela aparece no site.
--   palpite             um por pessoa e sorteio; apagado não conta. O endereço só serve para achar contas iguais.
--   palpite_sorteio     sorteio com palpite e o resultado já pontuado (nulo: nenhum), como sorteio_apurado.
--   ranking_fechamento  semana vencida, com os prêmios que valiam na hora de fechar; fechado_em nulo: espera resultado. ranking_semana guarda a posição e o prêmio dela, e não muda com correção.
--   brinde              aposta sem custo. jb_id: o bilhete em que foi usado.

BEGIN;

CREATE TABLE IF NOT EXISTS site.palpiteiro (
    usuario_id   integer PRIMARY KEY REFERENCES site.usuario (usuario_id) ON DELETE CASCADE,
    nome         character varying(20) NOT NULL,
    chave        character varying(20) NOT NULL UNIQUE, -- o nome sem caixa, separador nem número no lugar de letra: barra imitação
    criado_em    timestamp with time zone DEFAULT now() NOT NULL,
    bloqueado_em timestamp with time zone
);

CREATE TABLE IF NOT EXISTS site.palpite (
    palpite_id  bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    usuario_id  integer NOT NULL REFERENCES site.palpiteiro (usuario_id) ON DELETE CASCADE,
    sorteio_id  integer NOT NULL REFERENCES public.mov_sorteio (sorteio_id) ON DELETE CASCADE,
    assinatura  character(24) NOT NULL, -- as 5 milhares em ordem: compara palpites iguais
    endereco    character varying(45),
    criado_em   timestamp with time zone NOT NULL,
    excluido_em timestamp with time zone,
    oculto_em   timestamp with time zone,
    pontos      smallint, -- nulo: sem resultado
    milhares    smallint DEFAULT 0 NOT NULL,
    centenas    smallint DEFAULT 0 NOT NULL,
    repetido    boolean DEFAULT false NOT NULL -- a conta com o mesmo palpite e endereço foi excluída: o prêmio segue para revisão
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_site_palpite_sorteio ON site.palpite (usuario_id, sorteio_id) WHERE excluido_em IS NULL;
CREATE INDEX IF NOT EXISTS idx_site_palpite_sorteio ON site.palpite (sorteio_id, assinatura);
CREATE INDEX IF NOT EXISTS idx_site_palpite_usuario ON site.palpite (usuario_id, palpite_id);
CREATE INDEX IF NOT EXISTS idx_site_palpite_criado ON site.palpite (criado_em);

CREATE TABLE IF NOT EXISTS site.palpite_milhar (
    palpite_id bigint NOT NULL REFERENCES site.palpite (palpite_id) ON DELETE CASCADE,
    ordem      smallint NOT NULL CHECK (ordem BETWEEN 1 AND 5),
    milhar     character(4) NOT NULL CHECK (milhar ~ '^[0-9]{4}$'),
    nivel      character varying(7) CHECK (nivel IN ('milhar', 'centena', 'dezena', 'grupo')),
    colocacao  smallint, -- o primeiro prêmio em que o nível saiu
    vezes      smallint DEFAULT 0 NOT NULL, -- em quantos prêmios saiu; não soma pontos
    PRIMARY KEY (palpite_id, ordem),
    UNIQUE (palpite_id, milhar)
);

CREATE TABLE IF NOT EXISTS site.palpite_sorteio (
    sorteio_id integer PRIMARY KEY REFERENCES public.mov_sorteio (sorteio_id) ON DELETE CASCADE,
    numeros    text
);

CREATE TABLE IF NOT EXISTS site.curtida (
    palpite_id bigint NOT NULL REFERENCES site.palpite (palpite_id) ON DELETE CASCADE,
    usuario_id integer NOT NULL REFERENCES site.usuario (usuario_id) ON DELETE CASCADE,
    criado_em  timestamp with time zone DEFAULT now() NOT NULL,
    PRIMARY KEY (palpite_id, usuario_id)
);
CREATE INDEX IF NOT EXISTS idx_site_curtida_usuario ON site.curtida (usuario_id);

CREATE TABLE IF NOT EXISTS site.seguidor (
    usuario_id integer NOT NULL REFERENCES site.usuario (usuario_id) ON DELETE CASCADE,
    seguido_id integer NOT NULL REFERENCES site.palpiteiro (usuario_id) ON DELETE CASCADE,
    criado_em  timestamp with time zone DEFAULT now() NOT NULL,
    PRIMARY KEY (usuario_id, seguido_id),
    CHECK (usuario_id <> seguido_id)
);
CREATE INDEX IF NOT EXISTS idx_site_seguidor_seguido ON site.seguidor (seguido_id);

CREATE TABLE IF NOT EXISTS site.denuncia (
    denuncia_id  bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    usuario_id   integer NOT NULL REFERENCES site.usuario (usuario_id) ON DELETE CASCADE,
    alvo_id      integer NOT NULL REFERENCES site.palpiteiro (usuario_id) ON DELETE CASCADE,
    motivo       character varying(10) NOT NULL CHECK (motivo IN ('nome', 'fraude', 'outro')),
    criado_em    timestamp with time zone DEFAULT now() NOT NULL,
    resolvida_em timestamp with time zone
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_site_denuncia_aberta ON site.denuncia (usuario_id, alvo_id) WHERE resolvida_em IS NULL;
CREATE INDEX IF NOT EXISTS idx_site_denuncia_alvo ON site.denuncia (alvo_id) WHERE resolvida_em IS NULL;

CREATE TABLE IF NOT EXISTS site.ranking_fechamento (
    semana     date PRIMARY KEY CHECK (extract(isodow FROM semana) = 1),
    fechado_em timestamp with time zone,
    premios    jsonb NOT NULL
);

CREATE TABLE IF NOT EXISTS site.ranking_semana (
    ranking_id      bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    semana          date NOT NULL REFERENCES site.ranking_fechamento (semana),
    usuario_id      integer NOT NULL REFERENCES site.usuario (usuario_id),
    posicao         integer NOT NULL CHECK (posicao > 0),
    pontos          integer NOT NULL CHECK (pontos > 0),
    milhares        integer NOT NULL,
    centenas        integer NOT NULL,
    premio_tipo     character varying(7) DEFAULT 'nenhum' NOT NULL CHECK (premio_tipo IN ('nenhum', 'credito', 'milhar', 'centena', 'dezena')),
    premio_centavos bigint DEFAULT 0 NOT NULL CHECK ((premio_tipo = 'nenhum') = (premio_centavos = 0) AND premio_centavos >= 0),
    -- revisar: há conta com o mesmo endereço e o mesmo palpite; espera o painel.
    situacao        character varying(10) DEFAULT 'sem_premio' NOT NULL CHECK (situacao IN ('sem_premio', 'premiado', 'revisar', 'negado')),
    lancamento_id   bigint UNIQUE REFERENCES site.carteira_lancamento (lancamento_id),
    UNIQUE (semana, usuario_id),
    CONSTRAINT ck_site_ranking_premio CHECK ((situacao = 'sem_premio') = (premio_tipo = 'nenhum')),
    CONSTRAINT ck_site_ranking_credito CHECK ((lancamento_id IS NOT NULL) = (situacao = 'premiado' AND premio_tipo = 'credito'))
);
CREATE INDEX IF NOT EXISTS idx_site_ranking_usuario ON site.ranking_semana (usuario_id);

CREATE TABLE IF NOT EXISTS site.brinde (
    brinde_id      bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    ranking_id     bigint NOT NULL UNIQUE REFERENCES site.ranking_semana (ranking_id), -- um por prêmio
    usuario_id     integer NOT NULL REFERENCES site.usuario (usuario_id),
    tipo           character varying(7) NOT NULL CHECK (tipo IN ('milhar', 'centena', 'dezena')),
    valor_centavos bigint NOT NULL CHECK (valor_centavos > 0),
    criado_em      timestamp with time zone NOT NULL,
    vence_em       timestamp with time zone NOT NULL,
    jb_id          integer UNIQUE REFERENCES public.mov_jb (jb_id),
    avisado_em     timestamp with time zone
);
CREATE INDEX IF NOT EXISTS idx_site_brinde_usuario ON site.brinde (usuario_id, brinde_id);
CREATE INDEX IF NOT EXISTS idx_site_brinde_a_vencer ON site.brinde (vence_em) WHERE jb_id IS NULL AND avisado_em IS NULL;

-- Aposta com brinde não debita: fica sem lançamento.
ALTER TABLE site.aposta_usuario ALTER COLUMN lancamento_id DROP NOT NULL;

INSERT INTO site.parametro (chave, valor) VALUES
    ('comunidade_ativa', 'N'), ('palpite_antecedencia_min', '30'), ('palpite_apagar_min', '2'), ('palpite_apagar_dia', '3'), ('brinde_validade_dias', '6'),
    ('premio_1_tipo', 'nenhum'), ('premio_1_valor', '0'), ('premio_2_tipo', 'nenhum'), ('premio_2_valor', '0'), ('premio_3_tipo', 'nenhum'), ('premio_3_valor', '0')
ON CONFLICT (chave) DO NOTHING;

-- O papel do site não oculta palpite, não troca nome nem bloqueia perfil, não resolve denúncia e não muda ranking nem valor de brinde.
GRANT SELECT, DELETE ON site.palpiteiro TO zooloo_site;
GRANT INSERT (usuario_id, nome, chave, criado_em) ON site.palpiteiro TO zooloo_site;
GRANT SELECT ON site.palpite, site.palpite_milhar, site.denuncia, site.ranking_fechamento, site.ranking_semana, site.brinde TO zooloo_site;
GRANT INSERT (usuario_id, sorteio_id, assinatura, endereco, criado_em, repetido) ON site.palpite TO zooloo_site;
GRANT UPDATE (excluido_em, pontos, milhares, centenas, repetido) ON site.palpite TO zooloo_site;
GRANT INSERT (palpite_id, ordem, milhar) ON site.palpite_milhar TO zooloo_site;
GRANT UPDATE (nivel, colocacao, vezes) ON site.palpite_milhar TO zooloo_site;
GRANT SELECT, INSERT ON site.palpite_sorteio TO zooloo_site;
GRANT UPDATE (numeros) ON site.palpite_sorteio TO zooloo_site;
GRANT SELECT, INSERT, DELETE ON site.curtida, site.seguidor TO zooloo_site;
GRANT INSERT (usuario_id, alvo_id, motivo) ON site.denuncia TO zooloo_site;
GRANT DELETE ON site.denuncia TO zooloo_site;
GRANT INSERT ON site.ranking_fechamento, site.ranking_semana, site.brinde TO zooloo_site;
GRANT UPDATE (fechado_em) ON site.ranking_fechamento TO zooloo_site;
GRANT UPDATE (jb_id, avisado_em) ON site.brinde TO zooloo_site;

-- Telas do painel: Master (1) e Administrador (6). Ids por MAX(id)+n (tabelas sem sequence).
INSERT INTO system_program (id, name, controller)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_program) + ROW_NUMBER() OVER (ORDER BY n.controller), n.name, n.controller
FROM (VALUES ('Comunidade do site', 'SiteComunidadeList'), ('Palpiteiro do site', 'SitePalpiteiroView'), ('Ranking do site', 'SiteRankingList')) AS n(name, controller)
WHERE NOT EXISTS (SELECT 1 FROM system_program p WHERE p.controller = n.controller);

INSERT INTO system_group_program (id, system_group_id, system_program_id)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_group_program) + ROW_NUMBER() OVER (ORDER BY g.grupo, p.id), g.grupo, p.id
FROM system_program p
CROSS JOIN (VALUES (1), (6)) AS g(grupo)
WHERE p.controller IN ('SiteComunidadeList', 'SitePalpiteiroView', 'SiteRankingList')
  AND NOT EXISTS (SELECT 1 FROM system_group_program gp
                  WHERE gp.system_group_id = g.grupo AND gp.system_program_id = p.id);

COMMIT;
