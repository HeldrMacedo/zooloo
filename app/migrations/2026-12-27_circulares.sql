-- Avisos (circulares) da banca ao vendedor (B54).
--   cad_circular          area_id vazio = todas as áreas; fim vazio = vale até ser desativado.
--   mov_circular_leitura  uma linha por aviso e usuário. Sem ON DELETE CASCADE: aviso lido não é apagado.
-- Datas em America/Sao_Paulo, gravadas pelo PHP. Idempotente. Rodar na publicação antes do código.

BEGIN;

CREATE TABLE IF NOT EXISTS cad_circular (
    circular_id serial PRIMARY KEY,
    titulo      character varying(100) NOT NULL,
    mensagem    character varying(1000) NOT NULL,
    area_id     integer REFERENCES cad_area (area_id),
    inicio      timestamp without time zone NOT NULL,
    fim         timestamp without time zone,
    ativo       character(1) DEFAULT 'S' NOT NULL CHECK (ativo IN ('S', 'N')),
    usuario_id  integer NOT NULL,
    criado_em   timestamp without time zone NOT NULL,
    CONSTRAINT ck_circular_vigencia CHECK (fim IS NULL OR fim > inicio)
);

CREATE TABLE IF NOT EXISTS mov_circular_leitura (
    circular_id integer NOT NULL REFERENCES cad_circular (circular_id),
    usuario_id  integer NOT NULL,
    lido_em     timestamp without time zone NOT NULL,
    PRIMARY KEY (circular_id, usuario_id)
);

-- Tela do painel: Master (1) e Administrador (6). Ids por MAX(id)+n (tabelas sem sequence).
INSERT INTO system_program (id, name, controller)
SELECT (SELECT COALESCE(MAX(id), 0) + 1 FROM system_program), 'Avisos ao vendedor', 'CircularList'
WHERE NOT EXISTS (SELECT 1 FROM system_program WHERE controller = 'CircularList');

INSERT INTO system_group_program (id, system_group_id, system_program_id)
SELECT (SELECT COALESCE(MAX(id), 0) FROM system_group_program) + ROW_NUMBER() OVER (ORDER BY g.grupo), g.grupo, p.id
FROM system_program p
CROSS JOIN (VALUES (1), (6)) AS g(grupo)
WHERE p.controller = 'CircularList'
  AND NOT EXISTS (SELECT 1 FROM system_group_program gp
                  WHERE gp.system_group_id = g.grupo AND gp.system_program_id = p.id);

COMMIT;
