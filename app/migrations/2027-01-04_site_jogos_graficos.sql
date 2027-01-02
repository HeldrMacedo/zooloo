-- Jogos gráficos do site (plano 07 do site-zooloo): configuração, rodadas e a tela do painel. Só acréscimo; idempotente.
-- Multiplicador em centésimos (2375 = 23,75x), retorno em centésimos de por cento (9500 = 95%) e valores em centavos.
BEGIN;

CREATE TABLE IF NOT EXISTS site.jogo (
    jogo                    character varying(12) PRIMARY KEY,
    ordem                   smallint NOT NULL,
    ativo                   boolean DEFAULT false NOT NULL,
    retorno                 integer DEFAULT 9500 NOT NULL CHECK (retorno BETWEEN 5000 AND 9900),
    minimo_centavos         bigint NOT NULL CHECK (minimo_centavos > 0),
    maximo_centavos         bigint NOT NULL,
    premio_maximo_centavos  bigint DEFAULT 1000000 NOT NULL CHECK (premio_maximo_centavos > 0),
    regra                   jsonb DEFAULT '{}' NOT NULL,
    versao                  integer DEFAULT 1 NOT NULL,
    CHECK (maximo_centavos >= minimo_centavos)
);

INSERT INTO site.jogo (jogo, ordem, minimo_centavos, maximo_centavos, regra) VALUES
    ('roleta', 1, 100, 5000, '{"sorteados": 1, "escolhas_max": 1}'),
    ('raspadinha', 2, 100, 1000, '{"valores": [100, 200, 500, 1000], "premios": [
        {"bicho": 10, "multiplicador": 200, "chance": 200000}, {"bicho": 15, "multiplicador": 500, "chance": 50000},
        {"bicho": 17, "multiplicador": 1000, "chance": 15000}, {"bicho": 22, "multiplicador": 5000, "chance": 2000},
        {"bicho": 2, "multiplicador": 50000, "chance": 100}]}'),
    ('mega', 3, 100, 5000, '{"sorteados": 12, "escolhas_max": 3}'),
    ('cartas', 4, 100, 5000, '{"modalidades": ["milhar", "centena", "dezena", "grupo"], "cartas": 5, "palpites_max": 10}'),
    ('grafico', 5, 10, 5000, '{"sorteados": 5, "escolhas_max": 5}'),
    ('minado', 6, 100, 5000, '{"bombas_min": 2, "bombas_max": 20}'),
    ('foguetinho', 7, 100, 5000, '{"dobra_ms": 7000}')
ON CONFLICT (jogo) DO NOTHING;

CREATE TABLE IF NOT EXISTS site.rodada (
    rodada_id            bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    usuario_id           integer NOT NULL REFERENCES site.usuario (usuario_id),
    jogo                 character varying(12) NOT NULL REFERENCES site.jogo (jogo),
    versao               integer NOT NULL,
    regra                jsonb NOT NULL, -- retorno, teto e regra com que foi jogada: mudar o painel não muda rodada aberta
    chave                character varying(64) NOT NULL,
    pedido               character(64) NOT NULL,
    entrada              jsonb NOT NULL,
    segredo              jsonb NOT NULL, -- o sorteio; só sai do servidor com a rodada encerrada
    passos               jsonb DEFAULT '{}' NOT NULL,
    aposta_centavos      bigint NOT NULL CHECK (aposta_centavos > 0),
    unidades             integer DEFAULT 1 NOT NULL CHECK (unidades > 0), -- partes em que a aposta se divide: nas cartas, palpites x prêmios
    multiplicador        bigint DEFAULT 0 NOT NULL CHECK (multiplicador >= 0),
    premio_centavos      bigint DEFAULT 0 NOT NULL CHECK (premio_centavos >= 0),
    lancamento_id        bigint NOT NULL UNIQUE REFERENCES site.carteira_lancamento (lancamento_id),
    premio_lancamento_id bigint UNIQUE REFERENCES site.carteira_lancamento (lancamento_id),
    criado_em            timestamp with time zone DEFAULT clock_timestamp() NOT NULL,
    encerrado_em         timestamp with time zone,
    CONSTRAINT uq_site_rodada_chave UNIQUE (usuario_id, chave),
    CONSTRAINT ck_site_rodada_premio CHECK ((premio_lancamento_id IS NOT NULL) = (premio_centavos > 0)),
    CONSTRAINT ck_site_rodada_aberta CHECK (encerrado_em IS NOT NULL OR (premio_centavos = 0 AND multiplicador = 0))
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_site_rodada_aberta ON site.rodada (usuario_id, jogo) WHERE encerrado_em IS NULL;
CREATE INDEX IF NOT EXISTS idx_site_rodada_aberta ON site.rodada (jogo) WHERE encerrado_em IS NULL;
CREATE INDEX IF NOT EXISTS idx_site_rodada_historico ON site.rodada (usuario_id, jogo, rodada_id);
CREATE INDEX IF NOT EXISTS idx_site_rodada_jogo ON site.rodada (jogo, versao);

-- Hora em que o pedido de parar o Foguetinho chegou, gravada antes de esperar qualquer trava: quem encerrar a rodada a respeita.
-- Sem chave estrangeira: conferi-la esperaria a trava da rodada.
CREATE TABLE IF NOT EXISTS site.rodada_parada (
    rodada_id bigint PRIMARY KEY,
    chegou_em timestamp with time zone DEFAULT clock_timestamp() NOT NULL
);

-- A tabela de prêmios da raspadinha passa de 300 caracteres.
ALTER TABLE site.auditoria_operador ALTER COLUMN antes TYPE text, ALTER COLUMN depois TYPE text;

DROP TRIGGER IF EXISTS trg_rodada_encerrada ON site.rodada;
CREATE TRIGGER trg_rodada_encerrada BEFORE UPDATE ON site.rodada
    FOR EACH ROW WHEN (OLD.encerrado_em IS NOT NULL) EXECUTE FUNCTION site.recusar_mudanca('rodada encerrada não muda');

-- O papel do site não muda a configuração nem o sorteio: nenhum sorteio é refeito.
GRANT SELECT ON site.jogo, site.rodada, site.rodada_parada TO zooloo_site;
GRANT INSERT (usuario_id, jogo, versao, regra, chave, pedido, entrada, segredo, aposta_centavos, unidades, lancamento_id) ON site.rodada TO zooloo_site;
GRANT UPDATE (passos, multiplicador, premio_centavos, premio_lancamento_id, encerrado_em) ON site.rodada TO zooloo_site;

GRANT INSERT (rodada_id, chegou_em) ON site.rodada_parada TO zooloo_site;

INSERT INTO system_program (id, name, controller)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_program) + ROW_NUMBER() OVER (ORDER BY n.controller), n.name, n.controller
FROM (VALUES ('Jogos gráficos do site', 'SiteJogoList'), ('Jogo gráfico do site', 'SiteJogoForm')) AS n(name, controller)
WHERE NOT EXISTS (SELECT 1 FROM system_program p WHERE p.controller = n.controller);

INSERT INTO system_group_program (id, system_group_id, system_program_id)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_group_program) + ROW_NUMBER() OVER (ORDER BY g.grupo, p.id), g.grupo, p.id
FROM system_program p
CROSS JOIN (VALUES (1), (6)) AS g(grupo)
WHERE p.controller IN ('SiteJogoList', 'SiteJogoForm')
  AND NOT EXISTS (SELECT 1 FROM system_group_program gp
                  WHERE gp.system_group_id = g.grupo AND gp.system_program_id = p.id);

COMMIT;
